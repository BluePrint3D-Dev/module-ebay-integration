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
namespace BluePrint3D\EbayIntegration\Test\Unit\Model\Sync;

use BluePrint3D\EbayIntegration\Model\Sync\DescriptionSanitizer;
use PHPUnit\Framework\TestCase;

class DescriptionSanitizerTest extends TestCase
{
    /** @var DescriptionSanitizer */
    private DescriptionSanitizer $sanitizer;

    protected function setUp(): void
    {
        $this->sanitizer = new DescriptionSanitizer();
    }

    public function testKeepsPlainHtmlFormatting(): void
    {
        $html = '<p>A <strong>lovely</strong> topper</p><ul><li>Acrylic</li></ul>';
        $this->assertSame($html, $this->sanitizer->sanitize($html));
    }

    public function testRemovesScriptAndStyleBlocksWithContents(): void
    {
        $out = $this->sanitizer->sanitize('<p>Hi</p><script>alert(1)</script><style>p{color:red}</style>');
        $this->assertSame('<p>Hi</p>', $out);
    }

    public function testRemovesIframeObjectEmbedAndForms(): void
    {
        $out = $this->sanitizer->sanitize(
            '<p>x</p><iframe src="https://evil"></iframe><object data="a"></object>'
            . '<embed src="b"><form action="/x"><input name="a"><button>Go</button></form>'
        );
        $this->assertSame('<p>x</p>', $out);
    }

    public function testStripsLinksButKeepsVisibleText(): void
    {
        $out = $this->sanitizer->sanitize('See <a href="https://example.com/x" target="_blank">our shop</a> now');
        $this->assertSame('See our shop now', $out);
    }

    public function testRemovesInlineEventHandlers(): void
    {
        $out = $this->sanitizer->sanitize('<img src="a.jpg" onerror="steal()" ONCLICK=\'x()\' alt="a">');
        $this->assertStringNotContainsStringIgnoringCase('onerror', $out);
        $this->assertStringNotContainsStringIgnoringCase('onclick', $out);
        $this->assertStringContainsString('alt="a"', $out);
    }

    public function testRemovesJavascriptUrls(): void
    {
        $out = $this->sanitizer->sanitize('<img src="javascript:alert(1)" alt="a">');
        $this->assertStringNotContainsString('javascript:', $out);
    }

    public function testRemovesMagentoDirectivesAndComments(): void
    {
        $out = $this->sanitizer->sanitize('<p>Hi</p>{{widget type="x"}}<!-- pagebuilder --><p>There</p>');
        $this->assertSame('<p>Hi</p><p>There</p>', $out);
    }

    public function testCollapsesRunsOfBlankLines(): void
    {
        $out = $this->sanitizer->sanitize("<p>a</p>\n\n\n\n\n<p>b</p>");
        $this->assertSame("<p>a</p>\n\n<p>b</p>", $out);
    }

    public function testStripsPageBuilderClutterButKeepsTheText(): void
    {
        $html = '<div data-content-type="row" data-appearance="contained" data-element="main">'
            . '<div class="pagebuilder-column" style="width:50%" data-pb-style="ABC123" id="x" role="main">'
            . '<p data-element="content" aria-label="hi">A lovely <strong class="b">topper</strong></p></div></div>';

        $this->assertSame(
            '<div><div><p>A lovely <strong>topper</strong></p></div></div>',
            $this->sanitizer->sanitize($html)
        );
    }

    public function testPlainTextKeepsLineBreaksAndDecodesEntities(): void
    {
        $out = $this->sanitizer->toPlainText('<p>Tom &amp; Jerry</p><p>Second&nbsp;line<br>third</p>', 4000);
        $this->assertSame("Tom & Jerry\nSecond line\nthird", $out);
    }

    public function testPlainTextIsCutAtAWholeWordWithinTheLimit(): void
    {
        $out = $this->sanitizer->toPlainText('<p>' . str_repeat('word ', 2000) . '</p>', 4000);

        $this->assertLessThanOrEqual(4000, mb_strlen($out));
        $this->assertStringEndsWith('word', $out);
    }

    public function testPlainTextStaysWithinTheByteLimitWhenFullOfEmoji(): void
    {
        $item = '<li>🔹 Handcrafted in our UK workshop – dispatched in 2-3 days</li>';
        $html = '<ul>' . str_repeat($item, 120) . '</ul>';
        $out = $this->sanitizer->toPlainText($html, 3500, 3800);

        $this->assertLessThanOrEqual(3800, strlen($out));
        $this->assertLessThanOrEqual(3500, mb_strlen($out));
        $this->assertTrue(mb_check_encoding($out, 'UTF-8'));

        // The cut falls on a whole word: the text continues with whitespace right after it.
        $full = $this->sanitizer->toPlainText($html, 1000000);
        $this->assertStringStartsWith($out, $full);
        $this->assertMatchesRegularExpression('/\s/u', mb_substr($full, mb_strlen($out), 1));
    }

    public function testPlainTextOfPageBuilderMarkupHasNoTagsOrAttributes(): void
    {
        $html = '<div data-content-type="row" data-appearance="contained"><div data-element="inner">'
            . '<h2>Stock Market Trader</h2><p>Made to order.</p></div></div>';
        $out = $this->sanitizer->toPlainText($html, 4000);

        $this->assertSame("Stock Market Trader\nMade to order.", $out);
    }

    public function testCapsAtEbayLimit(): void
    {
        $out = $this->sanitizer->sanitize(str_repeat('a', 600000));
        $this->assertSame(500000, mb_strlen($out));
    }

    public function testEmptyInputStaysEmpty(): void
    {
        $this->assertSame('', $this->sanitizer->sanitize('  '));
    }
}
