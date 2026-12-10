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
use BluePrint3D\EbayIntegration\Service\OfferIdRepair;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Action as ProductAction;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class OfferIdRepairTest extends TestCase
{
    /** @var array Attribute values written back. */
    private array $saved = [];

    /** @var string[] HTTP methods used against eBay. */
    private array $methods = [];

    private function repair(array $offers): OfferIdRepair
    {
        $client = $this->createStub(EbayClient::class);
        $client->method('request')->willReturnCallback(
            function (string $endpoint, string $method = 'GET', array $params = []) use ($offers) {
                $this->methods[] = $method;
                if (str_contains($endpoint, 'inventory_item_group')) {
                    return ['variantSKUs' => ['A-V1', 'A-V2']];
                }
                $id = $offers[$params['sku']] ?? null;
                return $id ? ['offers' => [['offerId' => $id]]] : ['offers' => []];
            }
        );
        $action = $this->createStub(ProductAction::class);
        $action->method('updateAttributes')->willReturnCallback(function ($ids, array $values) use ($action) {
            $this->saved = $values;
            return $action;
        });

        $factory = $this->getMockBuilder(CollectionFactory::class)->disableOriginalConstructor()
            ->onlyMethods(['create'])->getMock();

        return new OfferIdRepair($factory, $action, $client, $this->createStub(ScopeConfigInterface::class));
    }

    private function product(): Product
    {
        $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()
            ->onlyMethods(['getSku', 'getId'])->getMock();
        $product->method('getSku')->willReturn('A');
        $product->method('getId')->willReturn(9);

        return $product;
    }

    public function testOnlyACutOffListCountsAsDamaged(): void
    {
        $repair = $this->repair([]);

        $this->assertTrue($repair->isDamaged('{"A-V1":"1","A-V2":"2'));
        $this->assertFalse($repair->isDamaged('{"A-V1":"1"}'));
        $this->assertFalse($repair->isDamaged('271850489018'));
        $this->assertFalse($repair->isDamaged(''));
    }

    public function testTheFullListIsRebuiltByOnlyReadingFromEbay(): void
    {
        $this->assertSame(2, $this->repair(['A-V1' => '11', 'A-V2' => '22'])->repair($this->product()));
        $this->assertSame('{"A-V1":"11","A-V2":"22"}', $this->saved['ebay_offer_id']);
        $this->assertSame(['GET'], array_values(array_unique($this->methods)));
    }

    public function testNothingIsStoredWhenAVariantHasNoOffer(): void
    {
        try {
            $this->repair(['A-V1' => '11'])->repair($this->product());
            $this->fail('Expected the repair to stop');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('A-V2', $e->getMessage());
        }
        $this->assertSame([], $this->saved);
    }
}
