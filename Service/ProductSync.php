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
namespace BluePrint3D\EbayIntegration\Service;

use Magento\Catalog\Model\Product;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Catalog\Model\ResourceModel\Product\Action as ProductAction;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Psr\Log\LoggerInterface;
use BluePrint3D\EbayIntegration\Model\Sync\PayloadBuilder;
use BluePrint3D\EbayIntegration\Model\Sync\ErrorTranslator;
use BluePrint3D\EbayIntegration\Model\Sync\InventoryPayloadBuilder;
use BluePrint3D\EbayIntegration\Model\Sync\VariantMatcher;

/**
 * Class ProductSync
 * Orchestrates pushing product data to eBay via the Sell Inventory API.
 *
 * Structurally simpler than Etsy in one respect: eBay's inventory_item endpoint is a
 * full upsert (PUT), so there's no create-vs-update branch for it, and no "ghost
 * listing" recovery needed there. The offer and (for variations) inventory item group
 * still need their own create-or-adopt-existing handling, since eBay errors if you try
 * to create a second offer for a SKU/marketplace pair that already has one.
 */
class ProductSync
{
    /**
     * @var EbayClient
     */
    protected $ebayClient;

    /**
     * @var ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * @var ProductAction
     */
    protected $productAction;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @var EbayCustomOptionManager
     */
    protected $customOptionManager;

    /**
     * @var PayloadBuilder
     */
    protected $payloadBuilder;

    /**
     * @var InventoryPayloadBuilder
     */
    protected $inventoryPayloadBuilder;

    /**
     * @var StockRegistryInterface
     */
    protected $stockRegistry;

    /**
     * @var Json
     */
    protected $json;

    /**
     * @var ErrorTranslator
     */
    protected $errorTranslator;

    /**
     * @var RequiredAspects
     */
    protected $requiredAspects;

    /**
     * @var ListingAdopter
     */
    protected $listingAdopter;

    /**
     * @var string|null Message about what the last sync did when it was not an ordinary sync.
     */
    private $report;

    /**
     * ProductSync constructor.
     *
     * @param EbayClient $ebayClient
     * @param ScopeConfigInterface $scopeConfig
     * @param ProductAction $productAction
     * @param LoggerInterface $logger
     * @param EbayCustomOptionManager $customOptionManager
     * @param PayloadBuilder $payloadBuilder
     * @param InventoryPayloadBuilder $inventoryPayloadBuilder
     * @param StockRegistryInterface $stockRegistry
     * @param Json $json
     * @param ErrorTranslator $errorTranslator
     * @param RequiredAspects $requiredAspects
     * @param ListingAdopter $listingAdopter
     */
    public function __construct(
        EbayClient $ebayClient,
        ScopeConfigInterface $scopeConfig,
        ProductAction $productAction,
        LoggerInterface $logger,
        EbayCustomOptionManager $customOptionManager,
        PayloadBuilder $payloadBuilder,
        InventoryPayloadBuilder $inventoryPayloadBuilder,
        StockRegistryInterface $stockRegistry,
        Json $json,
        ErrorTranslator $errorTranslator,
        RequiredAspects $requiredAspects,
        ListingAdopter $listingAdopter
    ) {
        $this->ebayClient = $ebayClient;
        $this->scopeConfig = $scopeConfig;
        $this->productAction = $productAction;
        $this->logger = $logger;
        $this->customOptionManager = $customOptionManager;
        $this->payloadBuilder = $payloadBuilder;
        $this->inventoryPayloadBuilder = $inventoryPayloadBuilder;
        $this->stockRegistry = $stockRegistry;
        $this->json = $json;
        $this->errorTranslator = $errorTranslator;
        $this->requiredAspects = $requiredAspects;
        $this->listingAdopter = $listingAdopter;
    }

    /**
     * Synchronize a single product to eBay immediately.
     *
     * @param Product $product
     * @return string|int|null The live eBay listing ID once published.
     * @throws LocalizedException
     */
    public function syncRealTime(Product $product)
    {
        try {
            $listingId = $this->runSync($product);
        } catch (\Exception $e) {
            $this->recordResult($product, 'FAILED: ' . $e->getMessage());
            throw $e;
        }
        $this->recordResult($product, 'OK: ' . ($this->report ?: 'synced to eBay.'));

        return $listingId;
    }

