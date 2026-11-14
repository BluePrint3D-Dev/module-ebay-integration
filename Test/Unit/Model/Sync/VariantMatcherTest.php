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

use BluePrint3D\EbayIntegration\Model\Sync\VariantMatcher;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;

class VariantMatcherTest extends TestCase
{
    /** @var VariantMatcher */
    private VariantMatcher $matcher;

    protected function setUp(): void
    {
        $this->matcher = new VariantMatcher();
    }

    private function sizes(): array
    {
        return [[
            'title' => 'Size',
            'values' => [
                ['label' => 'Medium (Approx 6")', 'price' => 0.0],
                ['label' => 'Large (Approx 7")', 'price' => 2.0],
                ['label' => 'X-Large (Approx 8")', 'price' => 4.0],
            ],
        ]];
    }

    private function ebaySizes(): array
    {
        $values = ['Medium (Approx 6")', 'Large (Approx 7")', 'X-Large (Approx 8")'];

        return [['name' => 'Size (Width)', 'values' => $values]];
    }

    public function testNormaliseIgnoresCaseSpacingAndPunctuation(): void
    {
        $this->assertSame(
            VariantMatcher::normalise('X-Large (Approx 8")'),
            VariantMatcher::normalise('x large approx 8')
        );
        $this->assertSame('a|b', VariantMatcher::comboKey(['A', ' B! ']));
    }

    public function testDropdownIsPairedWithTheEbayVariationHoldingTheSameValues(): void
    {
        $names = $this->matcher->matchDropdowns($this->sizes(), $this->ebaySizes());
        $this->assertSame(['Size' => 'Size (Width)'], $names);
    }

    public function testDropdownValuesThatDifferAreNotMatched(): void
    {
        $ebay = [['name' => 'Size (Width)', 'values' => ['Medium (Approx 6")', 'Large (Approx 7")']]];
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('has no matching variation');
        $this->matcher->matchDropdowns($this->sizes(), $ebay);
    }

    public function testDifferentNumberOfVariationsIsRejected(): void
    {
        $ebay = $this->ebaySizes();
        $ebay[] = ['name' => 'Colour', 'values' => ['Red']];
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('varies by 2');
        $this->matcher->matchDropdowns($this->sizes(), $ebay);
    }

    public function testTwoDropdownsAreMatchedInAnyOrder(): void
    {
        $dropdowns = [
            ['title' => 'Colour', 'values' => [['label' => 'Red'], ['label' => 'Blue']]],
            ['title' => 'Size', 'values' => [['label' => 'S'], ['label' => 'L']]],
        ];
        $ebay = [
            ['name' => 'Size', 'values' => ['S', 'L']],
            ['name' => 'Colour', 'values' => ['Blue', 'Red']],
        ];
        $this->assertSame(['Colour' => 'Colour', 'Size' => 'Size'], $this->matcher->matchDropdowns($dropdowns, $ebay));
    }

    public function testEveryCombinationFindsItsOwnSku(): void
    {
        $items = [
            'AMB-c1' => ['Size (Width)' => ['Medium (Approx 6")']],
            'AMB-c2' => ['Size (Width)' => ['Large (Approx 7")']],
            'AMB-c3' => ['Size (Width)' => ['X-Large (Approx 8")']],
        ];
        $map = $this->matcher->matchVariants($this->sizes(), ['Size' => 'Size (Width)'], $items);

        $this->assertSame(
            [
                VariantMatcher::comboKey(['Medium (Approx 6")']) => 'AMB-c1',
                VariantMatcher::comboKey(['Large (Approx 7")']) => 'AMB-c2',
                VariantMatcher::comboKey(['X-Large (Approx 8")']) => 'AMB-c3',
            ],
            $map
        );
    }

    public function testAMissingEbayVariantStopsWithTheCombinationNamed(): void
    {
        $items = [
            'c1' => ['Size (Width)' => ['Medium (Approx 6")']],
            'c2' => ['Size (Width)' => ['Large (Approx 7")']],
        ];
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('no eBay variant for "X-Large (Approx 8")"');
        $this->matcher->matchVariants($this->sizes(), ['Size' => 'Size (Width)'], $items);
    }

    public function testAnExtraEbayVariantStopsToo(): void
    {
        $items = [
            'c1' => ['Size (Width)' => ['Medium (Approx 6")']],
            'c2' => ['Size (Width)' => ['Large (Approx 7")']],
            'c3' => ['Size (Width)' => ['X-Large (Approx 8")']],
            'c4' => ['Size (Width)' => ['XX-Large']],
        ];
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('c4 matches no Magento option combination');
        $this->matcher->matchVariants($this->sizes(), ['Size' => 'Size (Width)'], $items);
    }

    public function testTwoEbayVariantsForOneCombinationAreAmbiguous(): void
    {
        $items = [
            'c1' => ['Size (Width)' => ['Medium (Approx 6")']],
            'c1b' => ['Size (Width)' => ['medium approx 6']],
            'c2' => ['Size (Width)' => ['Large (Approx 7")']],
            'c3' => ['Size (Width)' => ['X-Large (Approx 8")']],
        ];
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('several eBay variants');
        $this->matcher->matchVariants($this->sizes(), ['Size' => 'Size (Width)'], $items);
    }
}
