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
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

/**
 * Class EbayCustomOptionManager
 * Manages extraction and formatting of Magento custom options for eBay.
 *
 * Unlike Etsy (up to 5 independent Q&A Personalizations), eBay only exposes ONE
 * free-text Personalization field to the buyer, capped at 250 characters. So every
 * non-priced dropdown/radio/text/area option is folded into a single generated
 * instruction string telling the buyer what to specify, rather than kept as
 * separate structured questions.
 */
class EbayCustomOptionManager
{
    /**
     * eBay's buyer-facing Personalization field has a hard 250-character limit.
     */
    private const PERSONALIZATION_CHAR_LIMIT = 250;

    /**
     * Cap on priced dropdowns synced as eBay Variations, matching Etsy's own limit -
     * not an eBay platform restriction, just keeping scope consistent across both
     * integrations rather than over-building a distinct limit here.
     */
    private const MAX_VARIATION_PROPERTIES = 2;

    /**
     * @var ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @var ResourceConnection
     */
    protected $resourceConnection;

    /**
     * EbayCustomOptionManager constructor.
     *
     * @param ScopeConfigInterface $scopeConfig
     * @param LoggerInterface $logger
     * @param ResourceConnection $resourceConnection
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        LoggerInterface $logger,
        ResourceConnection $resourceConnection
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->logger = $logger;
        $this->resourceConnection = $resourceConnection;
    }

    /**
     * Whether eBay Variation sync (priced dropdowns keeping their price) is available.
     * Pro feature - the free tier always returns false, so priced dropdowns fall back to
     * plain (unpriced) Personalization instructions instead. Overridden by an `after`
     * plugin in BluePrint3D_EbayIntegrationPro, same mechanism as Etsy's Pro gating.
     *
     * @return bool
     */
    public function isVariationSyncAvailable(): bool
    {
        return false;
    }

    /**
     * Build the single Personalization instruction string eBay shows the buyer.
     *
     * Summarises every non-priced dropdown/radio/text/area option on the product.
     *
     * Priced dropdowns are excluded here only when Variation sync is available (Pro) -
     * they're synced separately as eBay Variations so their price adjustment actually
     * carries over, which Personalization text cannot support. On the free tier they
     * stay here as plain (unpriced) instructions like any other option.
     *
     * @param Product $product
     * @return string|null Null when there is nothing to personalize.
     * @throws LocalizedException
     */
    public function extractPersonalizationInstructions(Product $product): ?string
    {
        $handlingMode = $this->scopeConfig->getValue('ebay_integration/sync_settings/unsupported_options') ?: 'strict';
        $variationSyncAvailable = $this->isVariationSyncAvailable();
        $parts = [];

        foreach ($this->getNormalizedOptions($product) as $option) {
            if ($variationSyncAvailable && $this->isPricedDropdown($option)) {
                continue;
            }

            $part = $this->describeOption($option);
            if ($part !== null) {
                $parts[] = $part;
            }
        }

        if (empty($parts)) {
            return null;
        }

        $instructions = implode('; ', $parts);

        if (mb_strlen($instructions) > self::PERSONALIZATION_CHAR_LIMIT) {
            $this->handleUnsupported(
                "Personalization instructions exceed eBay's " . self::PERSONALIZATION_CHAR_LIMIT
                . "-character limit once all custom options are combined (built: \"{$instructions}\").",
                $handlingMode
            );
            $instructions = rtrim(mb_substr($instructions, 0, self::PERSONALIZATION_CHAR_LIMIT - 1)) . '…';
        }

        return $instructions;
    }

    /**
     * Extract dropdown/radio options that have a price on at least one value, for
     * syncing as eBay Variations (which support per-value pricing, unlike Personalization
     * text). Capped at MAX_VARIATION_PROPERTIES.
     *
     * Pro feature - returns empty on the free tier, see isVariationSyncAvailable().
     *
     * @param Product $product
     * @return array Each entry: ['title' => string, 'values' => [['label' => string, 'price' => float], ...]]
     * @throws LocalizedException
     */
    public function extractPricedDropdowns(Product $product): array
    {
        if (!$this->isVariationSyncAvailable()) {
            return [];
        }

        $handlingMode = $this->scopeConfig->getValue('ebay_integration/sync_settings/unsupported_options') ?: 'strict';
        $pricedDropdowns = [];

        foreach ($this->getNormalizedOptions($product) as $option) {
            if (!$this->isPricedDropdown($option)) {
                continue;
            }

            if (count($pricedDropdowns) >= self::MAX_VARIATION_PROPERTIES) {
                $this->handleUnsupported(
                    "eBay Variations are limited to " . self::MAX_VARIATION_PROPERTIES
                    . " price-adding dropdowns per listing here (extra dropdown: \"{$option['title']}\").",
                    $handlingMode
                );
                continue;
            }

            $values = [];
            $usedLabels = [];
            foreach ($option['values'] as $val) {
                if ($val['title'] === '') {
                    continue;
                }
                $label = $this->makeUniqueLabel($val['title'], $usedLabels);
                $usedLabels[$label] = true;
                $values[] = ['label' => $label, 'price' => $val['price']];
            }

            if (!empty($values)) {
                $pricedDropdowns[] = ['title' => mb_substr($option['title'], 0, 50), 'values' => $values];
            }
        }

        return $pricedDropdowns;
    }