    /**
     * Run the sync and turn any failure into a plain-English message, keeping the raw detail in the log.
     *
     * @param Product $product
     * @return string|int|null
     * @throws LocalizedException
     */
    private function runSync(Product $product)
    {
        $label = 'eBay sync failed for ' . $product->getSku() . ': ';
        $categoryId = $this->payloadBuilder->getEbayCategoryId($product);
        if (!$categoryId) {
            throw new LocalizedException(__(
                '%1this product has no eBay category. Open its Magento category (for example Cake Toppers) and '
                . 'fill in "eBay Category ID", then save again.',
                $label
            ));
        }

        try {
            $this->forgetPreviousListing($product);
            $pricedDropdowns = $this->customOptionManager->extractPricedDropdowns($product);
            // Read by the payload builder, which asks the buyer for these in the description.
            $product->setData(
                'ebay_choices_to_ask_for',
                $this->customOptionManager->describeChoicesOutsideTakeover($product)
            );

            if ($this->needsAdoption($product)) {
                return $this->adoptListing($product, $pricedDropdowns);
            }
            $this->assertSameListingShape($product, !empty($pricedDropdowns));

            if (!empty($pricedDropdowns)) {
                return $this->syncAsVariationGroup($product, $categoryId, $pricedDropdowns);
            }

            return $this->syncAsSingleOffer($product, $categoryId);
        } catch (\Exception $e) {
            $raw = $e->getMessage();
            $extra = $this->requiredAspects->describeIfMissing($raw, $categoryId);
            $translated = $this->errorTranslator->translate($raw);
            $this->logger->error(
                'EBAY SYNC FAILED [' . ($translated['code'] ?? 'own') . '] SKU ' . $product->getSku() . ': ' . $raw
                . $extra
                . $this->describePicturesIfRejected($raw, $product)
                . $this->describeVariationsIfRejected($raw, $product)
            );

            $text = $translated['text'];
            if ($translated['code'] === 'EBAY-25002' && $extra !== '') {
                $text .= ' (' . ltrim($extra, ' |') . ')';
            }
            $ref = $translated['code'] !== null
                ? ' (Reference ' . $translated['code'] . '; full details are in var/log/system.log.)'
                : '';

            throw new LocalizedException(__('%1%2%3', $label, $text, $ref));
        }
    }

    /**
     * Start clean when both eBay IDs have been cleared from the product, to list it afresh.
     *
     * The stored SKU map belongs to the old listing and must not shape the new one.
     *
     * @param Product $product
     * @return void
     */
    private function forgetPreviousListing(Product $product): void
    {
        if (trim((string)$product->getData('ebay_listing_id')) !== ''
            || trim((string)$product->getData('ebay_offer_id')) !== ''
            || trim((string)$product->getData('ebay_sku_map')) === ''
        ) {
            return;
        }

        $this->productAction->updateAttributes([$product->getId()], ['ebay_sku_map' => ''], 0);
        $product->setData('ebay_sku_map', null);
    }

    /**
     * Refuse to turn a live single-item listing into a variation listing, or the other way round.
     *
     * That cannot be done in place on eBay: the new items would sit unpublished beside the old listing.
     *
     * @param Product $product
     * @param bool $wantsVariations
     * @return void
     * @throws LocalizedException
     */
    private function assertSameListingShape(Product $product, bool $wantsVariations): void
    {
        $offerId = trim((string)$product->getData('ebay_offer_id'));
        if (trim((string)$product->getData('ebay_listing_id')) === '' || $offerId === '') {
            return;
        }

        $hasVariations = $offerId[0] === '{';
        if ($hasVariations === $wantsVariations) {
            return;
        }

        throw new LocalizedException(__(
            'Nothing was sent to eBay. The listing on eBay %1, but the product now %2. Put the options back '
            . 'the way they were, or end the listing in eBay Seller Hub, clear eBay Listing ID and eBay Offer '
            . 'ID on the product, and save to list it fresh.',
            $hasVariations ? 'has variations' : 'is a single item',
            $wantsVariations ? 'has options that need variations' : 'has no options that make variations'
        ));
    }

    /**
     * A taken-over listing must keep every variation it currently has on eBay.
     *
     * The takeover record can fall behind the listing (one relisted by hand, say), so the offers stored on
     * the product are checked as well as the record.
     *
     * @param Product $product
     * @param string[] $variantSkus The SKUs about to be sent.
     * @return void
     * @throws LocalizedException
     */
    private function assertKeepsLiveVariations(Product $product, array $variantSkus): void
    {
        if (trim((string)$product->getData('ebay_listing_id')) === '') {
            return;
        }

        $live = array_map('strval', array_keys($this->decodeOfferIdMap($product->getData('ebay_offer_id'))));
        $dropped = array_diff($live, $variantSkus);
        if (!$dropped) {
            return;
        }

        throw new LocalizedException(__(
            'Nothing was sent to eBay. %1 variation(s) now on the live listing would be removed, which can end '
            . 'it. The record of this listing\'s takeover is out of date; contact support, or end the listing '
            . 'in eBay Seller Hub, clear eBay Listing ID and eBay Offer ID on the product, and save to list it '
            . 'fresh.',
            count($dropped)
        ));
    }

    /**
     * Whether eBay shows an offer as published on a listing that has not ended.
     *
     * @param string $offerId
     * @return bool
     */
    private function isOfferLive(string $offerId): bool
    {
        $offer = $this->ebayClient->request('sell/inventory/v1/offer/' . rawurlencode($offerId));

        return ($offer['status'] ?? '') === 'PUBLISHED'
            && ($offer['listing']['listingStatus'] ?? '') !== 'ENDED';
    }

