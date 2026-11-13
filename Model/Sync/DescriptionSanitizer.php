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
}
