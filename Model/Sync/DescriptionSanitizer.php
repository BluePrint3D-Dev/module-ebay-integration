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
 * Makes a Magento product description acceptable to eBay.
 *
 * eBay accepts HTML in listingDescription but rejects (or silently strips) active content:
 * scripts, iframes, plugins, forms, and hyperlinks. Magento descriptions routinely carry
 * Page Builder wrappers, widget directives and links to the store, so they are cleaned here
 * before they reach the API rather than failing at publish time.
 */
class DescriptionSanitizer
{
    /**
     * eBay's listingDescription limit is 500,000 characters.
     */
    private const MAX_LENGTH = 500000;

    /**
     * Elements removed together with everything inside them.
     */
    private const BLOCK_TAGS = [
        'script', 'style', 'iframe', 'object', 'embed', 'applet', 'form', 'noscript', 'template'
    ];

    /**
     * Void/inline elements removed on their own.
     */
    private const SINGLE_TAGS = ['link', 'meta', 'base', 'input', 'button', 'select', 'textarea'];

    /**
     * Clean a description.
     *
     * @param string $html
     * @return string
     */
    public function sanitize(string $html): string
    {
        // Magento template directives such as {{widget ...}} / {{media url=...}}.
        $html = (string)preg_replace('/\{\{.*?\}\}/s', '', $html);
        // HTML comments (also catches Page Builder markers and conditional comments).
        $html = (string)preg_replace('/<!--.*?-->/s', '', $html);

        foreach (self::BLOCK_TAGS as $tag) {
            $html = (string)preg_replace('/<' . $tag . '\b[^>]*>.*?<\/' . $tag . '\s*>/is', '', $html);
            // Unclosed or stray opening/closing tag left behind.
            $html = (string)preg_replace('/<\/?' . $tag . '\b[^>]*>/i', '', $html);
        }
        foreach (self::SINGLE_TAGS as $tag) {
            $html = (string)preg_replace('/<\/?' . $tag . '\b[^>]*>/i', '', $html);
        }

        // Inline event handlers (onclick=, onerror=, ...), quoted or bare.
        $html = (string)preg_replace('/\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);
        // javascript: / data: URLs in any remaining attribute.
        $html = (string)preg_replace(
            '/\s+(href|src)\s*=\s*("\s*(javascript|data|vbscript):[^"]*"|\'\s*(javascript|data|vbscript):[^\']*\')/i',
            '',
            $html
        );

        // Page Builder and theme clutter: data-* hooks, classes, ids, inline styles, ARIA/role attributes.
        $html = (string)preg_replace(
            '/\s+(data-[a-z0-9_:-]+|class|id|style|role|contenteditable|aria-[a-z-]+)\s*='
            . '\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i',
            '',
            $html
        );

        // eBay forbids links: keep the visible text, drop the anchor.
        $html = (string)preg_replace('/<a\b[^>]*>(.*?)<\/a\s*>/is', '$1', $html);
        $html = (string)preg_replace('/<\/?a\b[^>]*>/i', '', $html);

        // Tidy whitespace left by the removals.
        $html = (string)preg_replace('/(\s*\R\s*){3,}/', "\n\n", $html);
        $html = trim($html);

        if (mb_strlen($html) > self::MAX_LENGTH) {
            $html = mb_substr($html, 0, self::MAX_LENGTH);
        }

        return $html;
    }

    /**
     * Turn an HTML description into plain text of at most $limit characters.
     *
     * Because eBay caps the per-item description at 4000 characters and needs no markup there,
     * the text is cut at the last whole word and never in the middle of one.
     *
     * @param string $html
     * @param int $limit Maximum characters.
     * @param int|null $byteLimit Optional maximum UTF-8 bytes (emoji and accents take several each).
     * @return string
     */
    public function toPlainText(string $html, int $limit, ?int $byteLimit = null): string
    {
        $html = $this->sanitize($html);
        // Keep paragraph and line breaks as line breaks before the tags are removed.
        $html = (string)preg_replace('/<\s*br\s*\/?>|<\/\s*(p|div|li|ul|ol|h[1-6]|tr|table)\s*>/i', "\n", $html);
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- no framework helper decodes entities
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string)preg_replace('/[ \t\x{00A0}]+/u', ' ', $text);
        $text = (string)preg_replace('/ ?\R ?/u', "\n", $text);
        $text = trim((string)preg_replace('/\n{3,}/', "\n\n", $text));

        $text = $this->cutAtWord($text, $limit);

        if ($byteLimit !== null && strlen($text) > $byteLimit) {
            $text = $this->cutAtWord((string)mb_strcut($text, 0, $byteLimit, 'UTF-8'), $limit);
        }

        return $text;
    }

    /**
     * Shorten to at most $limit characters, ending on a whole word where one is close enough.
     *
     * @param string $text
     * @param int $limit
     * @return string
     */
    private function cutAtWord(string $text, int $limit): string
    {
        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        $head = mb_substr($text, 0, $limit);
        $cut = max((int)mb_strrpos($head, ' '), (int)mb_strrpos($head, "\n"));

        return rtrim($cut > (int)($limit * 0.8) ? mb_substr($head, 0, $cut) : $head);
    }
}