    /**
     * Never report success for something buyers cannot see.
     *
     * @param string $offerId
     * @param string $listingId
     * @return void
     * @throws LocalizedException
     */
    private function assertOfferLive(string $offerId, string $listingId): void
    {
        if ($this->isOfferLive($offerId)) {
            return;
        }

        throw new LocalizedException(__(
            'eBay is not showing this product as live: listing %1 has ended or part of it is unpublished. '
            . 'Check it in eBay Seller Hub. To list it again, clear eBay Listing ID on the product and save.',
            $listingId
        ));
    }

    /**
     * After updating an existing variation listing, confirm it is live and publish any variation added to it.
     *
     * @param array $offerIdMap SKU => offer ID, as just sent.
     * @param array $knownOfferIds SKU => offer ID stored before this sync.
     * @param string $groupKey
     * @param string $marketplaceId
     * @param string $listingId
     * @return void
     * @throws LocalizedException
     */
    private function confirmVariationsLive(
        array $offerIdMap,
        array $knownOfferIds,
        string $groupKey,
        string $marketplaceId,
        string $listingId
    ): void {
        // One offer that was already there shows whether the listing itself is still up.
        $candidates = array_intersect_key($offerIdMap, $knownOfferIds) ?: $offerIdMap;
        $this->assertOfferLive((string)reset($candidates), $listingId);

        $added = array_diff_key($offerIdMap, $knownOfferIds);
        $unpublished = array_filter($added, fn ($offerId) => !$this->isOfferLive((string)$offerId));
        if (!$unpublished) {
            return;
        }

        $this->publishGroup($groupKey, $marketplaceId);
        foreach ($unpublished as $offerId) {
            $this->assertOfferLive((string)$offerId, $listingId);
        }
    }

    /**
     * Publish every offer of a variation group as one listing.
     *
     * @param string $groupKey
     * @param string $marketplaceId
     * @return string|null The listing ID.
     * @throws LocalizedException
     */
    private function publishGroup(string $groupKey, string $marketplaceId): ?string
    {
        $response = $this->ebayClient->request(
            'sell/inventory/v1/offer/publish_by_inventory_item_group',
            'POST',
            ['inventoryItemGroupKey' => $groupKey, 'marketplaceId' => $marketplaceId]
        );

        return $response['listingId'] ?? null;
    }

    /**
     * Remember how the last sync went on the product, for the eBay tab.
     *
     * Best effort: a failure to record never hides the sync's own outcome.
     *
     * @param Product $product
     * @param string $result
     * @return void
     */
    private function recordResult(Product $product, string $result): void
    {
        try {
            $this->productAction->updateAttributes(
                [$product->getId()],
                ['ebay_last_sync' => gmdate('d M Y H:i') . ' UTC - ' . mb_substr($result, 0, 2000)],
                0
            );
        } catch (\Exception $e) {
            $this->logger->warning('EBAY SYNC: could not record the sync result: ' . $e->getMessage());
        }
    }

    /**
     * Whether the product points at an eBay listing the module did not create and has not taken over yet.
     *
     * A listing ID without an offer ID can only mean someone pasted an existing eBay item number into
     * the product; listings the module publishes always get their offer ID stored first.
     *
     * @param Product $product
     * @return bool
     */
    public function needsAdoption(Product $product): bool
    {
        return trim((string)$product->getData('ebay_listing_id')) !== ''
            && trim((string)$product->getData('ebay_offer_id')) === '';
    }

    /**
     * What the last sync did when it was not an ordinary one, such as taking over a listing.
     *
     * Returned once, then cleared.
     *
     * @return string|null
     */
    public function consumeReport(): ?string
    {
        $report = $this->report;
        $this->report = null;

        return $report;
    }

    /**
     * Take over an existing eBay listing.
     *
     * Converts it, works out which eBay SKU is which option combination, and remembers that. Pushes
     * nothing of Magento's data yet; the next save does that.
     *
     * The raw migration result is stored before matching so that, if the variations do not match, fixing
     * the Magento options and saving again does not ask eBay to convert the listing a second time.
     *
     * @param Product $product
     * @param array $pricedDropdowns
     * @return string
     * @throws LocalizedException
     */
    private function adoptListing(Product $product, array $pricedDropdowns)
    {
        $listingId = trim((string)$product->getData('ebay_listing_id'));
        $migrated = (array)($this->decodeOfferIdMap($product->getData('ebay_sku_map'))['migrated'] ?? []);

        if (!$migrated) {
            $migrated = $this->listingAdopter->migrate($listingId);
            $this->productAction->updateAttributes(
                [$product->getId()],
                ['ebay_sku_map' => $this->json->serialize(['migrated' => $migrated])],
                0
            );
        }

        $result = $this->listingAdopter->resolve($migrated, $pricedDropdowns);

        $offerValue = isset($result['map']['single'])
            ? (string)reset($migrated)
            : $this->json->serialize($migrated);
        $this->productAction->updateAttributes(
            [$product->getId()],
            ['ebay_sku_map' => $this->json->serialize($result['map']), 'ebay_offer_id' => $offerValue],
            0
        );

        $this->report = (string)__(
            'Took over eBay listing %1 (%2 variant(s) matched). Its item specifics were kept and nothing else '
            . 'was changed. Save the product again to bring the listing up to date from Magento.',
            $listingId,
            $result['variants']
        );

        return $listingId;
    }

