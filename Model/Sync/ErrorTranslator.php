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
 * Turns eBay's raw rejection messages, and the module's own validation messages, into plain English
 * a shop owner can act on: what went wrong and what to do about it.
 *
 * Errors from eBay are recognised by eBay's numeric error ID where it is reliable, and by the wording
 * otherwise. Anything unrecognised still gets a readable sentence quoting eBay, never a raw JSON dump,
 * and the caller logs the original in full.
 */
class ErrorTranslator
{
    /**
     * Wording that marks a message as coming from an eBay response or the eBay connection.
     */
    private const EBAY_ORIGIN_MARKERS = [
        'eBay API Error', 'Token Refresh Error', 'Cannot refresh eBay token', 'credentials missing',
        'Failed to parse new access token',
    ];

    /**
     * Fix-it advice appended to the module's own messages, matched by wording. First match wins.
     */
    private const OWN_MESSAGE_ADVICE = [
        '/does not match|do not match|no matching variation|has no eBay variant|several eBay variants|'
            . 'matches no Magento option|varies by|several variations|not a multi-variation/i'
            => 'Make the Magento options match the eBay listing (same option names and values), or end that '
            . 'eBay listing and let the module list the product fresh.',
    ];

    /**
     * Translate a message.
     *
     * @param string $message
     * @return array ['text' => plain-English message, 'code' => reference code, or null when the message
     *     did not come from eBay]
     */
    public function translate(string $message): array
    {
        if (!$this->comesFromEbay($message)) {
            return ['text' => $this->tidyOwnMessage($message), 'code' => null];
        }

        $ids = $this->errorIds($message);
        $text = $this->readableText($message);
        $first = $ids[0] ?? null;

        $known = $this->byErrorId($first, $text) ?? $this->byWording($text);
        if ($known !== null) {
            return ['text' => $known[0], 'code' => $known[1] ?? ($first ? 'EBAY-' . $first : 'EBAY-ERROR')];
        }

        return ['text' => $this->genericMessage($message, $text), 'code' => $this->genericCode($message, $first)];
    }

    /**
     * Messages recognised by eBay's error ID.
     *
     * @param string|null $id
     * @param string $text
     * @return array|null [message, optional code]
     */
    private function byErrorId(?string $id, string $text): ?array
    {
        switch ($id) {
            case '25718':
                return ['The product description is too long for eBay\'s inventory record. The module shortens '
                    . 'it automatically, so if you still see this, shorten the Magento description and save '
                    . 'again.'];
            case '25014':
                return ['This listing\'s pictures are hosted by eBay, and eBay will not accept a mix with '
                    . 'pictures hosted elsewhere. Save the product again so the Magento pictures are uploaded '
                    . 'to eBay; if it still fails, give support the reference below.'];
            case '25013':
                return ['The options on eBay do not match the Magento options. eBay will not rename an option '
                    . 'value on a live listing, so even a missing full stop counts as different. Make the '
                    . 'Magento option text match eBay\'s exactly (the values eBay holds are in the log), then '
                    . 'save again.'];
            case '25002':
                return $this->itemSpecificProblem($text);
        }

        return null;
    }

    /**
     * An eBay item specific that is missing or too long.
     *
     * @param string $text
     * @return array
     */
    private function itemSpecificProblem(string $text): array
    {
        if (preg_match('/too long|exceed|maximum|max\b|65/i', $text)) {
            return ['An item specific is over eBay\'s limit of 65 characters. Shorten its value (the full eBay '
                . 'message is in the log).'];
        }

        $name = preg_match('/(?:item specific|aspect)\s+"?([^",.]+?)"?\s+is missing/i', $text, $m)
            ? '"' . trim($m[1]) . '"'
            : 'an item specific';

        return ['eBay needs ' . $name . ' for this category. Add it under "eBay Item Specifics" on the '
            . 'Magento category (for example Type=Cake Topper); for Brand, set the Default Brand under '
            . 'Listing Defaults.'];
    }

