<?php
/**
 * Copyright (c) 2026 BluePrint3D Ltd. All rights reserved.
 *
 * Commercial Software License (EULA)
 * This software is licensed, not sold. Unauthorized reproduction, distribution,
 * reverse engineering, or sublicensing of this source code, modified or
 * unmodified, without an active license agreement from BluePrint3D Ltd
 * is strictly prohibited.
 *
 * @author    BluePrint3D Ltd <support@blueprint3d.dev>
 * @copyright 2026 BluePrint3D Ltd (Company No. 13473806)
 * @license   Commercial Proprietary EULA (See LICENSE.txt)
 */
namespace BluePrint3D\EbayIntegration\Test\Unit\Service;

use BluePrint3D\EbayIntegration\Service\EbayClient;
use BluePrint3D\EbayIntegration\Service\LocationManager;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LocationManagerTest extends TestCase
{
    /**
     * @return array A valid submission.
     */
    private function valid(): array
    {
        return [
            'key' => 'default',
            'name' => 'Workshop',
            'address_line1' => '1 High Street',
            'address_line2' => '',
            'city' => 'Shrewsbury',
            'state' => '',
            'postcode' => 'SY1 1AA',
            'country' => 'gb',
        ];
    }

    public function testCreatesTheLocationWithAnAddressOnlyPayload(): void
    {
        $client = $this->createMock(EbayClient::class);
        $client->expects($this->once())->method('request')->with(
            'sell/inventory/v1/location/default',
            'POST',
            [
                'name' => 'Workshop',
                'merchantLocationStatus' => 'ENABLED',
                'locationTypes' => ['WAREHOUSE'],
                'location' => ['address' => [
                    'addressLine1' => '1 High Street',
                    'city' => 'Shrewsbury',
                    'postalCode' => 'SY1 1AA',
                    'country' => 'GB',
                ]],
            ]
        )->willReturn([]);

        $this->assertSame('default', (new LocationManager($client))->create($this->valid()));
    }

    public function testOptionalAddressPartsAreSentWhenGiven(): void
    {
        $data = ['address_line2' => 'Unit 2', 'state' => 'Shropshire'] + $this->valid();
        $client = $this->createStub(EbayClient::class);
        $payload = (new LocationManager($client))->buildPayload((new LocationManager($client))->validate($data));

        $this->assertSame('Unit 2', $payload['location']['address']['addressLine2']);
        $this->assertSame('Shropshire', $payload['location']['address']['stateOrProvince']);
    }

    public function testFieldsAreTrimmedAndCountryUppercased(): void
    {
        $data = ['name' => '  Workshop  ', 'country' => ' gb '] + $this->valid();
        $clean = (new LocationManager($this->createStub(EbayClient::class)))->validate($data);

        $this->assertSame('Workshop', $clean['name']);
        $this->assertSame('GB', $clean['country']);
    }

    #[DataProvider('badInputProvider')]
    public function testRejectsBadInputBeforeCallingEbay(array $override): void
    {
        $client = $this->createMock(EbayClient::class);
        $client->expects($this->never())->method('request');

        $this->expectException(LocalizedException::class);
        (new LocationManager($client))->create($override + $this->valid());
    }

    public static function badInputProvider(): array
    {
        return [
            'empty key' => [['key' => '']],
            'key with a space' => [['key' => 'my location']],
            'key too long' => [['key' => str_repeat('a', 37)]],
            'no name' => [['name' => ' ']],
            'country not two letters' => [['country' => 'GBR']],
            'country with digits' => [['country' => 'G1']],
            'no postcode' => [['postcode' => '']],
            'postcode too long' => [['postcode' => str_repeat('1', 17)]],
            'no city' => [['city' => '']],
            'address line too long' => [['address_line1' => str_repeat('a', 129)]],
        ];
    }

    public function testEbayErrorsReachTheCaller(): void
    {
        $client = $this->createStub(EbayClient::class);
        $client->method('request')->willThrowException(new LocalizedException(__('eBay API Error (409): exists')));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('exists');
        (new LocationManager($client))->create($this->valid());
    }
}
