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
namespace BluePrint3D\EbayIntegration\Model\Sync;

use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\LocalizedException;

/**
 * Class InventoryPayloadBuilder
 * Builds an eBay Inventory Item Group (variations) for priced dropdown/radio custom
 * options - the only eBay mechanism that supports per-value pricing.
 *
 * Structurally different from Etsy here: eBay requires a distinct SKU per variation
 * combination (Magento custom options carry no per-value SKU of their own), so this
 * generates synthetic SKUs ({baseSku}-V1, -V2, ...) and a full inventory item + offer
 * payload per variant, alongside the group payload that ties them together.
 */
class InventoryPayloadBuilder
{
    /**
     * Assemble the inventory item group plus the payloads for each variant.
     *
     * Builds one inventory item + offer per variant combination, for up to 2 priced dropdowns.
     *
     * @param Product $product
     * @param array $pricedDropdowns Each entry: ['title' => string, 'values' => [['label', 'price'], ...]]
     * @param float $basePrice
     * @param int $qty
     * @param string $currency
     * @param array $sharedInventoryItemFields ['condition', 'title', 'description', 'imageUrls',
     *     'brand' (optional), 'aspects' (optional: item specifics shared by every variant)]
     * @param array $sharedOfferFields ['marketplaceId', 'categoryId', 'listingDescription', 'listingPolicies',
     *     'merchantLocationKey']
     * @param array $adopted For a listing taken over from eBay: ['group' => group key, 'variants' => combination
     *     key => eBay SKU, 'names' => Magento dropdown title => eBay variation name]. Its own keys, SKUs
     *     and variation names are used instead of generated ones.
     * @return array|null Null when there are no priced dropdowns to sync.
     * @throws LocalizedException When a taken-over listing would lose variations it already has.
     */
    public function build(
        Product $product,
        array $pricedDropdowns,
        float $basePrice,
        int $qty,
        string $currency,
        array $sharedInventoryItemFields,
        array $sharedOfferFields,
        array $adopted = []
    ): ?array {
        if (empty($pricedDropdowns)) {
            return null;
        }

        $baseSku = (string)$product->getSku();
        $groupKey = (string)($adopted['group'] ?? $baseSku);
        $names = (array)($adopted['names'] ?? []);
        $combinations = $this->buildCombinations($pricedDropdowns);

        $specifications = [];
        foreach ($pricedDropdowns as $dropdown) {
            $specifications[] = [
                'name' => $names[$dropdown['title']] ?? $dropdown['title'],
                'values' => array_values(array_unique(array_column($dropdown['values'], 'label'))),
            ];
        }

        $variantSkus = [];
        $variants = [];

        foreach ($combinations as $index => $combination) {
            $comboKey = VariantMatcher::comboKey(array_map(fn ($e) => $e['value']['label'], $combination));
            $variantSku = (string)($adopted['variants'][$comboKey] ?? $baseSku . '-V' . ($index + 1));
            $variantSkus[] = $variantSku;

            $priceDelta = 0.0;
            $aspects = [];
            foreach ($combination as $entry) {
                $priceDelta += $entry['value']['price'];
                $aspects[$names[$entry['title']] ?? $entry['title']] = [$entry['value']['label']];
            }

            // Item specifics and the Personalization instruction are the same on every variant; the
            // variation's own aspects win if a name clashes.
            $aspects = $aspects + (array)($sharedInventoryItemFields['aspects'] ?? []);

            $variantProduct = [
                'title' => $sharedInventoryItemFields['title'],
                'description' => $sharedInventoryItemFields['description'],
                'imageUrls' => $sharedInventoryItemFields['imageUrls'],
                'aspects' => $aspects,
            ];
            if (!empty($sharedInventoryItemFields['brand'])) {
                $variantProduct['brand'] = $sharedInventoryItemFields['brand'];
            }

            $variants[] = [
                'sku' => $variantSku,
                'inventoryItem' => [
                    'condition' => $sharedInventoryItemFields['condition'],
                    'product' => $variantProduct,
                    'availability' => [
                        'shipToLocationAvailability' => ['quantity' => $qty]
                    ]
                ],
                'offer' => [
                    'sku' => $variantSku,
                    'marketplaceId' => $sharedOfferFields['marketplaceId'],
                    'format' => 'FIXED_PRICE',
                    'availableQuantity' => $qty,
                    'categoryId' => $sharedOfferFields['categoryId'],
                    'listingDescription' => $sharedOfferFields['listingDescription'],
                    'listingPolicies' => $sharedOfferFields['listingPolicies'],
                    'merchantLocationKey' => $sharedOfferFields['merchantLocationKey'],
                    'pricingSummary' => [
                        'price' => [
                            'value' => number_format(round($basePrice + $priceDelta, 2), 2, '.', ''),
                            'currency' => $currency,
                        ]
                    ]
                ],
            ];
        }

        $this->assertNothingDropped((array)($adopted['variants'] ?? []), $variantSkus);

        $group = [
            'title' => $sharedInventoryItemFields['title'],
            'description' => $sharedInventoryItemFields['description'],
            'variesBy' => ['specifications' => $specifications],
            'variantSKUs' => $variantSkus,
            'imageUrls' => $sharedInventoryItemFields['imageUrls'],
        ];

        $groupAspects = $this->buildGroupAspects($sharedInventoryItemFields, $specifications);
        if ($groupAspects) {
            $group['aspects'] = $groupAspects;
        }

        return [
            'groupKey' => $groupKey,
            'group' => $group,
            'variants' => $variants,
        ];
    }

