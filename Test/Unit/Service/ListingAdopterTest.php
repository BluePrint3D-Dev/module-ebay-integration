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

use BluePrint3D\EbayIntegration\Model\Sync\VariantMatcher;
use BluePrint3D\EbayIntegration\Service\EbayClient;
use BluePrint3D\EbayIntegration\Service\ListingAdopter;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class ListingAdopterTest extends TestCase
{
    /**
     * An adopter talking to a pretend eBay that answers from the given routes.
     *
     * @param array $routes "METHOD endpoint" => response array
     * @param array $calls Receives every call made, as "METHOD endpoint".
     * @return ListingAdopter
     */
    private function adopter(array $routes, array &$calls = []): ListingAdopter
    {
        $client = $this->createStub(EbayClient::class);
        $client->method('request')->willReturnCallback(
            function ($endpoint, $method = 'GET') use ($routes, &$calls) {
                $calls[] = $method . ' ' . $endpoint;
                return $routes[$method . ' ' . $endpoint] ?? [];
            }
        );

        return new ListingAdopter($client, new VariantMatcher());
    }

    private function sizes(): array
    {
        return [[
            'title' => 'Size',
            'values' => [['label' => 'Medium'], ['label' => 'Large']],
        ]];
    }

    private function migrationOk(array $items): array
    {
        $listed = [];
        foreach ($items as $sku => $offer) {
            $listed[] = ['sku' => $sku, 'offerId' => $offer];
        }

        return ['POST sell/inventory/v1/bulk_migrate_listing' => ['responses' => [
            ['statusCode' => 200, 'listingId' => '405477166130', 'inventoryItems' => $listed],
        ]]];
    }

    public function testMigrationReturnsSkuToOfferId(): void
    {
        $calls = [];
        $adopter = $this->adopter($this->migrationOk(['A-c1' => 'O1', 'A-c2' => 'O2']), $calls);
        $this->assertSame(['A-c1' => 'O1', 'A-c2' => 'O2'], $adopter->migrate('405477166130'));
        $this->assertSame(['POST sell/inventory/v1/bulk_migrate_listing'], $calls);
    }

    public function testAFailedMigrationExplainsWhy(): void
    {
        $adopter = $this->adopter(['POST sell/inventory/v1/bulk_migrate_listing' => ['responses' => [[
            'statusCode' => 400,
            'errors' => [['errorId' => 25001, 'message' => 'The listing uses legacy shipping fields.']],
        ]]]]);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('legacy shipping fields');
        $adopter->migrate('1');
    }

    public function testAnEmptyAnswerIsAnError(): void
    {
        $this->expectException(LocalizedException::class);
        $this->adopter(['POST sell/inventory/v1/bulk_migrate_listing' => ['responses' => []]])->migrate('1');
    }

    public function testAPlainListingResolvesToItsSingleSku(): void
    {
        $adopter = $this->adopter([
            'GET sell/inventory/v1/inventory_item/A' => ['product' => ['aspects' => ['Brand' => ['Old']]]],
        ]);

        $this->assertSame(['map' => ['single' => 'A'], 'variants' => 1], $adopter->resolve(['A' => 'O1'], []));
    }

    public function testAVariationListingResolvesToGroupNamesAndSkus(): void
    {
        $adopter = $this->adopter([
            'GET sell/inventory/v1/inventory_item/A-c1' => [
                'groupIds' => ['GRP'], 'product' => ['aspects' => ['Size (Width)' => ['Medium']]],
            ],
            'GET sell/inventory/v1/inventory_item/A-c2' => [
                'groupIds' => ['GRP'], 'product' => ['aspects' => ['Size (Width)' => ['Large']]],
            ],
            'GET sell/inventory/v1/inventory_item_group/GRP' => [
                'variesBy' => ['specifications' => [['name' => 'Size (Width)', 'values' => ['Medium', 'Large']]]],
            ],
        ]);

        $result = $adopter->resolve(['A-c1' => 'O1', 'A-c2' => 'O2'], $this->sizes());

        $this->assertSame('GRP', $result['map']['group']);
        $this->assertSame(['Size' => 'Size (Width)'], $result['map']['names']);
        $this->assertSame(
            [VariantMatcher::comboKey(['Medium']) => 'A-c1', VariantMatcher::comboKey(['Large']) => 'A-c2'],
            $result['map']['variants']
        );
        $this->assertSame(2, $result['variants']);
    }

    public function testVariationsOnEbayButNoPricedDropdownsInMagentoStops(): void
    {
        $adopter = $this->adopter([
            'GET sell/inventory/v1/inventory_item/A-c1' => ['groupIds' => ['GRP']],
            'GET sell/inventory/v1/inventory_item/A-c2' => ['groupIds' => ['GRP']],
        ]);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('has several variations');
        $adopter->resolve(['A-c1' => 'O1', 'A-c2' => 'O2'], []);
    }

    public function testPricedDropdownsButAPlainEbayListingStops(): void
    {
        $adopter = $this->adopter(['GET sell/inventory/v1/inventory_item/A' => ['product' => ['aspects' => []]]]);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('not a multi-variation listing');
        $adopter->resolve(['A' => 'O1'], $this->sizes());
    }

    public function testVariationsThatDoNotMatchStopWithoutGuessing(): void
    {
        $adopter = $this->adopter([
            'GET sell/inventory/v1/inventory_item/A-c1' => [
                'groupIds' => ['GRP'], 'product' => ['aspects' => ['Size (Width)' => ['Medium']]],
            ],
            'GET sell/inventory/v1/inventory_item/A-c2' => [
                'groupIds' => ['GRP'], 'product' => ['aspects' => ['Size (Width)' => ['Huge']]],
            ],
            'GET sell/inventory/v1/inventory_item_group/GRP' => [
                'variesBy' => ['specifications' => [['name' => 'Size (Width)', 'values' => ['Medium', 'Huge']]]],
            ],
        ]);

        $this->expectException(LocalizedException::class);
        $adopter->resolve(['A-c1' => 'O1', 'A-c2' => 'O2'], $this->sizes());
    }
}
