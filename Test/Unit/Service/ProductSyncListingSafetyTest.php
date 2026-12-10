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

use BluePrint3D\EbayIntegration\Model\Sync\ErrorTranslator;
use BluePrint3D\EbayIntegration\Model\Sync\InventoryPayloadBuilder;
use BluePrint3D\EbayIntegration\Model\Sync\PayloadBuilder;
use BluePrint3D\EbayIntegration\Model\Sync\VariantMatcher;
use BluePrint3D\EbayIntegration\Service\EbayClient;
use BluePrint3D\EbayIntegration\Service\EbayCustomOptionManager;
use BluePrint3D\EbayIntegration\Service\ListingAdopter;
use BluePrint3D\EbayIntegration\Service\ProductSync;
use BluePrint3D\EbayIntegration\Service\RequiredAspects;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Action as ProductAction;
use Magento\CatalogInventory\Api\Data\StockItemInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A sync must never end a live listing, and never report success for one buyers cannot see.
 */
class ProductSyncListingSafetyTest extends TestCase
{
    /** @var array[] Every call made to eBay: [method, endpoint]. */
    private array $calls = [];

    /** @var array Offer ID => eBay status; offers not listed here are PUBLISHED. */
    private array $offerStatus = [];

    /** @var array Attribute values written back to the product. */
    private array $saved = [];

    /** @var array The priced dropdowns the product has. */
    private array $dropdowns = [];

    private function sync(): ProductSync
    {
        $client = $this->createStub(EbayClient::class);
        $client->method('request')->willReturnCallback(
            function (string $endpoint, string $method = 'GET', array $params = []) {
                $this->calls[] = [$method, $endpoint];
                if ($endpoint === 'sell/inventory/v1/offer/publish_by_inventory_item_group') {
                    $this->offerStatus = [];
                    return ['listingId' => '111'];
                }
                if ($method === 'POST' && $endpoint === 'sell/inventory/v1/offer') {
                    return ['offerId' => 'new-' . $params['sku']];
                }
                if ($method === 'GET' && preg_match('#^sell/inventory/v1/offer/([^/]+)$#', $endpoint, $m)) {
                    $status = $this->offerStatus[$m[1]] ?? 'PUBLISHED';
                    return ['status' => $status, 'listing' => ['listingStatus' => 'ACTIVE']];
                }
                return [];
            }
        );

        $action = $this->createStub(ProductAction::class);
        $action->method('updateAttributes')->willReturnCallback(function ($ids, array $values) use ($action) {
            $this->saved = $values + $this->saved;
            return $action;
        });

        $payload = $this->createStub(PayloadBuilder::class);
        $payload->method('getEbayCategoryId')->willReturn('183341');
        $payload->method('getCalculatedPrice')->willReturn(10.0);
        $payload->method('buildInventoryItem')->willReturn(
            ['condition' => 'NEW', 'product' => ['title' => 'T', 'description' => 'D', 'imageUrls' => []]]
        );
        $payload->method('buildOffer')->willReturn([
            'sku' => 'SKU', 'marketplaceId' => 'EBAY_GB', 'categoryId' => '183341', 'listingDescription' => '',
            'listingPolicies' => [], 'merchantLocationKey' => 'L',
            'pricingSummary' => ['price' => ['currency' => 'GBP']],
        ]);

        $options = $this->createStub(EbayCustomOptionManager::class);
        $options->method('extractPricedDropdowns')->willReturnCallback(fn () => $this->dropdowns);

        $stockItem = $this->createStub(StockItemInterface::class);
        $stockItem->method('getQty')->willReturn(5);
        $stock = $this->createStub(StockRegistryInterface::class);
        $stock->method('getStockItem')->willReturn($stockItem);

        return new ProductSync(
            $client,
            $this->createStub(ScopeConfigInterface::class),
            $action,
            $this->createStub(LoggerInterface::class),
            $options,
            $payload,
            new InventoryPayloadBuilder(),
            $stock,
            new Json(),
            new ErrorTranslator(),
            $this->createStub(RequiredAspects::class),
            $this->createStub(ListingAdopter::class)
        );
    }

    private function product(array $data): Product
    {
        $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()
            ->onlyMethods(['getSku', 'getId'])->getMock();
        $product->method('getSku')->willReturn('SKU');
        $product->method('getId')->willReturn(3);
        foreach ($data as $key => $value) {
            $product->setData($key, $value);
        }

        return $product;
    }

    private function dropdown(string $title, array $labels): array
    {
        return ['title' => $title, 'values' => array_map(fn ($l) => ['label' => $l, 'price' => 0.0], $labels)];
    }

    /**
     * A variation listing as the module published it: SKU-V1 and SKU-V2.
     */
    private function publishedVariationProduct(): Product
    {
        return $this->product(['ebay_listing_id' => '111', 'ebay_offer_id' => '{"SKU-V1":"o1","SKU-V2":"o2"}']);
    }