    /**
     * Refuse to build a taken-over listing that leaves out any variation eBay already has.
     *
     * Updating the group without them removes them from the live listing, and when none are left eBay
     * ends it. It happens when an option is added, removed or reworded after the takeover.
     *
     * @param array $adoptedVariants Combination key => eBay SKU, from the takeover.
     * @param string[] $variantSkus The SKUs about to be sent.
     * @return void
     * @throws LocalizedException
     */
    private function assertNothingDropped(array $adoptedVariants, array $variantSkus): void
    {
        $dropped = array_diff(array_values($adoptedVariants), $variantSkus);
        if (!$dropped) {
            return;
        }

        throw new LocalizedException(__(
            'Nothing was sent to eBay. This listing was taken over from eBay with %1 variation(s), and the '
            . 'product\'s options now leave out %2 of them, which would end the live listing. Put the '
            . 'options back the way they were, or end the listing in eBay Seller Hub, clear eBay Listing ID '
            . 'and eBay Offer ID on the product, and save to list it fresh.',
            count($adoptedVariants),
            count($dropped)
        ));
    }

    /**
     * The item specifics common to every variation, for the group itself.
     *
     * The category's required specifics (Type, Brand ...) are checked by eBay on the group as well
     * as on each variant. A specific that varies (Size, Colour) belongs only to the variants.
     *
     * @param array $sharedInventoryItemFields
     * @param array $specifications The variesBy specifications.
     * @return array Name => [values]
     */
    private function buildGroupAspects(array $sharedInventoryItemFields, array $specifications): array
    {
        $aspects = (array)($sharedInventoryItemFields['aspects'] ?? []);
        if (!empty($sharedInventoryItemFields['brand']) && !isset($aspects['Brand'])) {
            $aspects['Brand'] = [$sharedInventoryItemFields['brand']];
        }
        foreach ($specifications as $specification) {
            unset($aspects[$specification['name']]);
        }

        return $aspects;
    }

    /**
     * Build the Cartesian product of value combinations across up to 2 dropdowns.
     *
     * @param array $pricedDropdowns Each entry: ['title' => string, 'values' => array]
     * @return array List of combinations, each a list of ['title', 'value'] entries.
     */
    private function buildCombinations(array $pricedDropdowns): array
    {
        $combinations = [[]];

        foreach ($pricedDropdowns as $dropdown) {
            $next = [];
            foreach ($combinations as $existing) {
                foreach ($dropdown['values'] as $value) {
                    $combination = $existing;
                    $combination[] = ['title' => $dropdown['title'], 'value' => $value];
                    $next[] = $combination;
                }
            }
            $combinations = $next;
        }

        return $combinations;
    }
}
