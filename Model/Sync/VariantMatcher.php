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

use Magento\Framework\Exception\LocalizedException;

/**
 * Class VariantMatcher
 * Pairs a Magento product's priced dropdowns and their value combinations with the variations of an
 * existing eBay listing, so an adopted listing keeps its own SKUs and is never given a second,
 * parallel set of variants. Anything that does not match one-to-one is reported, never guessed.
 */
class VariantMatcher
{
    /**
     * Compare labels without caring about case, spacing, quotes or punctuation.
     *
     * @param string $value
     * @return string
     */
    // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper shared with the payload builder
    public static function normalise(string $value): string
    {
        return (string)preg_replace('/[^a-z0-9]+/', '', mb_strtolower($value));
    }

    /**
     * Stable key for one combination of option values, in dropdown order.
     *
     * @param string[] $labels
     * @return string
     */
    // phpcs:ignore Magento2.Functions.StaticFunction -- pure helper shared with the payload builder
    public static function comboKey(array $labels): string
    {
        return implode('|', array_map([self::class, 'normalise'], $labels));
    }

    /**
     * Pair each Magento dropdown with the eBay variation that has the same set of values.
     *
     * @param array $dropdowns Each: ['title' => string, 'values' => [['label' => string, ...], ...]]
     * @param array $specifications eBay variesBy.specifications: [['name' => string, 'values' => string[]], ...]
     * @return array Magento dropdown title => eBay variation name
     * @throws LocalizedException
     */
    public function matchDropdowns(array $dropdowns, array $specifications): array
    {
        if (count($dropdowns) !== count($specifications)) {
            throw new LocalizedException(__(
                'The eBay listing varies by %1 option(s) (%2) but the Magento product has %3 priced dropdown(s) (%4).',
                count($specifications),
                implode(', ', array_column($specifications, 'name')),
                count($dropdowns),
                implode(', ', array_column($dropdowns, 'title'))
            ));
        }

        $names = [];
        $taken = [];
        foreach ($dropdowns as $dropdown) {
            $wanted = $this->valueSet(array_column($dropdown['values'], 'label'));
            $found = null;
            foreach ($specifications as $specification) {
                if (isset($taken[$specification['name']])) {
                    continue;
                }
                if ($this->valueSet($specification['values'] ?? []) === $wanted) {
                    $found = $specification['name'];
                    break;
                }
            }
            if ($found === null) {
                throw new LocalizedException(__(
                    'The Magento option "%1" (%2) has no matching variation on the eBay listing. eBay has: %3.',
                    $dropdown['title'],
                    implode(', ', array_column($dropdown['values'], 'label')),
                    $this->describeSpecifications($specifications)
                ));
            }
            $names[$dropdown['title']] = $found;
            $taken[$found] = true;
        }

        return $names;
    }

    /**
     * Pair every Magento value combination with exactly one eBay variant SKU.
     *
     * Every eBay variant must in turn belong to exactly one combination.
     *
     * @param array $dropdowns As for matchDropdowns().
     * @param array $nameMap Magento dropdown title => eBay variation name.
     * @param array $items eBay SKU => aspects (name => [values]).
     * @return array Combination key => eBay SKU
     * @throws LocalizedException
     */
    public function matchVariants(array $dropdowns, array $nameMap, array $items): array
    {
        $matched = [];
        $problems = [];
        $usedSkus = [];

        foreach ($this->combinations($dropdowns) as $labels) {
            $skus = [];
            foreach ($items as $sku => $aspects) {
                if ($this->itemHasValues($aspects, $dropdowns, $nameMap, $labels)) {
                    $skus[] = $sku;
                }
            }
            if (count($skus) !== 1) {
                $problems[] = count($skus) === 0
                    ? 'no eBay variant for "' . implode(' / ', $labels) . '"'
                    : 'several eBay variants (' . implode(', ', $skus) . ') for "' . implode(' / ', $labels) . '"';
                continue;
            }
            $matched[self::comboKey($labels)] = $skus[0];
            $usedSkus[$skus[0]] = true;
        }

        foreach (array_keys($items) as $sku) {
            if (!isset($usedSkus[$sku])) {
                $problems[] = 'the eBay variant ' . $sku . ' matches no Magento option combination';
            }
        }

        if ($problems) {
            throw new LocalizedException(__(
                'The eBay variations do not match the Magento options one-to-one: %1.',
                implode('; ', $problems)
            ));
        }

        return $matched;
    }

    /**
     * Sorted unique normalised values, for comparing two sets of labels.
     *
     * @param string[] $labels
     * @return string[]
     */
    private function valueSet(array $labels): array
    {
        $set = array_values(array_unique(array_map([self::class, 'normalise'], array_map('strval', $labels))));
        sort($set);

        return $set;
    }

    /**
     * Whether an eBay item's variation aspects equal one combination of labels.
     *
     * @param array $aspects
     * @param array $dropdowns
     * @param array $nameMap
     * @param string[] $labels
     * @return bool
     */
    private function itemHasValues(array $aspects, array $dropdowns, array $nameMap, array $labels): bool
    {
        foreach ($dropdowns as $index => $dropdown) {
            $ebayName = $nameMap[$dropdown['title']] ?? $dropdown['title'];
            $actual = (string)(((array)($aspects[$ebayName] ?? []))[0] ?? '');
            if (self::normalise($actual) !== self::normalise($labels[$index])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Every combination of one label per dropdown, in dropdown order.
     *
     * @param array $dropdowns
     * @return array List of label lists.
     */
    private function combinations(array $dropdowns): array
    {
        $combinations = [[]];
        foreach ($dropdowns as $dropdown) {
            $next = [];
            foreach ($combinations as $existing) {
                foreach (array_unique(array_column($dropdown['values'], 'label')) as $label) {
                    $combination = $existing;
                    $combination[] = $label;
                    $next[] = $combination;
                }
            }
            $combinations = $next;
        }

        return $combinations;
    }

    /**
     * Readable list of eBay variations, for error messages.
     *
     * @param array $specifications
     * @return string
     */
    private function describeSpecifications(array $specifications): string
    {
        return implode('; ', array_map(
            fn ($s) => $s['name'] . ' (' . implode(', ', $s['values'] ?? []) . ')',
            $specifications
        ));
    }
}