    /**
     * When eBay rejects pictures on an adopted listing, show how its pictures are set up.
     *
     * Best effort and read-only; empty for any other error or if the lookup fails.
     *
     * @param string $errorMessage
     * @param Product $product
     * @return string
     */
    private function describePicturesIfRejected(string $errorMessage, Product $product): string
    {
        if (!preg_match('/25014|picture/i', $errorMessage)) {
            return '';
        }

        try {
            $map = $this->decodeOfferIdMap($product->getData('ebay_sku_map'));
            $parts = [];
            if (!empty($map['group'])) {
                $group = $this->ebayClient->request(
                    'sell/inventory/v1/inventory_item_group/' . rawurlencode((string)$map['group'])
                );
                $parts[] = 'group ' . $map['group'] . ': ' . $this->describeUrls((array)($group['imageUrls'] ?? []))
                    . '; pictures vary by: '
                    . (implode(', ', (array)($group['variesBy']['aspectsImageVariesBy'] ?? [])) ?: 'nothing');
            }
            foreach (array_slice((array)($map['variants'] ?? ['' => $map['single'] ?? '']), 0, 5) as $sku) {
                if ($sku === '') {
                    continue;
                }
                $item = $this->ebayClient->request('sell/inventory/v1/inventory_item/' . rawurlencode((string)$sku));
                $parts[] = 'item ' . $sku . ': ' . $this->describeUrls((array)($item['product']['imageUrls'] ?? []));
            }

            return $parts ? ' | Pictures on eBay now - ' . implode(' / ', $parts) : '';
        } catch (\Exception $e) {
            return '';
        }
    }

    /**
     * When eBay says the variations do not match the group, show the values eBay holds for each.
     *
     * Best effort and read-only; empty for any other error or if the lookup fails.
     *
     * @param string $errorMessage
     * @param Product $product
     * @return string
     */
    private function describeVariationsIfRejected(string $errorMessage, Product $product): string
    {
        if (!preg_match('/25013|variation specifics/i', $errorMessage)) {
            return '';
        }

        try {
            $map = $this->decodeOfferIdMap($product->getData('ebay_sku_map'));
            if (empty($map['group'])) {
                return '';
            }
            $group = $this->ebayClient->request(
                'sell/inventory/v1/inventory_item_group/' . rawurlencode((string)$map['group'])
            );
            $parts = [];
            foreach ((array)($group['variesBy']['specifications'] ?? []) as $specification) {
                $parts[] = 'group ' . $specification['name'] . ': ' . implode(' ; ', (array)$specification['values']);
            }
            foreach (array_slice((array)($map['variants'] ?? []), 0, 5) as $sku) {
                $item = $this->ebayClient->request('sell/inventory/v1/inventory_item/' . rawurlencode((string)$sku));
                $parts[] = 'item ' . $sku . ': ' . $this->json->serialize((array)($item['product']['aspects'] ?? []));
            }

            return $parts ? ' | Variations on eBay now - ' . implode(' / ', $parts) : '';
        } catch (\Exception $e) {
            return '';
        }
    }

    /**
     * Summarise picture addresses by count and host, without printing the whole address.
     *
     * @param array $urls
     * @return string
     */
    private function describeUrls(array $urls): string
    {
        $hosts = [];
        foreach ($urls as $url) {
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- only reads the host for a diagnostic message
            $host = (string)parse_url((string)$url, PHP_URL_HOST);
            $hosts[$host] = ($hosts[$host] ?? 0) + 1;
        }
        $described = [];
        foreach ($hosts as $host => $count) {
            $described[] = $count . ' on ' . ($host ?: 'unknown');
        }

        return $urls ? implode(', ', $described) : 'none';
    }

    /**
     * What an adopted variation group already has on eBay: its common specifics and its pictures.
     *
     * @param string $groupKey
     * @return array ['aspects' => array, 'imageUrls' => string[], 'imagesVaryBy' => string[],
     *     'specifications' => array]
     */
    private function existingGroup(string $groupKey): array
    {
        try {
            $group = $this->ebayClient->request('sell/inventory/v1/inventory_item_group/' . rawurlencode($groupKey));
        } catch (\Exception $e) {
            return ['aspects' => [], 'imageUrls' => [], 'imagesVaryBy' => [], 'specifications' => []];
        }

        return [
            'specifications' => (array)($group['variesBy']['specifications'] ?? []),
            'aspects' => (array)($group['aspects'] ?? []),
            'imageUrls' => (array)($group['imageUrls'] ?? []),
            'imagesVaryBy' => (array)($group['variesBy']['aspectsImageVariesBy'] ?? []),
        ];
    }

