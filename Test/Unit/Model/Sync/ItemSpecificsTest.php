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

use BluePrint3D\EbayIntegration\Model\Sync\ItemSpecifics;
use PHPUnit\Framework\TestCase;

class ItemSpecificsTest extends TestCase
{
    /** @var ItemSpecifics */
    private ItemSpecifics $parser;

    protected function setUp(): void
    {
        $this->parser = new ItemSpecifics();
    }

    public function testParsesOneSpecificPerLine(): void
    {
        $this->assertSame(
            ['Type' => ['Cake Topper'], 'Personalise' => ['Yes']],
            $this->parser->parse("Type=Cake Topper\nPersonalise=Yes")
        );
    }

    public function testSeveralValuesAreSeparatedByPipes(): void
    {
        $this->assertSame(['Colour' => ['Red', 'Blue']], $this->parser->parse('Colour=Red | Blue'));
    }

    public function testBlankLinesCommentsAndLinesWithoutAnEqualsSignAreIgnored(): void
    {
        $text = "\n# a comment\nType=Cake Topper\nnonsense\n=novalue\nEmpty=\n   \n";
        $this->assertSame(['Type' => ['Cake Topper']], $this->parser->parse($text));
    }

    public function testWindowsLineEndingsAndSpacesAreHandled(): void
    {
        $this->assertSame(
            ['Type' => ['Cake Topper'], 'Occasion' => ['Birthday']],
            $this->parser->parse("  Type = Cake Topper  \r\n Occasion=Birthday\r\n")
        );
    }

    public function testOnlyTheFirstEqualsSplitsNameFromValue(): void
    {
        $this->assertSame(['Size' => ['6"=15cm']], $this->parser->parse('Size=6"=15cm'));
    }

    public function testNamesAndValuesAreCappedAtSixtyFiveCharacters(): void
    {
        $parsed = $this->parser->parse(str_repeat('N', 80) . '=' . str_repeat('v', 80));

        $this->assertSame(65, mb_strlen(array_key_first($parsed)));
        $this->assertSame(65, mb_strlen($parsed[array_key_first($parsed)][0]));
    }

    public function testNullAndEmptyGiveNothing(): void
    {
        $this->assertSame([], $this->parser->parse(null));
        $this->assertSame([], $this->parser->parse(''));
    }
}