    /**
     * Messages recognised only by their wording.
     *
     * @param string $text
     * @return array|null [message, code]
     */
    private function byWording(string $text): ?array
    {
        $rules = [
            ['/token|unauthori[sz]ed|\b401\b|invalid_grant|credentials missing/i', 'EBAY-AUTH',
                'Your eBay connection has expired or was revoked, so nothing is syncing. Go to eBay '
                . 'Integration > API Credentials and click Connect again. Nothing is lost.'],
            ['/(payment|fulfil?lment|shipping|return)\s*polic/i', 'EBAY-POLICY',
                'eBay did not accept one of your business policies. Run "Sync from eBay" under Listing '
                . 'Defaults and select the policies again.'],
            ['/location/i', 'EBAY-LOCATION',
                'eBay did not accept the inventory location. Run "Sync from eBay" under Listing Defaults and '
                . 'select the Inventory Location again.'],
            ['/category/i', 'EBAY-CATEGORY',
                'eBay did not accept the category. Check the eBay Category ID on the Magento category is a '
                . 'leaf category for your marketplace.'],
            ['/title/i', 'EBAY-TITLE',
                'eBay did not accept the title. Titles are limited to 80 characters and cannot contain HTML.'],
            ['/image|picture|photo/i', 'EBAY-PICTURE',
                'eBay could not use a product picture. Pictures must be reachable over HTTPS and at least '
                . '500 pixels on the longest side.'],
            ['/description/i', 'EBAY-DESCRIPTION',
                'eBay did not accept the description. It may be empty or too long; shorten it or tidy its '
                . 'formatting.'],
            ['/item specific|aspect/i', 'EBAY-SPECIFIC',
                'eBay did not accept an item specific. Check the specifics on the Magento category: each '
                . 'eBay category requires some (such as Type), and a value cannot exceed 65 characters.'],
        ];
        foreach ($rules as [$pattern, $code, $message]) {
            if (preg_match($pattern, $text)) {
                return [$message, $code];
            }
        }

        return null;
    }

    /**
     * The fallback sentence for an eBay error nobody has taught the module about.
     *
     * @param string $message
     * @param string $text
     * @return string
     */
    private function genericMessage(string $message, string $text): string
    {
        $said = trim(preg_replace('/\s+/', ' ', $text) ?? '');
        if ($said === '' || $said === trim($message)) {
            return 'eBay refused this product. The full response is in the log.';
        }

        return 'eBay refused this product. eBay said: "' . mb_substr($said, 0, 300) . '". The full response is in '
            . 'the log.';
    }

    /**
     * Reference code for an unrecognised eBay error.
     *
     * @param string $message
     * @param string|null $id
     * @return string
     */
    private function genericCode(string $message, ?string $id): string
    {
        if ($id !== null) {
            return 'EBAY-' . $id;
        }

        return preg_match('/eBay API Error \((\d{3})\)/', $message, $m) ? 'EBAY-HTTP-' . $m[1] : 'EBAY-ERROR';
    }

    /**
     * The module's own validation message, without its shouting prefix, plus advice where one applies.
     *
     * @param string $message
     * @return string
     */
    private function tidyOwnMessage(string $message): string
    {
        $message = trim((string)preg_replace('/^EBAY SYNC (?:ABORTED|FAILED):\s*/', '', $message));
        foreach (self::OWN_MESSAGE_ADVICE as $pattern => $advice) {
            if (preg_match($pattern, $message)) {
                return rtrim($message, ' .') . '. ' . $advice;
            }
        }

        return $message;
    }

    /**
     * The numeric error IDs in an eBay response, in order.
     *
     * @param string $message
     * @return string[]
     */
    private function errorIds(string $message): array
    {
        preg_match_all('/"errorId"\s*:\s*(\d+)/', $message, $matches);

        return $matches[1] ?? [];
    }

    /**
     * The human-readable part of an eBay error.
     *
     * Responses are JSON, and matching the raw text would catch field names such as "category":"Request",
     * so the "message" values are used when present.
     *
     * @param string $message
     * @return string
     */
    private function readableText(string $message): string
    {
        if (preg_match_all('/"message"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $message, $matches) && $matches[1]) {
            return str_replace(['\\"', '\\n'], ['"', ' '], implode(' ', $matches[1]));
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