    /**
     * What an adopted item already has on eBay: its specifics and its pictures.
     *
     * An update adds to the specifics instead of wiping them, and keeps the pictures: eBay does not allow a
     * listing to mix its own hosted pictures with ours, so an adopted listing keeps its photos for now.
     *
     * @param string $sku
     * @return array ['aspects' => array, 'imageUrls' => string[]]
     */
    private function existingItem(string $sku): array
    {
        try {
            $item = $this->ebayClient->request('sell/inventory/v1/inventory_item/' . rawurlencode($sku));
        } catch (\Exception $e) {
            return ['aspects' => [], 'imageUrls' => []];
        }

        return [
            'aspects' => (array)($item['product']['aspects'] ?? []),
            'imageUrls' => (array)($item['product']['imageUrls'] ?? []),
        ];
    }

    /**
     * Keep the live listing's wording for a variation value that differs from Magento's only in punctuation.
     *
     * The live listing's variations are what eBay compares our values with, and it refuses a renamed one.
     * A missing full stop counts as renamed. Values that really differ come from Magento unchanged.
     *
     * @param array $groupPayload From InventoryPayloadBuilder::build().
     * @param array $liveSpecifications The group's variesBy.specifications on eBay.
     * @return array
     */
    private function useLiveValues(array $groupPayload, array $liveSpecifications): array
    {
        $wording = [];
        foreach ($liveSpecifications as $specification) {
            foreach ((array)($specification['values'] ?? []) as $value) {
                $wording[(string)$specification['name']][VariantMatcher::normalise((string)$value)] = (string)$value;
            }
        }
        $translate = static function (string $name, string $value) use ($wording): string {
            return $wording[$name][VariantMatcher::normalise($value)] ?? $value;
        };

        foreach ($groupPayload['group']['variesBy']['specifications'] as &$specification) {
            $name = (string)$specification['name'];
            $specification['values'] = array_values(array_unique(array_map(
                static fn($value) => $translate($name, (string)$value),
                $specification['values']
            )));
        }
        unset($specification);

        foreach ($groupPayload['variants'] as &$variant) {
            foreach ($variant['inventoryItem']['product']['aspects'] as $name => &$values) {
                if (isset($wording[$name])) {
                    $values = array_map(static fn($value) => $translate((string)$name, (string)$value), $values);
                }
            }
            unset($values);
        }
        unset($variant);

        return $groupPayload;
    }

    /**
     * Put the product's Magento pictures on eBay's own picture hosting.
     *
     * Uploads are remembered in the product's sku map (source address => eBay address), so a picture is only
     * uploaded once. A picture eBay cannot fetch is skipped and logged; if none can be uploaded the listing
     * simply keeps the pictures it has.
     *
     * @param Product $product
     * @param string[] $sourceUrls Our picture addresses, in order.
     * @param array $skuMap The product's decoded ebay_sku_map.
     * @return string[] eBay-hosted addresses, in the same order.
     */
    private function hostedPictures(Product $product, array $sourceUrls, array $skuMap): array
    {
        $known = (array)($skuMap['images'] ?? []);
        $hosted = [];
        $failures = [];
        $added = false;
        foreach ($sourceUrls as $url) {
            if (!isset($known[$url])) {
                try {
                    $known[$url] = $this->ebayClient->uploadPicture((string)$url);
                    $added = true;
                } catch (\Exception $e) {
                    $this->logger->warning('eBay picture upload failed', ['url' => $url, 'error' => $e->getMessage()]);
                    $failures[] = $e->getMessage();
                    continue;
                }
            }
            $hosted[] = $known[$url];
        }

        if ($added) {
            $skuMap['images'] = $known;
            $this->productAction->updateAttributes(
                [$product->getId()],
                ['ebay_sku_map' => $this->json->serialize($skuMap)],
                0
            );
        }

        if ($failures) {
            $this->report = (string)__(
                'Synced to eBay, but %1 of %2 picture(s) could not be uploaded to eBay (%3).',
                count($failures),
                count($sourceUrls),
                mb_substr($failures[0], 0, 300)
            );
        }

        return $hosted;
    }

