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

use BluePrint3D\EbayIntegration\Model\Sync\DescriptionSanitizer;
use BluePrint3D\EbayIntegration\Model\Sync\ItemSpecifics;
use BluePrint3D\EbayIntegration\Model\Sync\PayloadBuilder;
use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Media\Config as MediaConfig;
use Magento\CatalogInventory\Api\Data\StockItemInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Data\Collection;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PayloadBuilderTest extends TestCase
{
    /**
     * @var array Config values returned by the stubbed ScopeConfig, keyed by path.
     */
    private array $config = [];

    /**
     * @var array Category id => data (ebay_category_id, ebay_item_specifics) the stubbed repository returns.
     */
    private array $categories = [];

    /**
     * @var float Quantity the stubbed stock item reports.
     */
    private float $stockQty = 7.0;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject
     */
    private $mediaConfig;

    private function builder(): PayloadBuilder
    {
        $stockItem = $this->createMock(StockItemInterface::class);
        $stockItem->method('getQty')->willReturnCallback(fn () => $this->stockQty);
        $stock = $this->createMock(StockRegistryInterface::class);
        $stock->method('getStockItem')->willReturn($stockItem);

        $scope = $this->createMock(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnCallback(fn ($path) => $this->config[$path] ?? null);

        $this->mediaConfig = $this->createMock(MediaConfig::class);
        $this->mediaConfig->method('getMediaUrl')->willReturnCallback(fn ($f) => 'https://m.test/media' . $f);

        $categories = $this->createStub(CategoryRepositoryInterface::class);
        $categories->method('get')->willReturnCallback(
            fn ($id) => new DataObject($this->categories[$id] ?? [])
        );

        return new PayloadBuilder(
            $stock,
            $categories,
            $scope,
            $this->mediaConfig,
            $this->createMock(LoggerInterface::class),
            new DescriptionSanitizer(),
            new ItemSpecifics()
        );
    }

    private function product(array $data = []): Product
    {
        // Only the methods that reach into Magento's registry/object-manager are stubbed; the magic
        // getters (getName, getDescription, ...) run for real over setData().
        $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()
            ->onlyMethods(['getMediaGalleryImages', 'getFinalPrice', 'getPrice', 'getSku', 'getCategoryIds'])
            ->getMock();
        $product->method('getCategoryIds')->willReturnCallback(fn () => (array)$product->getData('category_ids'));
        $product->method('getMediaGalleryImages')->willReturn(null);
        $product->method('getSku')->willReturnCallback(fn () => $product->getData('sku'));
        $product->method('getFinalPrice')->willReturnCallback(fn () => (float)$product->getData('price'));
        $product->method('getPrice')->willReturnCallback(fn () => (float)$product->getData('price'));
        foreach ($data + ['id' => 1, 'sku' => 'SKU1', 'name' => 'Name', 'description' => 'Desc'] as $k => $v) {
            $product->setData($k, $v);
        }

        return $product;
    }

    private function fullPolicies(): void
    {
        $this->config = [
            'ebay_integration/listing_defaults/payment_policy_id' => 'P',
            'ebay_integration/listing_defaults/fulfillment_policy_id' => 'F',
            'ebay_integration/listing_defaults/return_policy_id' => 'R',
            'ebay_integration/listing_defaults/merchant_location_key' => 'LOC',
        ];
    }

    public function testProductPostagePolicyOverridesTheStoreDefault(): void
    {
        $this->fullPolicies();
        $builder = $this->builder();

        $own = $builder->buildOffer($this->product(['ebay_fulfillment_policy_id' => 'SLOW']), '1');
        $blank = $builder->buildOffer($this->product(['ebay_fulfillment_policy_id' => '']), '1');

        $this->assertSame('SLOW', $own['listingPolicies']['fulfillmentPolicyId']);
        $this->assertSame('F', $blank['listingPolicies']['fulfillmentPolicyId']);
    }

    public function testInventoryItemBasics(): void
    {
        $item = $this->builder()->buildInventoryItem($this->product(), null);

        $this->assertSame('NEW', $item['condition']);
        $this->assertSame('Name', $item['product']['title']);
        $this->assertSame(7, $item['availability']['shipToLocationAvailability']['quantity']);
        $this->assertArrayNotHasKey('aspects', $item['product']);
        $this->assertArrayNotHasKey('brand', $item['product']);
    }

    public function testConditionComesFromProductAttribute(): void
    {
        $item = $this->builder()->buildInventoryItem($this->product(['ebay_condition' => 'USED_EXCELLENT']), null);
        $this->assertSame('USED_EXCELLENT', $item['condition']);
    }

    public function testNegativeStockIsSentAsZero(): void
    {
        $this->stockQty = -3.0;
        $item = $this->builder()->buildInventoryItem($this->product(), null);
        $this->assertSame(0, $item['availability']['shipToLocationAvailability']['quantity']);
    }

    public function testTitleIsTrimmedToEightyCharactersWithoutBreakingMultibyte(): void
    {
        $name = str_repeat('£', 100);
        $item = $this->builder()->buildInventoryItem($this->product(['name' => $name]), null);

        $this->assertSame(80, mb_strlen($item['product']['title']));
        $this->assertTrue(mb_check_encoding($item['product']['title'], 'UTF-8'));
    }

    public function testLongTitleStopsAtANaturalBreakNotMidWord(): void
    {
        $name = 'Personalised Stock Market Trader Cake Topper – Custom Name & Age – Includes 3 Fun Picks '
            . '(Buy, Sell, Hold) – Shares Crypto Finance Birthday Decor Keepsake';

        $this->assertSame(
            'Personalised Stock Market Trader Cake Topper – Custom Name & Age',
            $this->builder()->buildTitle($name)
        );
    }

    public function testLongTitleWithoutSeparatorsStopsAtTheLastWord(): void
    {
        $name = str_repeat('Wonderful ', 12);
        $title = $this->builder()->buildTitle($name);

        $this->assertLessThanOrEqual(80, mb_strlen($title));
        $this->assertSame('Wonderful', substr($title, -9));
    }

    public function testShortTitleLosesHtmlAndExtraWhitespaceOnly(): void
    {
        $this->assertSame('Cake Topper', $this->builder()->buildTitle("<i>Cake</i>  \n Topper"));
    }

    public function testTitleCutExactlyAtEightyKeepsTheWholeLastWord(): void
    {
        $name = str_repeat('a', 79) . ' bbb';
        $this->assertSame(str_repeat('a', 79), $this->builder()->buildTitle($name));
    }

    public function testTitleHasHtmlRemoved(): void
    {
        $item = $this->builder()->buildInventoryItem($this->product(['name' => '<b>Cake</b> Topper']), null);
        $this->assertSame('Cake Topper', $item['product']['title']);
    }

    public function testPersonalizationBecomesAnAspect(): void
    {
        $item = $this->builder()->buildInventoryItem($this->product(), 'Name; Age');
        $this->assertSame(['Name; Age'], $item['product']['aspects']['Personalization Instructions']);
    }

    public function testPersonalizationLongerThanEbaysSpecificLimitIsLeftOff(): void
    {
        $text = 'Name; Age (If Required) (optional); Colour Changes (If Required) (optional)';
        $this->assertGreaterThan(65, mb_strlen($text));

        $item = $this->builder()->buildInventoryItem($this->product(), $text);
        $this->assertArrayNotHasKey('aspects', $item['product']);

        $exact = str_repeat('a', 65);
        $item = $this->builder()->buildInventoryItem($this->product(), $exact);
        $this->assertSame([$exact], $item['product']['aspects']['Personalization Instructions']);
    }

    public function testDescriptionIsSanitised(): void
    {
        $this->fullPolicies();
        $product = $this->product([
            'description' => '<p>Hi <a href="https://x.test">there</a></p><script>x()</script>',
            'price' => 5,
        ]);

        $item = $this->builder()->buildInventoryItem($product, null);
        $offer = $this->builder()->buildOffer($product, '183341');

        // The item gets plain text; the listing buyers see keeps the cleaned-up HTML.
        $this->assertSame('Hi there', $item['product']['description']);
        $this->assertSame('<p>Hi there</p>', $offer['listingDescription']);
    }

    public function testItemDescriptionIsPlainTextWithinEbaysLimitButTheListingKeepsHtml(): void
    {
        $this->fullPolicies();
        $long = '<div data-content-type="row"><p>' . str_repeat('Hand finished topper. ', 600) . '</p></div>';
        $product = $this->product(['description' => $long, 'price' => 5]);

        $item = $this->builder()->buildInventoryItem($product, null);
        $offer = $this->builder()->buildOffer($product, '183341');

        $this->assertLessThanOrEqual(3500, mb_strlen($item['product']['description']));
        $this->assertLessThanOrEqual(3800, strlen($item['product']['description']));
        $this->assertStringNotContainsString('<', $item['product']['description']);
        $this->assertStringContainsString('<p>', $offer['listingDescription']);
        $this->assertStringNotContainsString('data-content-type', $offer['listingDescription']);
    }

    public function testProductNoteIsPutAtTheTopOfBothDescriptions(): void
    {
        $item = $this->builder()->buildInventoryItem(
            $this->product(['ebay_personalisation_note' => "Name & age\nUp to 5 colours"]),
            null
        );

        $this->assertStringStartsWith('Personalisation: Name & age', $item['product']['description']);
        $this->assertStringContainsString('Up to 5 colours', $item['product']['description']);
        $this->assertStringEndsWith('Desc', $item['product']['description']);

        $this->fullPolicies();
        $offer = $this->builder()->buildOffer(
            $this->product(['ebay_personalisation_note' => 'Name & age']),
            '183341'
        );
        $this->assertStringStartsWith(
            '<p><strong>Personalisation:</strong> Name &amp; age</p>',
            $offer['listingDescription']
        );
    }

    public function testStoreDefaultNoteAppliesToPersonalisableProductsOnly(): void
    {
        $this->config['ebay_integration/sync_settings/default_personalisation_note'] = 'Type your details';
        $this->config['ebay_integration/listing_defaults/default_item_specifics'] = 'Personalise=Yes';
        $personalisable = $this->builder()->getPersonalisationNote($this->product());
        $this->assertSame('Type your details', $personalisable);

        $this->config['ebay_integration/listing_defaults/default_item_specifics'] = 'Colour=Red';
        $this->assertSame('', $this->builder()->getPersonalisationNote($this->product()));
    }

    public function testProductNoteBeatsTheStoreDefaultAndBlankFallsBack(): void
    {
        $this->config['ebay_integration/sync_settings/default_personalisation_note'] = 'Default';
        $this->config['ebay_integration/listing_defaults/default_item_specifics'] = 'Personalise=Yes';

        $this->assertSame(
            'Mine',
            $this->builder()->getPersonalisationNote($this->product(['ebay_personalisation_note' => ' Mine ']))
        );
        $this->assertSame(
            'Default',
            $this->builder()->getPersonalisationNote($this->product(['ebay_personalisation_note' => '  ']))
        );
    }

    public function testChoicesTheListingCannotOfferAreAskedForInTheNote(): void
    {
        $product = $this->product([
            'ebay_personalisation_note' => 'Name and age',
            'ebay_choices_to_ask_for' => 'Design Style (Classic/Modern)',
        ]);

        $this->assertSame(
            "Name and age\nPlease also tell us your choice of: Design Style (Classic/Modern)",
            $this->builder()->getPersonalisationNote($product)
        );
    }

    public function testNoNoteLeavesDescriptionsUnchanged(): void
    {
        $item = $this->builder()->buildInventoryItem($this->product(), null);
        $this->assertSame('Desc', $item['product']['description']);
    }

    public function testDescriptionFallsBackToName(): void
    {
        $item = $this->builder()->buildInventoryItem($this->product(['description' => '']), null);
        $this->assertSame('Name', $item['product']['description']);
    }

    public function testBrandPrefersProductThenManufacturerThenDefault(): void
    {
        $this->config['ebay_integration/listing_defaults/default_brand'] = 'Default Co';
        $builder = $this->builder();

        $this->assertSame('Own', $builder->getBrand($this->product(['brand' => 'Own', 'manufacturer' => 'Maker'])));
        $this->assertSame('Maker', $builder->getBrand($this->product(['manufacturer' => 'Maker'])));
        $this->assertSame('Default Co', $builder->getBrand($this->product()));
    }

    public function testBrandIsNullWhenNothingConfigured(): void
    {
        $this->assertNull($this->builder()->getBrand($this->product()));
    }

    public function testBrandIsAddedToInventoryItemAndCapped(): void
    {
        $item = $this->builder()->buildInventoryItem($this->product(['brand' => str_repeat('B', 100)]), null);
        $this->assertSame(65, mb_strlen($item['product']['brand']));
    }

    public function testMpnItemSpecificIsSentWithTheBrand(): void
    {
        $this->config['ebay_integration/listing_defaults/default_brand'] = 'Default Co';
        $this->config['ebay_integration/listing_defaults/default_item_specifics'] = 'MPN=Does not apply';

        $item = $this->builder()->buildInventoryItem($this->product(), null);

        $this->assertSame('Default Co', $item['product']['brand']);
        $this->assertSame('Does not apply', $item['product']['mpn']);
    }

    public function testMpnUsesTheBrandItemSpecificWhenThereIsNoOtherBrand(): void
    {
        $this->config['ebay_integration/listing_defaults/default_item_specifics']
            = "Brand=Unbranded\nMPN=Does not apply";

        $item = $this->builder()->buildInventoryItem($this->product(), null);

        $this->assertSame('Unbranded', $item['product']['brand']);
        $this->assertSame('Does not apply', $item['product']['mpn']);
    }

    public function testNoMpnIsSentUnlessSet(): void
    {
        $this->config['ebay_integration/listing_defaults/default_brand'] = 'Default Co';

        $item = $this->builder()->buildInventoryItem($this->product(), null);

        $this->assertArrayNotHasKey('mpn', $item['product']);
    }

    public function testImageUrlsAreOrderedByPositionAndCappedAtTwentyFour(): void
    {
        $images = [];
        for ($i = 30; $i >= 1; $i--) {
            $images[] = new DataObject(['position' => $i, 'file' => "/img{$i}.jpg"]);
        }
        $gallery = $this->createMock(Collection::class);
        $gallery->method('getSize')->willReturn(count($images));
        $gallery->method('getItems')->willReturn($images);

        $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()
            ->onlyMethods(['getMediaGalleryImages', 'getCategoryIds'])->getMock();
        $product->method('getMediaGalleryImages')->willReturn($gallery);
        $product->method('getCategoryIds')->willReturn([]);
        $product->setData('id', 1);
        $product->setData('name', 'N');

        $item = $this->builder()->buildInventoryItem($product, null);

        $this->assertCount(24, $item['product']['imageUrls']);
        $this->assertSame('https://m.test/media/img1.jpg', $item['product']['imageUrls'][0]);
        $this->assertSame('https://m.test/media/img24.jpg', $item['product']['imageUrls'][23]);
    }

    public function testCategoryItemSpecificsAreSentAsAspects(): void
    {
        $this->categories = [
            9 => ['ebay_category_id' => '183341', 'ebay_item_specifics' => "Type=Cake Topper\nPersonalise=Yes"],
        ];
        $item = $this->builder()->buildInventoryItem($this->product(['category_ids' => [9]]), null);

        $this->assertSame(['Type' => ['Cake Topper'], 'Personalise' => ['Yes']], $item['product']['aspects']);
    }

    public function testCategorySpecificsOverrideTheStoreDefaultsAndPersonalizationIsAdded(): void
    {
        $this->config['ebay_integration/listing_defaults/default_item_specifics'] = "Type=Other\nMaterial=Acrylic";
        $this->categories = [9 => ['ebay_category_id' => '183341', 'ebay_item_specifics' => 'Type=Cake Topper']];
        $item = $this->builder()->buildInventoryItem($this->product(['category_ids' => [9]]), 'Name; Age');

        $this->assertSame(
            [
                'Type' => ['Cake Topper'],
                'Material' => ['Acrylic'],
                'Personalization Instructions' => ['Name; Age'],
            ],
            $item['product']['aspects']
        );
    }

    public function testStoreDefaultsApplyWhenTheCategoryHasNoSpecifics(): void
    {
        $this->config['ebay_integration/listing_defaults/default_item_specifics'] = 'Material=Acrylic';
        $this->categories = [9 => ['ebay_category_id' => '183341']];

        $this->assertSame(
            ['Material' => ['Acrylic']],
            $this->builder()->getItemSpecifics($this->product(['category_ids' => [9]]))
        );
    }

    public function testCategoryIdComesFromTheFirstMappedCategory(): void
    {
        $this->categories = [3 => ['ebay_category_id' => ' '], 9 => ['ebay_category_id' => '183341']];
        $this->assertSame('183341', $this->builder()->getEbayCategoryId($this->product(['category_ids' => [3, 9]])));
        $this->assertNull($this->builder()->getEbayCategoryId($this->product(['category_ids' => [3]])));
    }

    public function testNoGalleryMeansNoImages(): void
    {
        $item = $this->builder()->buildInventoryItem($this->product(), null);
        $this->assertSame([], $item['product']['imageUrls']);
    }

    public function testIncompleteSetupNamesWhatIsMissing(): void
    {
        $this->config = ['ebay_integration/listing_defaults/payment_policy_id' => 'P'];

        try {
            $this->builder()->buildOffer($this->product(), '183341');
            $this->fail('Expected the incomplete setup to be refused');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString(
                'Fulfillment (shipping) policy, Return policy, Inventory Location',
                $e->getMessage()
            );
            $this->assertStringNotContainsString('Payment policy', $e->getMessage());
        }
    }

    public function testOfferRequiresAllListingDefaults(): void
    {
        $this->fullPolicies();
        unset($this->config['ebay_integration/listing_defaults/merchant_location_key']);

        $this->expectException(LocalizedException::class);
        $this->builder()->buildOffer($this->product(['price' => 10]), '35');
    }

    public function testOfferShape(): void
    {
        $this->fullPolicies();
        $offer = $this->builder()->buildOffer($this->product(['price' => 12.5]), '35');

        $this->assertSame('SKU1', $offer['sku']);
        $this->assertSame('EBAY_GB', $offer['marketplaceId']);
        $this->assertSame('FIXED_PRICE', $offer['format']);
        $this->assertSame('35', $offer['categoryId']);
        $this->assertSame(7, $offer['availableQuantity']);
        $this->assertSame('LOC', $offer['merchantLocationKey']);
        $this->assertSame('P', $offer['listingPolicies']['paymentPolicyId']);
        $this->assertSame('12.50', $offer['pricingSummary']['price']['value']);
        $this->assertSame('GBP', $offer['pricingSummary']['price']['currency']);
    }

    public function testCurrencyFollowsMarketplace(): void
    {
        $this->fullPolicies();
        $this->config['ebay_integration/api/marketplace_id'] = 'EBAY_DE';
        $offer = $this->builder()->buildOffer($this->product(['price' => 1]), '35');

        $this->assertSame('EUR', $offer['pricingSummary']['price']['currency']);
        $this->assertSame('EBAY_DE', $offer['marketplaceId']);
    }

    public function testCalculatedPricePrefersFinalPrice(): void
    {
        $product = $this->createMock(Product::class);
        $product->method('getFinalPrice')->willReturn(17.5);
        $product->method('getPrice')->willReturn(25.0);

        $this->assertSame(17.5, $this->builder()->getCalculatedPrice($product));
    }

    public function testCalculatedPriceFallsBackToPrice(): void
    {
        $product = $this->createMock(Product::class);
        $product->method('getFinalPrice')->willReturn(0);
        $product->method('getPrice')->willReturn(25.0);

        $this->assertSame(25.0, $this->builder()->getCalculatedPrice($product));
    }
}