    private function writes(): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c[0] !== 'GET'));
    }

    private function published(): bool
    {
        return in_array(['POST', 'sell/inventory/v1/offer/publish_by_inventory_item_group'], $this->calls, true);
    }

    private function assertSyncFails(Product $product, string $expected): void
    {
        try {
            $this->sync()->syncRealTime($product);
            $this->fail('The sync should have been refused');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString($expected, $e->getMessage());
        }
        $this->assertStringContainsString('FAILED', $this->saved['ebay_last_sync']);
    }

    public function testAnOptionAddedAfterTakeoverSendsNothing(): void
    {
        $sizes = ['Small', 'Medium', 'Large'];
        $variants = [];
        foreach ($sizes as $i => $size) {
            $variants[VariantMatcher::comboKey([$size])] = 'c' . ($i + 1);
        }
        $this->dropdowns = [$this->dropdown('Size', $sizes), $this->dropdown('Message', ['A', 'B'])];
        $product = $this->product([
            'ebay_listing_id' => '111',
            'ebay_offer_id' => '{"c1":"o1","c2":"o2","c3":"o3"}',
            'ebay_sku_map' => json_encode(['group' => 'G', 'variants' => $variants, 'names' => []]),
        ]);

        $this->assertSyncFails($product, 'would end the live listing');
        $this->assertSame([], $this->writes());
    }

    public function testAnOutOfDateTakeoverRecordCannotRemoveLiveVariations(): void
    {
        // Taken over as c1/c2, later relisted by hand as SKU-V1/V2: the record still names c1/c2.
        $variants = [VariantMatcher::comboKey(['S']) => 'c1', VariantMatcher::comboKey(['L']) => 'c2'];
        $this->dropdowns = [$this->dropdown('Size', ['S', 'L'])];
        $product = $this->product([
            'ebay_listing_id' => '111',
            'ebay_offer_id' => '{"SKU-V1":"o1","SKU-V2":"o2"}',
            'ebay_sku_map' => json_encode(['group' => 'G', 'variants' => $variants, 'names' => ['Size' => 'Size']]),
        ]);

        $this->assertSyncFails($product, 'would be removed');
        $this->assertSame([], $this->writes());
    }

    public function testASingleItemListingIsNotTurnedIntoVariations(): void
    {
        $this->dropdowns = [$this->dropdown('Size', ['S', 'L'])];
        $product = $this->product(['ebay_listing_id' => '111', 'ebay_offer_id' => 'o1']);

        $this->assertSyncFails($product, 'is a single item');
        $this->assertSame([], $this->writes());
    }

    public function testAVariationListingIsNotTurnedIntoASingleItem(): void
    {
        $this->assertSyncFails($this->publishedVariationProduct(), 'has variations');
        $this->assertSame([], $this->writes());
    }

    public function testAnOrdinaryResaveSucceedsWithoutPublishingAgain(): void
    {
        $this->dropdowns = [$this->dropdown('Size', ['S', 'L'])];

        $this->assertSame('111', $this->sync()->syncRealTime($this->publishedVariationProduct()));
        $this->assertFalse($this->published());
        $this->assertStringContainsString('OK', $this->saved['ebay_last_sync']);
    }

    public function testAListingThatIsNoLongerLiveIsReportedAsFailed(): void
    {
        $this->dropdowns = [$this->dropdown('Size', ['S', 'L'])];
        $this->offerStatus = ['o1' => 'UNPUBLISHED', 'o2' => 'UNPUBLISHED'];

        $this->assertSyncFails($this->publishedVariationProduct(), 'not showing this product as live');
        $this->assertFalse($this->published(), 'An ended listing must not be relisted behind the seller\'s back');
    }

    public function testAVariationAddedToALiveListingIsPublished(): void
    {
        $this->dropdowns = [$this->dropdown('Size', ['S', 'L', 'XL'])];
        $this->offerStatus = ['new-SKU-V3' => 'UNPUBLISHED'];

        $this->sync()->syncRealTime($this->publishedVariationProduct());

        $this->assertTrue($this->published());
        $this->assertStringContainsString('new-SKU-V3', $this->saved['ebay_offer_id']);
    }

    public function testClearingBothIdsForgetsTheOldTakeover(): void
    {
        $this->dropdowns = [$this->dropdown('Size', ['S', 'L'])];
        $product = $this->product([
            'ebay_sku_map' => json_encode(['group' => 'G', 'variants' => ['old' => 'c1'], 'names' => []]),
        ]);

        $this->assertSame('111', $this->sync()->syncRealTime($product));
        $this->assertSame('', $this->saved['ebay_sku_map']);
    }
}