    /**
     * Apply what an adopted item already has: its specifics under ours, and its own pictures.
     *
     * @param array $product The inventory item's product section.
     * @param array $existing From existingItem() or existingGroup().
     * @param string[] $hostedPictures eBay-hosted pictures to use instead of the existing ones, if any.
     * @return array
     */
    private function keepExisting(array $product, array $existing, array $hostedPictures = []): array
    {
        $product['aspects'] = ($product['aspects'] ?? []) + $existing['aspects'];
        if ($hostedPictures) {
            $product['imageUrls'] = $hostedPictures;

            return $product;
        }
        // Never add our own hosted pictures to an adopted listing, and drop any that an earlier save left behind:
        // eBay rejects a listing that mixes its own (EPS) pictures with self-hosted ones (error 25014).
        $kept = array_values(array_filter(
            $existing['imageUrls'],
            static fn($url) => stripos((string)$url, 'ebayimg.com') !== false
        ));
        if ($kept) {
            $product['imageUrls'] = $kept;
        } else {
            unset($product['imageUrls']);
        }

        return $product;
    }

    /**
     * Sync a product with no priced dropdowns as one plain SKU/inventory item/offer.
     *
     * @param Product $product
     * @param string $categoryId
     * @return string|int|null
     * @throws LocalizedException
     */
    private function syncAsSingleOffer(Product $product, string $categoryId)
    {
        $skuMap = $this->decodeOfferIdMap($product->getData('ebay_sku_map'));
        $adoptedSku = isset($skuMap['single']) ? (string)$skuMap['single'] : null;
        $sku = $adoptedSku ?? (string)$product->getSku();
        $marketplaceId = $this->scopeConfig->getValue('ebay_integration/api/marketplace_id') ?: 'EBAY_GB';

        // 1. UPSERT INVENTORY ITEM - PUT is a full create-or-replace, no branching needed.
        $personalization = $this->customOptionManager->extractPersonalizationInstructions($product);
        $inventoryItem = $this->payloadBuilder->buildInventoryItem($product, $personalization);
        if ($adoptedSku !== null) {
            // A taken-over listing keeps the specifics it already has; ours win where the names clash.
            $inventoryItem['product'] = $this->keepExisting(
                $inventoryItem['product'],
                $this->existingItem($sku),
                $this->hostedPictures($product, (array)($inventoryItem['product']['imageUrls'] ?? []), $skuMap)
            );
        }
        $this->ebayClient->request('sell/inventory/v1/inventory_item/' . rawurlencode($sku), 'PUT', $inventoryItem);

        // 2. CREATE OR UPDATE OFFER
        $offerPayload = $this->payloadBuilder->buildOffer($product, $categoryId);
        $offerPayload['sku'] = $sku;
        $storedOfferId = $product->getData('ebay_offer_id');
        // Guard against a leftover JSON offer-ID map from a previous variation-group
        // sync (e.g. the priced dropdowns were since removed from the product).
        $knownOfferId = ($storedOfferId && $storedOfferId[0] !== '{') ? $storedOfferId : null;

        $offerId = $this->resolveOfferId($sku, $marketplaceId, $offerPayload, $knownOfferId);
        if ($offerId && $offerId !== $knownOfferId) {
            $this->productAction->updateAttributes([$product->getId()], ['ebay_offer_id' => $offerId], 0);
        }

        // 3. PUBLISH (only needed once - a later PUT to an already-published offer
        // propagates to the live listing automatically without republishing).
        $listingId = $product->getData('ebay_listing_id');
        if ($offerId && $listingId) {
            $this->assertOfferLive((string)$offerId, (string)$listingId);
        } elseif ($offerId) {
            $listingId = $this->publishOffer($offerId);
            if ($listingId) {
                $this->productAction->updateAttributes([$product->getId()], ['ebay_listing_id' => $listingId], 0);
            }
        }

        return $listingId ?: $offerId;
    }

