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

use BluePrint3D\EbayIntegration\Model\Sync\ErrorTranslator;
use PHPUnit\Framework\TestCase;

class ErrorTranslatorTest extends TestCase
{
    private function ebay(int $errorId, string $message, int $status = 400): string
    {
        return 'eBay API Error (' . $status . '): {"errors":[{"errorId":' . $errorId
            . ',"domain":"API_INVENTORY","category":"Request","message":"' . $message . '"}]}';
    }

    private function translate(string $message): array
    {
        return (new ErrorTranslator())->translate($message);
    }

    public function testDescriptionTooLong(): void
    {
        $out = $this->translate($this->ebay(
            25718,
            'Invalid value for description. The length should be between 1 and 4000 characters.'
        ));

        $this->assertSame('EBAY-25718', $out['code']);
        $this->assertStringContainsString('description is too long', $out['text']);
        $this->assertStringNotContainsString('{', $out['text']);
        $this->assertStringNotContainsString('category', $out['text']);
    }

    public function testMissingItemSpecificNamesIt(): void
    {
        $out = $this->translate($this->ebay(25002, 'The item specific Type is missing. Add Type to this listing.'));

        $this->assertSame('EBAY-25002', $out['code']);
        $this->assertStringContainsString('"Type"', $out['text']);
        $this->assertStringContainsString('eBay Item Specifics', $out['text']);
    }

    public function testItemSpecificTooLong(): void
    {
        $out = $this->translate($this->ebay(25002, 'Personalization Instructions value too long, max 65 chars'));

        $this->assertStringContainsString('65 characters', $out['text']);
    }

    public function testMixedPictureHosting(): void
    {
        $out = $this->translate($this->ebay(25014, 'A mixture of Self Hosted and EPS pictures is not allowed.'));

        $this->assertSame('EBAY-25014', $out['code']);
        $this->assertStringContainsString('hosted by eBay', $out['text']);
    }

    public function testVariationMismatch(): void
    {
        $out = $this->translate($this->ebay(25013, 'The variation specifics do not match.'));

        $this->assertSame('EBAY-25013', $out['code']);
        $this->assertStringContainsString('do not match the Magento options', $out['text']);
    }

    public function testExpiredConnection(): void
    {
        foreach (['Token Refresh Error: invalid_grant', 'eBay API credentials missing. Please authenticate.'] as $raw) {
            $out = $this->translate($raw);
            $this->assertSame('EBAY-AUTH', $out['code']);
            $this->assertStringContainsString('click Connect again', $out['text']);
        }
    }

    public function testPolicyAndLocationWordingWithoutErrorIds(): void
    {
        $policy = $this->translate('eBay API Error (400): {"errors":[{"message":"Invalid payment policy"}]}');
        $location = $this->translate('eBay API Error (400): {"errors":[{"message":"Invalid merchant location"}]}');

        $this->assertSame('EBAY-POLICY', $policy['code']);
        $this->assertSame('EBAY-LOCATION', $location['code']);
    }

    public function testUnknownEbayErrorQuotesEbayAndGivesAReference(): void
    {
        $out = $this->translate($this->ebay(99999, 'Something nobody has seen'));

        $this->assertSame('EBAY-99999', $out['code']);
        $this->assertStringContainsString('eBay said: "Something nobody has seen"', $out['text']);
        $this->assertStringNotContainsString('errorId', $out['text']);
    }

    public function testUnknownEbayErrorWithoutJsonUsesTheStatus(): void
    {
        $out = $this->translate('eBay API Error (503): upstream gone');

        $this->assertSame('EBAY-HTTP-503', $out['code']);
        $this->assertStringContainsString('eBay refused this product', $out['text']);
    }

    public function testOwnMessageLosesItsShoutingPrefixAndHasNoCode(): void
    {
        $out = $this->translate('EBAY SYNC ABORTED: The options are too long.');

        $this->assertNull($out['code']);
        $this->assertSame('The options are too long.', $out['text']);
    }

    public function testVariationMismatchFromTheModuleGetsFixAdvice(): void
    {
        $out = $this->translate(
            'The eBay variations do not match the Magento options one-to-one: no eBay variant for "S / A".'
        );

        $this->assertNull($out['code']);
        $this->assertStringContainsString('end that eBay listing', $out['text']);
    }

    public function testPlainOwnMessageIsLeftAlone(): void
    {
        $this->assertSame(
            'Something nobody has seen before',
            $this->translate('Something nobody has seen before')['text']
        );
    }
}
