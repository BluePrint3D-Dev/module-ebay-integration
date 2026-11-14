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

/**
 * Turns the most common eBay rejection messages into a plain-English next step.
 *
 * Matches on message wording rather than numeric error IDs, because eBay reuses IDs across
 * unrelated causes. This is best-effort: an unrecognised message is returned unchanged so
 * nothing eBay says is ever hidden.
 */
class ErrorHint
{
    /**
     * Pattern => advice. First match wins, so order from most to least specific.
     */
    private const HINTS = [
        '/description/i'
            => 'eBay rejected the description. The Magento product description may be empty or too long; '
            . 'shorten it or tidy its formatting.',
        '/item specific|aspect/i'
            => 'eBay rejected an item specific: it may be missing (each category requires some, such as Type '
            . 'or Brand) or a value may be over 65 characters. Set them under eBay Item Specifics on the '
            . 'Magento category, or the Default Brand under Listing Defaults.',
        '/category/i'
            => 'eBay rejected the category. Check the eBay Category ID on the Magento category is a leaf '
            . 'category for your marketplace.',
        '/(payment|fulfillment|shipping|return)\s*polic/i'
            => 'eBay rejected a business policy. Re-run "Sync from eBay" and re-select the policies '
            . 'under Listing Defaults.',
        '/location/i'
            => 'eBay rejected the inventory location. Re-run "Sync from eBay" and re-select the Inventory '
            . 'Location under Listing Defaults.',
        '/image|picture|photo/i'
            => 'eBay could not use a product image. Images must be publicly reachable over HTTPS and large '
            . 'enough (at least 500px on the longest side).',
        '/title/i'
            => 'eBay rejected the title. Titles are limited to 80 characters and cannot contain HTML.',
        '/token|unauthori[sz]ed|401|invalid_grant/i'
            => 'eBay authorisation has expired or been revoked. Reconnect your eBay account under '
            . 'eBay Integration > API Credentials.',
    ];

    /**
     * Wording that marks a message as coming from eBay or the eBay connection itself.
     *
     * Our own validation messages (incomplete Listing Defaults, unsupported options and so on)
     * mention policies, categories and the like too, but eBay did not reject anything there, so
     * advice such as "eBay rejected a policy" would mislead.
     */
    private const EBAY_ORIGIN_MARKERS = ['eBay API Error', 'Cannot refresh eBay token', 'credentials missing'];

    /**
     * Append advice to a raw eBay error message when one applies.
     *
     * @param string $message
     * @return string
     */
    public function explain(string $message): string
    {
        if (!$this->comesFromEbay($message)) {
            return $message;
        }

        $text = $this->readableText($message);
        foreach (self::HINTS as $pattern => $advice) {
            if (preg_match($pattern, $text)) {
                return $message . ' | Hint: ' . $advice;
            }
        }

        return $message;
    }

    /**
     * The human-readable part of an eBay error.
     *
     * Errors from eBay arrive as JSON, so matching the raw text would catch field names such as
     * "category":"Request" and give the wrong advice. Use the "message" values when present.
     *
     * @param string $message
     * @return string
     */
    private function readableText(string $message): string
    {
        if (preg_match_all('/"message"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $message, $matches) && $matches[1]) {
            return implode(' ', $matches[1]);
        }

        return $message;
    }

    /**
     * Whether the message was produced by an eBay response or the eBay connection.
     *
     * @param string $message
     * @return bool
     */
    private function comesFromEbay(string $message): bool
    {
        foreach (self::EBAY_ORIGIN_MARKERS as $marker) {
            if (stripos($message, $marker) !== false) {
                return true;
            }
        }

        return false;
    }
}
