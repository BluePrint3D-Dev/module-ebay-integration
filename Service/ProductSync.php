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
use BluePrint3D\EbayIntegration\Model\Sync\ErrorHint;
use BluePrint3D\EbayIntegration\Model\Sync\InventoryPayloadBuilder;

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
     * @var ErrorHint
     */
    protected $errorHint;

    /**
     * @var RequiredAspects
     */
    protected $requiredAspects;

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
     * @param ErrorHint $errorHint
     * @param RequiredAspects $requiredAspects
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
        ErrorHint $errorHint,
        RequiredAspects $requiredAspects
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
        $this->errorHint = $errorHint;
        $this->requiredAspects = $requiredAspects;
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
        $categoryId = $this->payloadBuilder->getEbayCategoryId($product);
        if (!$categoryId) {
            throw new LocalizedException(
                __('No eBay Category mapped for product: %1 (set it on the product\'s category).', $product->getSku())
            );
        }

        try {
            $pricedDropdowns = $this->customOptionManager->extractPricedDropdowns($product);

            if (!empty($pricedDropdowns)) {
                return $this->syncAsVariationGroup($product, $categoryId, $pricedDropdowns);
            }

            return $this->syncAsSingleOffer($product, $categoryId);
        } catch (\Exception $e) {
            $message = $this->errorHint->explain($e->getMessage())
                . $this->requiredAspects->describeIfMissing($e->getMessage(), $categoryId);
            $this->logger->error("EBAY SYNC FAILED: " . $message);
            throw new LocalizedException(__('EBAY SYNC FAILED: %1', $message));
        }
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
        $sku = (string)$product->getSku();
        $marketplaceId = $this->scopeConfig->getValue('ebay_integration/api/marketplace_id') ?: 'EBAY_GB';

        // 1. UPSERT INVENTORY ITEM - PUT is a full create-or-replace, no branching needed.
        $personalization = $this->customOptionManager->extractPersonalizationInstructions($product);
        $inventoryItem = $this->payloadBuilder->buildInventoryItem($product, $personalization);
        $this->ebayClient->request('sell/inventory/v1/inventory_item/' . rawurlencode($sku), 'PUT', $inventoryItem);

        // 2. CREATE OR UPDATE OFFER
        $offerPayload = $this->payloadBuilder->buildOffer($product, $categoryId);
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
        if ($offerId && !$listingId) {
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

        $groupPayload = $this->inventoryPayloadBuilder->build(
            $product,
            $pricedDropdowns,
            $basePrice,
            $qty,
            $prototypeOffer['pricingSummary']['price']['currency'],
            $sharedInventoryItemFields,
            $sharedOfferFields
        );

        if (!$groupPayload) {
            return $this->syncAsSingleOffer($product, $categoryId);
        }

        // 1. UPSERT EACH VARIANT'S INVENTORY ITEM FIRST - eBay rejects the group in step 2
        // if it references SKUs that don't exist as inventory items yet.
        foreach ($groupPayload['variants'] as $variant) {
            $this->ebayClient->request(
                'sell/inventory/v1/inventory_item/' . rawurlencode($variant['sku']),
                'PUT',
                $variant['inventoryItem']
            );
        }

        // 2. UPSERT THE INVENTORY ITEM GROUP, now that all its variant SKUs exist
        $groupKey = $groupPayload['groupKey'];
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

        $this->productAction->updateAttributes(
            [$product->getId()],
            ['ebay_offer_id' => $this->json->serialize($offerIdMap)],
            0
        );

        // 4. PUBLISH THE WHOLE GROUP AS ONE MULTI-VARIATION LISTING (only once)
        $listingId = $product->getData('ebay_listing_id');
        if (!$listingId) {
            $response = $this->ebayClient->request(
                'sell/inventory/v1/offer/publish_by_inventory_item_group',
                'POST',
                ['inventoryItemGroupKey' => $groupKey, 'marketplaceId' => $marketplaceId]
            );
            $listingId = $response['listingId'] ?? null;
            if ($listingId) {
                $this->productAction->updateAttributes([$product->getId()], ['ebay_listing_id' => $listingId], 0);
            }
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
