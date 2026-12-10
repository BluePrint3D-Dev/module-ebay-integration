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
     * eBay's limit for a single item specific value, which is what a variation choice becomes.
     */
    private const VALUE_CHAR_LIMIT = 65;

    /**
     * Cap on priced dropdowns synced as eBay Variations, matching Etsy's own limit -
     * not an eBay platform restriction, just keeping scope consistent across both
     * integrations rather than over-building a distinct limit here.
     */
    private const MAX_VARIATION_PROPERTIES = 2;

    /**
     * A dropdown without a price change becomes a variation only while it stays this short; longer
     * lists multiply the listing's rows too fast and stay in the personalization text instead.
     */
    private const MAX_UNPRICED_VALUES = 10;

    /**
     * A required dropdown is a choice the buyer has to make (a rank, say), so a longer list still becomes
     * a variation instead of being squeezed into the personalization text.
     */
    private const MAX_REQUIRED_UNPRICED_VALUES = 30;

    /**
     * eBay allows at most 250 variations (value combinations) in one listing.
     */
    private const MAX_VARIATION_COMBINATIONS = 250;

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
        $variations = $this->selectVariationOptions($product);
        $parts = [];

        foreach ($this->getNormalizedOptions($product) as $index => $option) {
            if (isset($variations[$index])) {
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
                "The product's options are too long for eBay's " . self::PERSONALIZATION_CHAR_LIMIT
                . "-character personalisation text once combined (built: \"{$instructions}\"). Shorten the "
                . "option names.",
                $handlingMode
            );
            $instructions = rtrim(mb_substr($instructions, 0, self::PERSONALIZATION_CHAR_LIMIT - 1)) . '…';
        }

        return $instructions;
    }

    /**
     * Extract the dropdown/radio options that sync as eBay Variations: those with a price on at least
     * one value (variations support per-value pricing, unlike Personalization text) plus
     * dropdowns with a few unpriced choices. Capped at MAX_VARIATION_PROPERTIES.
     *
     * Pro feature - returns empty on the free tier, see isVariationSyncAvailable().
     *
     * @param Product $product
     * @return array Each entry: ['title' => string, 'values' => [['label' => string, 'price' => float], ...]]
     * @throws LocalizedException
     */
    public function extractPricedDropdowns(Product $product): array
    {
        $dropdowns = [];

        foreach ($this->selectVariationOptions($product) as $option) {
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
                $dropdowns[] = ['title' => mb_substr($option['title'], 0, 50), 'values' => $values];
            }
        }

        return $dropdowns;
    }

    /**
     * Pick the options that become eBay variations, keyed by their position in the normalized list.
     *
     * Dropdowns that add to the price come first, then dropdowns with a handful of choices and
     * no price change (a message or colour choice), as far as the property and combination limits allow.
     * Everything else stays in the personalization text.
     *
     * @param Product $product
     * @return array Position => normalized option
     * @throws LocalizedException
     */
    private function selectVariationOptions(Product $product): array
    {
        if (!$this->isVariationSyncAvailable()) {
            return [];
        }

        $handlingMode = $this->scopeConfig->getValue('ebay_integration/sync_settings/unsupported_options') ?: 'strict';
        $options = $this->getNormalizedOptions($product);
        $takenOver = $this->takenOverNames($product);
        if ($takenOver !== null) {
            return $this->selectTakenOverOptions($options, $takenOver, $handlingMode);
        }
        $selected = [];

        foreach ($options as $index => $option) {
            if (!$this->isPricedDropdown($option)) {
                continue;
            }

            if (count($selected) >= self::MAX_VARIATION_PROPERTIES) {
                $this->handleUnsupported(
                    "eBay Variations are limited to " . self::MAX_VARIATION_PROPERTIES
                    . " dropdowns per listing here (extra dropdown: \"{$option['title']}\").",
                    $handlingMode
                );
                continue;
            }
            $selected[$index] = $option;
        }

        foreach ($options as $index => $option) {
            if (count($selected) >= self::MAX_VARIATION_PROPERTIES) {
                break;
            }
            if (!isset($selected[$index]) && $this->isSmallChoice($option)) {
                $selected[$index] = $option;
            }
        }

        ksort($selected);

        return $this->withinCombinationLimit($selected, $handlingMode);
    }

    /**
     * The choice dropdowns a taken-over listing cannot show as variations, described for the buyer.
     *
     * These are dropdowns that would be variations on a new listing but were not part of the listing
     * when it was taken over, so the buyer has to be asked to type their choice instead.
     *
     * @param Product $product
     * @return string|null E.g. "Design Style (Classic/Modern)"; null when there are none.
     * @throws LocalizedException
     */
    public function describeChoicesOutsideTakeover(Product $product): ?string
    {
        if (!$this->isVariationSyncAvailable() || $this->takenOverNames($product) === null) {
            return null;
        }

        $variations = $this->selectVariationOptions($product);
        $parts = [];
        foreach ($this->getNormalizedOptions($product) as $index => $option) {
            if (isset($variations[$index]) || !$this->isSmallChoice($option)) {
                continue;
            }
            $part = $this->describeOption($option);
            if ($part !== null) {
                $parts[] = $part;
            }
        }

        return $parts ? implode('; ', $parts) : null;
    }

    /**
     * The dropdown titles that were variations when the product's eBay listing was taken over.
     *
     * A variation property cannot be added to a live eBay listing without replacing every variation it
     * has, which ends the listing. So a taken-over listing keeps exactly the ones it came with.
     *
     * @param Product $product
     * @return string[]|null Null for a listing this module created; empty for a taken-over single item.
     */
    private function takenOverNames(Product $product): ?array
    {
        $map = json_decode((string)$product->getData('ebay_sku_map'), true);
        if (!is_array($map)) {
            return null;
        }
        if (isset($map['single'])) {
            return [];
        }
        if (empty($map['group']) || empty($map['names'])) {
            return null;
        }

        return array_map('strval', array_keys($map['names']));
    }

    /**
     * Only the dropdowns the taken-over listing already varies by.
     *
     * A different dropdown that changes the price cannot be represented, so it counts as unsupported.
     *
     * @param array $options Normalized options.
     * @param string[] $names Dropdown titles from the takeover.
     * @param string $mode
     * @return array Position => normalized option
     * @throws LocalizedException
     */
    private function selectTakenOverOptions(array $options, array $names, string $mode): array
    {
        $selected = [];
        foreach ($options as $index => $option) {
            $isChoice = in_array($option['type'], ['drop_down', 'radio'], true);
            if ($isChoice && in_array(mb_substr($option['title'], 0, 50), $names, true)) {
                $selected[$index] = $option;
            } elseif ($this->isPricedDropdown($option)) {
                $this->handleUnsupported(
                    "\"{$option['title']}\" changes the price but was not a variation when this listing was "
                    . "taken over from eBay, so eBay cannot charge for it.",
                    $mode
                );
            }
        }

        return $selected;
    }

    /**
     * Drop the last choice-only dropdowns while the value combinations exceed eBay's limit.
     *
     * A price-adding dropdown is never dropped silently: if those alone are too many, the unsupported
     * handling applies.
     *
     * @param array $selected Position => normalized option
     * @param string $mode
     * @return array
     * @throws LocalizedException
     */
    private function withinCombinationLimit(array $selected, string $mode): array
    {
        while ($this->countCombinations($selected) > self::MAX_VARIATION_COMBINATIONS) {
            $drop = null;
            foreach ($selected as $index => $option) {
                if (!$this->isPricedDropdown($option)) {
                    $drop = $index;
                }
            }
            if ($drop === null) {
                $this->handleUnsupported(
                    'The options would make ' . $this->countCombinations($selected) . ' variations; eBay allows '
                    . self::MAX_VARIATION_COMBINATIONS . '.',
                    $mode
                );
                break;
            }
            unset($selected[$drop]);
        }

        return $selected;
    }

    /**
     * Number of value combinations the given dropdowns multiply out to.
     *
     * @param array $options
     * @return int
     */
    private function countCombinations(array $options): int
    {
        $total = 1;
        foreach ($options as $option) {
            $total *= max(1, count($this->valueTitles($option)));
        }

        return $total;
    }

    /**
     * The option's non-empty value titles.
     *
     * @param array $option
     * @return string[]
     */
    private function valueTitles(array $option): array
    {
        return array_values(array_filter(array_unique(array_column($option['values'], 'title')), 'strlen'));
    }

    /**
     * A dropdown/radio with a manageable number of choices, none of which changes the price.
     *
     * @param array $option
     * @return bool
     */
    private function isSmallChoice(array $option): bool
    {
        if (!in_array($option['type'], ['drop_down', 'radio'], true)) {
            return false;
        }
        $count = count($this->valueTitles($option));

        $limit = $option['is_required'] ? self::MAX_REQUIRED_UNPRICED_VALUES : self::MAX_UNPRICED_VALUES;

        return $count >= 2 && $count <= $limit;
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
     * The product's own custom options, with their choices.
     *
     * During an admin save the product still holds the options as they were posted, where a dropdown's
     * choices are not readable with getValues(). Syncing those would silently list the product without
     * its variations, so the saved options are read back from the database instead.
     *
     * @param Product $product
     * @return iterable
     */
    private function getNativeOptions(Product $product): iterable
    {
        $options = $product->getOptions() ?: [];

        foreach ($options as $option) {
            if (in_array($option->getType(), ['drop_down', 'radio'], true) && !$option->getValues()) {
                return $product->getProductOptionsCollection();
            }
        }

        return $options;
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

        foreach ($this->getNativeOptions($product) as $option) {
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
        $label = mb_substr($title, 0, self::VALUE_CHAR_LIMIT);

        if (!isset($usedLabels[$label])) {
            return $label;
        }

        for ($suffix = 2; $suffix <= 99; $suffix++) {
            $marker = " ({$suffix})";
            $candidate = rtrim(mb_substr($title, 0, self::VALUE_CHAR_LIMIT - mb_strlen($marker))) . $marker;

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
                __(
                    "eBay sync stopped: %1 To sync anyway, set Unsupported Options Handling to Lenient under "
                    . "eBay Integration > Product Sync Settings; the options that do not fit are then left out.",
                    $message
                )
            );
        } else {
            $this->logger->warning("EBAY SYNC LENIENT MODE STRIPPED/TRUNCATED: " . $message);
        }
    }
}