    /**
     * Describe a single option as one Personalization-instruction fragment, e.g.
     * "Colour (Red/Blue/Green)" for a dropdown or "Engraving Text" for a free-text field.
     *
     * @param array $option
     * @return string|null Null for an option type/shape that produces nothing meaningful.
     */
    private function describeOption(array $option): ?string
    {
        $title = trim((string)$option['title']);
        if ($title === '') {
            return null;
        }

        $suffix = $option['is_required'] ? '' : ' (optional)';

        if ($option['type'] === 'field' || $option['type'] === 'area') {
            return $title . $suffix;
        }

        if ($option['type'] === 'drop_down' || $option['type'] === 'radio') {
            $labels = array_filter(array_map(
                fn ($value) => trim((string)$value['title']),
                $option['values']
            ));

            if (empty($labels)) {
                return null;
            }

            return $title . ' (' . implode('/', $labels) . ')' . $suffix;
        }

        return null;
    }

    /**
     * Load native and shared options into one normalized shape.
     *
     * Both personalization and priced-dropdown extraction share the same source data.
     *
     * @param Product $product
     * @return array Each entry: ['type', 'title', 'is_required', 'values' => [['title', 'price'], ...]]
     */
    private function getNormalizedOptions(Product $product): array
    {
        $normalized = [];

        foreach ($product->getOptions() ?: [] as $option) {
            $values = [];
            foreach ($option->getValues() ?: [] as $value) {
                $values[] = [
                    'title' => (string)$value->getTitle(),
                    'price' => (float)$value->getPrice(true)
                ];
            }
            $normalized[] = [
                'type' => $option->getType(),
                'title' => (string)$option->getTitle(),
                'is_required' => (bool)$option->getIsRequire(),
                'values' => $values
            ];
        }

        foreach ($this->loadSharedOptionsFromDb((int)$product->getId()) as $option) {
            $values = [];
            foreach ($option['values'] ?? [] as $val) {
                $values[] = [
                    'title' => (string)($val['title'] ?? ''),
                    'price' => (float)($val['price_modifier'] ?? 0)
                ];
            }
            $normalized[] = [
                'type' => $option['type'],
                'title' => (string)$option['title'],
                'is_required' => (bool)$option['is_required'],
                'values' => $values
            ];
        }

        return $normalized;
    }

    /**
     * True if this is a single-select option (dropdown/radio) with a price on at least one value.
     *
     * @param array $option
     * @return bool
     */
    private function isPricedDropdown(array $option): bool
    {
        if (!in_array($option['type'], ['drop_down', 'radio'], true)) {
            return false;
        }

        foreach ($option['values'] as $value) {
            if (abs($value['price']) > 0.0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Truncate an option value's title to a safe variation-value label length.
     *
     * Avoids collisions the same way Etsy's equivalent does.
     *
     * @param string $title
     * @param array $usedLabels Labels already assigned within this same dropdown, as a set (label => true)
     * @return string
     */
    private function makeUniqueLabel(string $title, array $usedLabels): string
    {
        $label = mb_substr($title, 0, 50);

        if (!isset($usedLabels[$label])) {
            return $label;
        }

        for ($suffix = 2; $suffix <= 99; $suffix++) {
            $marker = " ({$suffix})";
            $candidate = rtrim(mb_substr($title, 0, 50 - mb_strlen($marker))) . $marker;

            if (!isset($usedLabels[$candidate])) {
                return $candidate;
            }
        }

        return $label;
    }

    /**
     * Directly queries Shared Product Option tables to bypass Admin/CLI/Cron guards.
     *
     * @param int $productId
     * @return array
     */
    private function loadSharedOptionsFromDb(int $productId): array
    {
        $connection = $this->resourceConnection->getConnection();
        $linkTable = $connection->getTableName('blueprint3d_shared_option_product');

        if (!$connection->isTableExists($linkTable)) {
            return [];
        }

        $select = $connection->select()
            ->from($linkTable, 'group_id')
            ->where('product_id = ?', $productId);

        $groupIds = $connection->fetchCol($select);
        if (empty($groupIds)) {
            return [];
        }

        $optionTable = $connection->getTableName('blueprint3d_shared_option_item');
        if (!$connection->isTableExists($optionTable)) {
            return [];
        }

        $selectMaster = $connection->select()
            ->from($optionTable)
            ->where('group_id IN (?)', $groupIds)
            ->where('parent_id = ?', 0)
            ->order('sort_order ASC');

        $masterItems = $connection->fetchAll($selectMaster);
        $sharedOptions = [];

        foreach ($masterItems as $item) {
            $optionData = [
                'type' => $item['type'],
                'title' => $item['title'],
                'is_required' => (bool)($item['is_required'] ?? false),
                'values' => []
            ];

            $primaryKey = $item['item_id'] ?? $item['id'] ?? null;

            if ($primaryKey && in_array($item['type'], ['drop_down', 'multiple', 'radio'])) {
                $selectSub = $connection->select()
                    ->from($optionTable)
                    ->where('parent_id = ?', (int)$primaryKey)
                    ->order('sort_order ASC');

                $optionData['values'] = $connection->fetchAll($selectSub);
            }

            $sharedOptions[] = $optionData;
        }

        return $sharedOptions;
    }

    /**
     * Handle options/instructions that don't fit eBay's constraints.
     *
     * Behaviour follows the module's strict/lenient config.
     *
     * @param string $message
     * @param string $mode
     * @return void
     * @throws LocalizedException
     */
    private function handleUnsupported($message, $mode)
    {
        if ($mode === 'strict') {
            throw new LocalizedException(
                __("EBAY SYNC ABORTED: %1 (Set handling to 'Lenient' in settings to bypass).", $message)
            );
        } else {
            $this->logger->warning("EBAY SYNC LENIENT MODE STRIPPED/TRUNCATED: " . $message);
        }
    }
}