    /**
     * Sync a product that has Pro-gated priced dropdowns as an eBay multi-variation listing.
     *
     * Uses an Inventory Item Group, generating one synthetic SKU per combination.
     *
     * @param Product $product
     * @param string $categoryId
     * @param array $pricedDropdowns
     * @return string|int|null
     * @throws LocalizedException
     */
    private function syncAsVariationGroup(Product $product, string $categoryId, array $pricedDropdowns)
    {
        $marketplaceId = $this->scopeConfig->getValue('ebay_integration/api/marketplace_id') ?: 'EBAY_GB';
        $qty = max(0, (int)$this->stockRegistry->getStockItem($product->getId())->getQty());
        $basePrice = $this->payloadBuilder->getCalculatedPrice($product);

        // Build one prototype inventory item/offer purely to harvest the shared,
        // non-variant-specific fields (title, description, images, policies, etc.)
        // without duplicating that logic here.
        $personalization = $this->customOptionManager->extractPersonalizationInstructions($product);
        $prototypeInventoryItem = $this->payloadBuilder->buildInventoryItem($product, $personalization);
        $prototypeOffer = $this->payloadBuilder->buildOffer($product, $categoryId);

        $sharedInventoryItemFields = [
            'condition' => $prototypeInventoryItem['condition'],
            'title' => $prototypeInventoryItem['product']['title'],
            'description' => $prototypeInventoryItem['product']['description'],
            'imageUrls' => $prototypeInventoryItem['product']['imageUrls'],
            'brand' => $prototypeInventoryItem['product']['brand'] ?? null,
            'aspects' => $prototypeInventoryItem['product']['aspects'] ?? [],
        ];
        $sharedOfferFields = [
            'marketplaceId' => $prototypeOffer['marketplaceId'],
            'categoryId' => $prototypeOffer['categoryId'],
            'listingDescription' => $prototypeOffer['listingDescription'],
            'listingPolicies' => $prototypeOffer['listingPolicies'],
            'merchantLocationKey' => $prototypeOffer['merchantLocationKey'],
        ];

        $skuMap = $this->decodeOfferIdMap($product->getData('ebay_sku_map'));
        $adopted = isset($skuMap['group']) ? $skuMap : [];

        $groupPayload = $this->inventoryPayloadBuilder->build(
            $product,
            $pricedDropdowns,
            $basePrice,
            $qty,
            $prototypeOffer['pricingSummary']['price']['currency'],
            $sharedInventoryItemFields,
            $sharedOfferFields,
            $adopted
        );

        if (!$groupPayload) {
            return $this->syncAsSingleOffer($product, $categoryId);
        }
        if ($adopted) {
            $this->assertKeepsLiveVariations($product, $groupPayload['group']['variantSKUs']);
        }

        $existingGroup = [];
        if ($adopted) {
            $existingGroup = $this->existingGroup($groupPayload['groupKey']);
            $groupPayload = $this->useLiveValues($groupPayload, $existingGroup['specifications']);
        }

        // A taken-over listing is hosted by eBay, so the product's pictures go to eBay's picture hosting first.
        $hostedPictures = $adopted
            ? $this->hostedPictures($product, (array)$sharedInventoryItemFields['imageUrls'], $skuMap)
            : [];

        // 1. UPSERT EACH VARIANT'S INVENTORY ITEM FIRST - eBay rejects the group in step 2
        // if it references SKUs that don't exist as inventory items yet.
        $adoptedSkus = array_flip((array)($adopted['variants'] ?? []));
        foreach ($groupPayload['variants'] as $variant) {
            if (isset($adoptedSkus[$variant['sku']])) {
                // A taken-over variant keeps the specifics it already has; ours win where the names clash.
                $variant['inventoryItem']['product'] = $this->keepExisting(
                    $variant['inventoryItem']['product'],
                    $this->existingItem($variant['sku'])
                );
            }
            $this->ebayClient->request(
                'sell/inventory/v1/inventory_item/' . rawurlencode($variant['sku']),
                'PUT',
                $variant['inventoryItem']
            );
        }

        // 2. UPSERT THE INVENTORY ITEM GROUP, now that all its variant SKUs exist
        $groupKey = $groupPayload['groupKey'];
        if ($adopted) {
            // A varying aspect is described by the variations, not by the group's own specifics.
            foreach ($groupPayload['group']['variesBy']['specifications'] as $specification) {
                unset($existingGroup['aspects'][$specification['name']]);
            }
            $groupPayload['group'] = $this->keepExisting(
                $groupPayload['group'],
                $existingGroup,
                $hostedPictures
            );
            if ($existingGroup['imagesVaryBy']) {
                // The listing's pictures differ per variation (for example per Size); keep that setting.
                $groupPayload['group']['variesBy']['aspectsImageVariesBy'] = $existingGroup['imagesVaryBy'];
            }
        }
        $this->putInventoryItemGroup($groupKey, $groupPayload['group'], $prototypeOffer['listingDescription']);

        // 3. CREATE OR UPDATE EACH VARIANT'S OFFER
        $existingOfferIds = $this->decodeOfferIdMap($product->getData('ebay_offer_id'));
        $offerIdMap = [];

        foreach ($groupPayload['variants'] as $variant) {
            $variantSku = $variant['sku'];
            $variantOfferId = $existingOfferIds[$variantSku] ?? null;
            $offerIdMap[$variantSku] = $this->resolveOfferId(
                $variantSku,
                $marketplaceId,
                $variant['offer'],
                $variantOfferId
            );
        }

        $saveOfferIds = fn () => $this->productAction->updateAttributes(
            [$product->getId()],
            ['ebay_offer_id' => $this->json->serialize($offerIdMap)],
            0
        );

        // 4. PUBLISH THE WHOLE GROUP AS ONE MULTI-VARIATION LISTING, or confirm the existing one is live.
        $listingId = $product->getData('ebay_listing_id');
        if ($listingId) {
            $this->confirmVariationsLive($offerIdMap, $existingOfferIds, $groupKey, $marketplaceId, (string)$listingId);
            // Saved only now, so a variation that failed to publish is treated as new again next time.
            $saveOfferIds();

            return $listingId;
        }

        $saveOfferIds();
        $listingId = $this->publishGroup($groupKey, $marketplaceId);
        if ($listingId) {
            $this->productAction->updateAttributes([$product->getId()], ['ebay_listing_id' => $listingId], 0);
        }

        return $listingId;
    }

