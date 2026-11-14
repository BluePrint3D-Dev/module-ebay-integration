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

use BluePrint3D\EbayIntegration\Model\Sync\VariantMatcher;
use Magento\Framework\Exception\LocalizedException;

/**
 * Class ListingAdopter
 * Takes over a listing that already exists on eBay (created in Seller Hub or another tool) so the
 * module can keep it up to date instead of creating a duplicate.
 *
 * Uses eBay's bulk migrate call, which converts the live listing in place: it keeps its item number,
 * watchers and sales history, and its SKUs stay as they are. The module then records which eBay SKU
 * belongs to which Magento option combination. Nothing is guessed: if the listing's variations do not
 * match the Magento product's options one-to-one, it stops and says why.
 */
class ListingAdopter
{
    /**
     * @var EbayClient
     */
    protected $ebayClient;

    /**
     * @var VariantMatcher
     */
    protected $variantMatcher;

    /**
     * ListingAdopter constructor.
     *
     * @param EbayClient $ebayClient
     * @param VariantMatcher $variantMatcher
     */
    public function __construct(EbayClient $ebayClient, VariantMatcher $variantMatcher)
    {
        $this->ebayClient = $ebayClient;
        $this->variantMatcher = $variantMatcher;
    }

    /**
     * Convert the live listing to eBay's inventory model.
     *
     * @param string $listingId The eBay item number.
     * @return array eBay SKU => offer ID
     * @throws LocalizedException
     */
    public function migrate(string $listingId): array
    {
        $response = $this->ebayClient->request(
            'sell/inventory/v1/bulk_migrate_listing',
            'POST',
            ['requests' => [['listingId' => $listingId]]]
        );

        $result = $response['responses'][0] ?? null;
        if (!is_array($result)) {
            throw new LocalizedException(__('eBay returned no result for the migration of listing %1.', $listingId));
        }

        $status = (int)($result['statusCode'] ?? 0);
        if ($status < 200 || $status >= 300) {
            throw new LocalizedException(__(
                'eBay could not take over listing %1: %2',
                $listingId,
                $this->describeErrors($result['errors'] ?? [])
            ));
        }

        $items = [];
        foreach ($result['inventoryItems'] ?? [] as $item) {
            if (!empty($item['sku']) && !empty($item['offerId'])) {
                $items[(string)$item['sku']] = (string)$item['offerId'];
            }
        }
        if (!$items) {
            throw new LocalizedException(__('eBay migrated listing %1 but returned no items.', $listingId));
        }

        return $items;
    }

    /**
     * Work out how the migrated items line up with the Magento product.
     *
     * @param array $migrated eBay SKU => offer ID, from migrate().
     * @param array $pricedDropdowns The product's priced dropdowns (empty for a plain listing).
     * @return array ['map' => the mapping to store, 'variants' => number of variants]
     * @throws LocalizedException
     */
    public function resolve(array $migrated, array $pricedDropdowns): array
    {
        $aspectsBySku = [];
        $groupKeys = [];
        foreach (array_keys($migrated) as $sku) {
            $item = $this->ebayClient->request('sell/inventory/v1/inventory_item/' . rawurlencode((string)$sku));
            $aspectsBySku[(string)$sku] = (array)($item['product']['aspects'] ?? []);
            foreach ($item['groupIds'] ?? [] as $groupId) {
                $groupKeys[(string)$groupId] = true;
            }
        }

        if (!$pricedDropdowns) {
            if ($groupKeys || count($migrated) !== 1) {
                throw new LocalizedException(__(
                    'The eBay listing has several variations, but the Magento product has no priced dropdowns '
                    . 'to match them to (priced dropdowns need the Pro module).'
                ));
            }

            return ['map' => ['single' => (string)array_key_first($migrated)], 'variants' => 1];
        }

        if (count($groupKeys) !== 1) {
            throw new LocalizedException(__(
                'The Magento product has priced dropdowns, but the eBay listing is not a multi-variation listing.'
            ));
        }

        $groupKey = (string)array_key_first($groupKeys);
        $group = $this->ebayClient->request('sell/inventory/v1/inventory_item_group/' . rawurlencode($groupKey));
        $names = $this->variantMatcher->matchDropdowns(
            $pricedDropdowns,
            (array)($group['variesBy']['specifications'] ?? [])
        );
        $variants = $this->variantMatcher->matchVariants($pricedDropdowns, $names, $aspectsBySku);

        return [
            'map' => ['group' => $groupKey, 'variants' => $variants, 'names' => $names],
            'variants' => count($variants),
        ];
    }

    /**
     * Join eBay's error messages into one readable sentence.
     *
     * @param array $errors
     * @return string
     */
    private function describeErrors(array $errors): string
    {
        $messages = [];
        foreach ($errors as $error) {
            $code = isset($error['errorId']) ? ' (' . $error['errorId'] . ')' : '';
            $messages[] = trim(($error['message'] ?? 'unknown error') . $code);
        }

        return $messages ? implode('; ', $messages) : 'no reason given';
    }
}
