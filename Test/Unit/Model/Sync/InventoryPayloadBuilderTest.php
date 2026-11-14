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
namespace BluePrint3D\EbayIntegration\Test\Unit\Model\Sync;

use BluePrint3D\EbayIntegration\Model\Sync\InventoryPayloadBuilder;
use BluePrint3D\EbayIntegration\Model\Sync\VariantMatcher;
use Magento\Catalog\Model\Product;
use PHPUnit\Framework\TestCase;

class InventoryPayloadBuilderTest extends TestCase
{
    /** @var InventoryPayloadBuilder */
    private InventoryPayloadBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new InventoryPayloadBuilder();
    }

    private function product(string $sku = 'TOP-1'): Product
    {
        $product = $this->getMockBuilder(Product::class)
            ->disableOriginalConstructor()->onlyMethods(['getSku'])->getMock();
        $product->method('getSku')->willReturn($sku);

        return $product;
    }

    private function build(array $dropdowns, array $sharedItem = [], array $adopted = []): ?array
    {
        return $this->builder->build(
            $this->product(),
            $dropdowns,
            10.0,
            5,
            'GBP',
            $sharedItem + ['condition' => 'NEW', 'title' => 'T', 'description' => 'D', 'imageUrls' => ['u']],
            [
                'marketplaceId' => 'EBAY_GB',
                'categoryId' => '35',
                'listingDescription' => 'D',
                'listingPolicies' => ['paymentPolicyId' => '1', 'fulfillmentPolicyId' => '2', 'returnPolicyId' => '3'],
                'merchantLocationKey' => 'LOC',
            ],
            $adopted
        );
    }

    public function testNoPricedDropdownsMeansNothingToBuild(): void
    {
        $this->assertNull($this->build([]));
    }

    public function testOneDropdownMakesOneVariantPerValueWithPriceDelta(): void
    {
        $result = $this->build([
            ['title' => 'Size', 'values' => [['label' => 'S', 'price' => 0.0], ['label' => 'L', 'price' => 2.5]]],
        ]);

        $this->assertSame('TOP-1', $result['groupKey']);
        $this->assertSame(['TOP-1-V1', 'TOP-1-V2'], $result['group']['variantSKUs']);
        $this->assertSame('10.00', $result['variants'][0]['offer']['pricingSummary']['price']['value']);
        $this->assertSame('12.50', $result['variants'][1]['offer']['pricingSummary']['price']['value']);
        $this->assertSame(['Size' => ['L']], $result['variants'][1]['inventoryItem']['product']['aspects']);
    }

    public function testTwoDropdownsMakeTheCartesianProductAndSumDeltas(): void
    {
        $result = $this->build([
            ['title' => 'Size', 'values' => [['label' => 'S', 'price' => 0.0], ['label' => 'L', 'price' => 2.0]]],
            [
                'title' => 'Colour',
                'values' => [['label' => 'Red', 'price' => 1.0], ['label' => 'Blue', 'price' => 0.0]],
            ],
        ]);

        $this->assertCount(4, $result['variants']);
        $prices = array_map(fn ($v) => $v['offer']['pricingSummary']['price']['value'], $result['variants']);
        sort($prices);
        $this->assertSame(['10.00', '11.00', '12.00', '13.00'], $prices);
        $this->assertSame(
            [['name' => 'Size', 'values' => ['S', 'L']], ['name' => 'Colour', 'values' => ['Red', 'Blue']]],
            $result['group']['variesBy']['specifications']
        );
    }

    public function testEveryVariantCarriesQuantityCurrencyAndSharedOfferFields(): void
    {
        $result = $this->build([
            ['title' => 'Size', 'values' => [['label' => 'S', 'price' => 0.0], ['label' => 'L', 'price' => 1.0]]],
        ]);

        foreach ($result['variants'] as $variant) {
            $this->assertSame(5, $variant['offer']['availableQuantity']);
            $this->assertSame(5, $variant['inventoryItem']['availability']['shipToLocationAvailability']['quantity']);
            $this->assertSame('GBP', $variant['offer']['pricingSummary']['price']['currency']);
            $this->assertSame('35', $variant['offer']['categoryId']);
            $this->assertSame('LOC', $variant['offer']['merchantLocationKey']);
            $this->assertSame($variant['sku'], $variant['offer']['sku']);
        }
    }

    public function testSharedAspectsAreCarriedOnEveryVariantAndTheVariationWinsAClash(): void
    {
        $dropdowns = [[
            'title' => 'Size',
            'values' => [['label' => 'S', 'price' => 0.0], ['label' => 'L', 'price' => 1.0]],
        ]];

        $shared = ['Personalization Instructions' => ['Gift Message (optional)'], 'Type' => ['Cake Topper']];
        $with = $this->build($dropdowns, ['aspects' => $shared]);
        foreach ($with['variants'] as $variant) {
            $aspects = $variant['inventoryItem']['product']['aspects'];
            $this->assertSame(['Gift Message (optional)'], $aspects['Personalization Instructions']);
            $this->assertSame(['Cake Topper'], $aspects['Type']);
            $this->assertArrayHasKey('Size', $aspects);
        }

        $without = $this->build($dropdowns, ['aspects' => []]);
        $this->assertArrayNotHasKey(
            'Personalization Instructions',
            $without['variants'][0]['inventoryItem']['product']['aspects']
        );
    }

    public function testGroupCarriesTheSharedSpecificsAndBrandButNotTheVaryingOnes(): void
    {
        $dropdowns = [[
            'title' => 'Size',
            'values' => [['label' => 'S', 'price' => 0.0], ['label' => 'L', 'price' => 1.0]],
        ]];
        $result = $this->build($dropdowns, [
            'brand' => 'FiveWishes',
            'aspects' => ['Type' => ['Cake Topper'], 'Size' => ['Wrong'], 'Personalise' => ['Yes']],
        ]);

        $this->assertSame(
            ['Type' => ['Cake Topper'], 'Personalise' => ['Yes'], 'Brand' => ['FiveWishes']],
            $result['group']['aspects']
        );
    }

    public function testGroupHasNoAspectsKeyWhenThereIsNothingShared(): void
    {
        $dropdowns = [['title' => 'Size', 'values' => [['label' => 'S', 'price' => 1.0]]]];
        $this->assertArrayNotHasKey('aspects', $this->build($dropdowns)['group']);
    }

    public function testAnAdoptedListingKeepsItsGroupKeyItsSkusAndItsVariationName(): void
    {
        $dropdowns = [[
            'title' => 'Size',
            'values' => [['label' => 'Medium', 'price' => 0.0], ['label' => 'Large', 'price' => 2.0]],
        ]];
        $adopted = [
            'group' => 'EBAY-GROUP',
            'variants' => [
                VariantMatcher::comboKey(['Medium']) => 'ebay-c1',
                VariantMatcher::comboKey(['Large']) => 'ebay-c2',
            ],
            'names' => ['Size' => 'Size (Width)'],
        ];
        $shared = ['brand' => 'FiveWishes', 'aspects' => ['Type' => ['Cake Topper']]];
        $result = $this->build($dropdowns, $shared, $adopted);

        $this->assertSame('EBAY-GROUP', $result['groupKey']);
        $this->assertSame(['ebay-c1', 'ebay-c2'], $result['group']['variantSKUs']);
        $this->assertSame(
            [['name' => 'Size (Width)', 'values' => ['Medium', 'Large']]],
            $result['group']['variesBy']['specifications']
        );
        $this->assertSame(
            ['Size (Width)' => ['Large'], 'Type' => ['Cake Topper']],
            $result['variants'][1]['inventoryItem']['product']['aspects']
        );
        $this->assertSame('ebay-c2', $result['variants'][1]['offer']['sku']);
        $this->assertSame('12.00', $result['variants'][1]['offer']['pricingSummary']['price']['value']);
        $this->assertArrayNotHasKey('Size (Width)', $result['group']['aspects']);
    }

    public function testACombinationNewSinceAdoptionGetsAGeneratedSkuAmongTheAdoptedOnes(): void
    {
        $dropdowns = [[
            'title' => 'Size',
            'values' => [['label' => 'Medium', 'price' => 0.0], ['label' => 'Huge', 'price' => 5.0]],
        ]];
        $adopted = ['group' => 'G', 'variants' => [VariantMatcher::comboKey(['Medium']) => 'ebay-c1'], 'names' => []];

        $result = $this->build($dropdowns, [], $adopted);
        $this->assertSame(['ebay-c1', 'TOP-1-V2'], $result['group']['variantSKUs']);
    }

    public function testBrandIsCarriedToVariantsOnlyWhenPresent(): void
    {
        $dropdowns = [['title' => 'Size', 'values' => [['label' => 'S', 'price' => 1.0]]]];

        $with = $this->build($dropdowns, ['brand' => 'Five Wishes']);
        $this->assertSame('Five Wishes', $with['variants'][0]['inventoryItem']['product']['brand']);

        $without = $this->build($dropdowns, ['brand' => null]);
        $this->assertArrayNotHasKey('brand', $without['variants'][0]['inventoryItem']['product']);
    }
}