    /**
     * Upsert the inventory item group, whose description is what buyers read on a multi-variation listing.
     *
     * Tries the cleaned-up HTML description first, so paragraphs and headings survive and nothing is
     * cut short. If eBay refuses it for the group, falls back to the plain-text description.
     *
     * @param string $groupKey
     * @param array $group
     * @param string $htmlDescription
     * @return void
     * @throws \Exception
     */
    private function putInventoryItemGroup(string $groupKey, array $group, string $htmlDescription): void
    {
        $endpoint = 'sell/inventory/v1/inventory_item_group/' . rawurlencode($groupKey);
        $plainDescription = $group['description'];

        if ($htmlDescription === '') {
            $this->ebayClient->request($endpoint, 'PUT', $group);
            return;
        }

        try {
            $this->ebayClient->request($endpoint, 'PUT', ['description' => $htmlDescription] + $group);
        } catch (\Exception $e) {
            if (!preg_match('/25718|description/i', $e->getMessage())) {
                throw $e;
            }
            $this->logger->info('EBAY SYNC: group rejected the HTML description, retrying with plain text.');
            $this->ebayClient->request($endpoint, 'PUT', ['description' => $plainDescription] + $group);
        }
    }

    /**
     * Create or update a single offer for one SKU, adopting an already-existing remote
     * offer when we don't have (or have lost) its ID locally - eBay rejects a second
     * POST for a SKU/marketplace pair that already has one, so this check-before-create
     * is required, not just a nice-to-have. Pure resolution only - callers persist
     * whatever ID comes back into the product's own ebay_offer_id attribute.
     *
     * @param string $sku
     * @param string $marketplaceId
     * @param array $offerPayload
     * @param string|null $knownOfferId Offer ID we already believe is correct for this SKU, if any.
     * @return string|null
     * @throws LocalizedException
     */
    private function resolveOfferId(
        string $sku,
        string $marketplaceId,
        array $offerPayload,
        ?string $knownOfferId
    ): ?string {
        if ($knownOfferId) {
            try {
                $this->ebayClient->request(
                    'sell/inventory/v1/offer/' . rawurlencode($knownOfferId),
                    'PUT',
                    $offerPayload
                );
                return $knownOfferId;
            } catch (\Exception $e) {
                if (!$this->isNotFoundError($e)) {
                    throw $e;
                }
                $this->logger->warning(
                    "EBAY SYNC: Offer ID {$knownOfferId} for SKU {$sku} not found remotely - re-resolving."
                );
            }
        }

        $foundOfferId = $this->findExistingOfferId($sku, $marketplaceId);
        if ($foundOfferId) {
            $this->ebayClient->request('sell/inventory/v1/offer/' . rawurlencode($foundOfferId), 'PUT', $offerPayload);
            return $foundOfferId;
        }

        $response = $this->ebayClient->request('sell/inventory/v1/offer', 'POST', $offerPayload);
        return $response['offerId'] ?? null;
    }

    /**
     * Look up an existing offer for a SKU/marketplace pair.
     *
     * Used in case our local ebay_offer_id attribute is missing or stale.
     *
     * @param string $sku
     * @param string $marketplaceId
     * @return string|null
     */
    private function findExistingOfferId(string $sku, string $marketplaceId): ?string
    {
        try {
            $response = $this->ebayClient->request(
                'sell/inventory/v1/offer',
                'GET',
                ['sku' => $sku, 'marketplace_id' => $marketplaceId]
            );
        } catch (\Exception $e) {
            return null;
        }

        return $response['offers'][0]['offerId'] ?? null;
    }

    /**
     * Publish an offer, returning the resulting live listing ID.
     *
     * @param string $offerId
     * @return string|null
     * @throws LocalizedException
     */
    private function publishOffer(string $offerId): ?string
    {
        $response = $this->ebayClient->request(
            'sell/inventory/v1/offer/' . rawurlencode($offerId) . '/publish',
            'POST'
        );
        return $response['listingId'] ?? null;
    }

    /**
     * The ebay_offer_id attribute holds either a single offer ID (plain-offer case) or
     * a JSON-encoded {sku: offerId} map (variation-group case). Decode it as a map,
     * or return an empty array if it's a plain ID / empty.
     *
     * @param string|null $rawValue
     * @return array
     */
    private function decodeOfferIdMap(?string $rawValue): array
    {
        if (!$rawValue || $rawValue[0] !== '{') {
            return [];
        }

        try {
            $decoded = $this->json->unserialize($rawValue);
            return is_array($decoded) ? $decoded : [];
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Heuristic match for eBay's various "this ID doesn't exist" error phrasings.
     *
     * @param \Exception $e
     * @return bool
     */
    private function isNotFoundError(\Exception $e): bool
    {
        $errMsg = strtolower($e->getMessage());
        return str_contains($errMsg, '404')
            || str_contains($errMsg, 'not found')
            || str_contains($errMsg, 'invalid offer id');
    }
}
