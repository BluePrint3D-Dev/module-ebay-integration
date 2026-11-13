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

use BluePrint3D\EbayIntegration\Service\RequiredAspects;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RequiredAspectsTest extends TestCase
{
    /**
     * A service whose eBay lookup is replaced by a fixed answer (or a failure).
     *
     * @param array|\Throwable $result
     * @return RequiredAspects
     */
    private function service($result): RequiredAspects
    {
        return new class (
            $this->createStub(ScopeConfigInterface::class),
            $this->createStub(EncryptorInterface::class),
            $this->createStub(CurlFactory::class),
            new Json(),
            $this->createStub(LoggerInterface::class),
            $result
        ) extends RequiredAspects {
            /** @var array|\Throwable */
            private $result;

            public function __construct($a, $b, $c, $d, $e, $result)
            {
                parent::__construct($a, $b, $c, $d, $e);
                $this->result = $result;
            }

            protected function fetchRequired(string $categoryId): array
            {
                if ($this->result instanceof \Throwable) {
                    throw $this->result;
                }

                return $this->result;
            }
        };
    }

    public function testExtractsOnlyTheRequiredAspectNames(): void
    {
        $response = ['aspects' => [
            ['localizedAspectName' => 'Type', 'aspectConstraint' => ['aspectRequired' => true]],
            ['localizedAspectName' => 'Colour', 'aspectConstraint' => ['aspectRequired' => false]],
            ['localizedAspectName' => 'Brand', 'aspectConstraint' => ['aspectRequired' => true]],
            ['localizedAspectName' => 'Theme', 'aspectConstraint' => []],
            ['aspectConstraint' => ['aspectRequired' => true]],
        ]];

        $this->assertSame(['Type', 'Brand'], $this->service([])->extractRequired($response));
        $this->assertSame([], $this->service([])->extractRequired([]));
    }

    public function testListsTheRequiredSpecificsWhenOneIsMissing(): void
    {
        $out = $this->service(['Type', 'Brand'])->describeIfMissing(
            'eBay API Error (400): {"errorId":25002,"message":"The item specific Type is missing."}',
            '183341'
        );

        $this->assertStringContainsString('category 183341: Type, Brand', $out);
        $this->assertStringContainsString('Name=Value', $out);
    }

    public function testOtherErrorsAreLeftAlone(): void
    {
        $out = $this->service(['Type'])->describeIfMissing('eBay API Error (400): description too long', '183341');
        $this->assertSame('', $out);
    }

    public function testALookupFailureNeverBreaksTheMessage(): void
    {
        $out = $this->service(new \RuntimeException('network down'))->describeIfMissing('error 25002', '183341');
        $this->assertSame('', $out);
    }

    public function testNothingIsAddedWhenEbayListsNoRequiredAspects(): void
    {
        $this->assertSame('', $this->service([])->describeIfMissing('error 25002', '183341'));
    }
}
