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
namespace BluePrint3D\EbayIntegration\Test\Unit\Service;

use BluePrint3D\EbayIntegration\Service\EbayCustomOptionManager;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class EbayCustomOptionManagerTest extends TestCase
{
    /**
     * @var string Unsupported-options handling mode the stubbed config returns.
     */
    private string $mode = 'lenient';

    private function manager(bool $variationsAvailable = false): EbayCustomOptionManager
    {
        $scope = $this->createMock(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnCallback(fn () => $this->mode);

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('getTableName')->willReturnArgument(0);
        $connection->method('isTableExists')->willReturn(false);
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);

        $manager = $this->getMockBuilder(EbayCustomOptionManager::class)
            ->setConstructorArgs([$scope, $this->createMock(LoggerInterface::class), $resource])
            ->onlyMethods(['isVariationSyncAvailable'])
            ->getMock();
        $manager->method('isVariationSyncAvailable')->willReturn($variationsAvailable);

        return $manager;
    }

    /**
     * A stand-in for a native product custom option. Real options expose getPrice($convert) and
     * getValues() as declared methods, which DataObject's magic getters cannot mimic.
     */
    private function option(string $type, string $title, bool $required, array $values = []): object
    {
        $valueObjects = array_map(
            fn ($v) => new class ($v[0], (float)$v[1]) {
                public function __construct(private string $title, private float $price)
                {
                }

                public function getTitle(): string
                {
                    return $this->title;
                }

                public function getPrice($convertToCurrentStore = false): float
                {
                    return $this->price;
                }
            },
            $values
        );

        return new class ($type, $title, $required, $valueObjects) {
            public function __construct(
                private string $type,
                private string $title,
                private bool $required,
                private array $values
            ) {
            }

            public function getType(): string
            {
                return $this->type;
            }

            public function getTitle(): string
            {
                return $this->title;
            }

            public function getIsRequire(): bool
            {
                return $this->required;
            }

            public function getValues(): array
            {
                return $this->values;
            }
        };
    }

    private function product(array $options): Product
    {
        $product = $this->createMock(Product::class);
        $product->method('getOptions')->willReturn($options);
        $product->method('getId')->willReturn(1);

        return $product;
    }

    public function testFreeTierNeverOffersVariations(): void
    {
        $manager = new EbayCustomOptionManager(
            $this->createMock(ScopeConfigInterface::class),
            $this->createMock(LoggerInterface::class),
            $this->createMock(ResourceConnection::class)
        );
        $this->assertFalse($manager->isVariationSyncAvailable());
    }

    public function testChoicesAreReadBackWhenAJustSavedProductHasNone(): void
    {
        $product = $this->product([$this->option('drop_down', 'Back of card', true)]);
        $product->expects($this->atLeastOnce())->method('getProductOptionsCollection')->willReturn([
            $this->option('drop_down', 'Back of card', true, [['Left blank', 0], ['Printed message', 2]]),
        ]);

        $dropdowns = $this->manager(true)->extractPricedDropdowns($product);

        $this->assertSame('Back of card', $dropdowns[0]['title']);
        $this->assertSame([0.0, 2.0], array_column($dropdowns[0]['values'], 'price'));
    }

    public function testOptionsThatAlreadyHaveChoicesAreNotReadAgain(): void
    {
        $product = $this->product([$this->option('drop_down', 'Colour', true, [['Red', 1]])]);
        $product->expects($this->never())->method('getProductOptionsCollection');

        $this->assertCount(1, $this->manager(true)->extractPricedDropdowns($product));
    }

    public function testNoOptionsMeansNoInstructions(): void
    {
        $this->assertNull($this->manager()->extractPersonalizationInstructions($this->product([])));
    }

    public function testFieldsAndDropdownsAreSummarised(): void
    {
        $product = $this->product([
            $this->option('field', 'Name', true),
            $this->option('drop_down', 'Colour', false, [['Red', 0], ['Blue', 0]]),
        ]);

        $this->assertSame(
            'Name; Colour (Red/Blue) (optional)',
            $this->manager()->extractPersonalizationInstructions($product)
        );
    }

    public function testUnsupportedTypesAreIgnored(): void
    {
        $product = $this->product([$this->option('file', 'Upload', false)]);
        $this->assertNull($this->manager()->extractPersonalizationInstructions($product));
    }

    public function testPricedDropdownStaysInInstructionsOnFreeTier(): void
    {
        $product = $this->product([$this->option('drop_down', 'Size', true, [['S', 0], ['L', 2.0]])]);

        $this->assertSame('Size (S/L)', $this->manager(false)->extractPersonalizationInstructions($product));
        $this->assertSame([], $this->manager(false)->extractPricedDropdowns($product));
    }

    public function testPricedDropdownMovesToVariationsOnPro(): void
    {
        $product = $this->product([
            $this->option('drop_down', 'Size', true, [['S', 0], ['L', 2.0]]),
            $this->option('field', 'Name', true),
        ]);
        $manager = $this->manager(true);

        $this->assertSame('Name', $manager->extractPersonalizationInstructions($product));
        $this->assertSame(
            [['title' => 'Size', 'values' => [['label' => 'S', 'price' => 0.0], ['label' => 'L', 'price' => 2.0]]]],
            $manager->extractPricedDropdowns($product)
        );
    }

    public function testSmallDropdownWithNoPriceIsAVariationOnPro(): void
    {
        $product = $this->product([
            $this->option('drop_down', 'Size', true, [['S', 0], ['L', 2.0]]),
            $this->option('drop_down', 'Message', true, [['Happy Birthday', 0], ['Congratulations', 0]]),
            $this->option('field', 'Name', true),
        ]);
        $manager = $this->manager(true);

        $this->assertSame(['Size', 'Message'], array_column($manager->extractPricedDropdowns($product), 'title'));
        $this->assertSame('Name', $manager->extractPersonalizationInstructions($product));
    }

    public function testUnpricedDropdownStaysInTextOnFreeTier(): void
    {
        $product = $this->product([$this->option('drop_down', 'Colour', true, [['Red', 0], ['Blue', 0]])]);

        $this->assertSame([], $this->manager(false)->extractPricedDropdowns($product));
        $this->assertSame('Colour (Red/Blue)', $this->manager(false)->extractPersonalizationInstructions($product));
    }

    public function testLongUnpricedListStaysInText(): void
    {
        $values = array_map(fn ($i) => ['Choice ' . $i, 0], range(1, 11));
        $product = $this->product([$this->option('drop_down', 'Pick', false, $values)]);

        $this->assertSame([], $this->manager(true)->extractPricedDropdowns($product));
        $this->assertNotNull($this->manager(true)->extractPersonalizationInstructions($product));
    }

    public function testLongRequiredListIsAVariationUpToThirtyChoices(): void
    {
        $values = array_map(fn ($i) => ['Rank ' . $i, 0], range(1, 30));
        $product = $this->product([$this->option('drop_down', 'Rank', true, $values)]);

        $this->assertSame(['Rank'], array_column($this->manager(true)->extractPricedDropdowns($product), 'title'));

        $values[] = ['Rank 31', 0];
        $product = $this->product([$this->option('drop_down', 'Rank', true, $values)]);

        $this->assertSame([], $this->manager(true)->extractPricedDropdowns($product));
    }

    public function testVariationLabelsKeepUpToSixtyFiveCharacters(): void
    {
        $long = str_repeat('a', 60);
        $tooLong = str_repeat('b', 80);
        $product = $this->product([$this->option('drop_down', 'Line', true, [[$long, 0], [$tooLong, 0]])]);

        $labels = array_column($this->manager(true)->extractPricedDropdowns($product)[0]['values'], 'label');

        $this->assertSame([$long, str_repeat('b', 65)], $labels);
    }

    public function testSingleChoiceDropdownIsNotAVariation(): void
    {
        $product = $this->product([$this->option('drop_down', 'Only', true, [['One', 0]])]);

        $this->assertSame([], $this->manager(true)->extractPricedDropdowns($product));
    }

    public function testPricedDropdownsTakeThePlacesBeforeUnpricedOnes(): void
    {
        $product = $this->product([
            $this->option('drop_down', 'Message', true, [['A', 0], ['B', 0]]),
            $this->option('drop_down', 'Size', true, [['S', 0], ['L', 2.0]]),
            $this->option('drop_down', 'Colour', true, [['Red', 0], ['Blue', 1.0]]),
        ]);
        $manager = $this->manager(true);

        $this->assertSame(['Size', 'Colour'], array_column($manager->extractPricedDropdowns($product), 'title'));
        $this->assertSame('Message (A/B)', $manager->extractPersonalizationInstructions($product));
    }

    public function testChoiceOnlyDropdownIsDroppedWhenCombinationsExceedEbayLimit(): void
    {
        $many = array_map(fn ($i) => ['Size ' . $i, $i], range(1, 30));
        $ten = array_map(fn ($i) => ['Msg ' . $i, 0], range(1, 10));
        $product = $this->product([
            $this->option('drop_down', 'Size', true, $many),
            $this->option('drop_down', 'Message', true, $ten),
        ]);

        $this->assertSame(['Size'], array_column($this->manager(true)->extractPricedDropdowns($product), 'title'));
    }

    public function testPricedDropdownsOverCombinationLimitThrowInStrictMode(): void
    {
        $this->mode = 'strict';
        $values = array_map(fn ($i) => ['V' . $i, $i], range(1, 20));
        $product = $this->product([
            $this->option('drop_down', 'One', true, $values),
            $this->option('drop_down', 'Two', true, $values),
        ]);

        $this->expectException(LocalizedException::class);
        $this->manager(true)->extractPricedDropdowns($product);
    }

    public function testThirdPricedDropdownIsDroppedInLenientMode(): void
    {
        $dd = fn ($t) => $this->option('drop_down', $t, true, [['a', 0], ['b', 1.0]]);
        $result = $this->manager(true)->extractPricedDropdowns($this->product([$dd('One'), $dd('Two'), $dd('Three')]));

        $this->assertCount(2, $result);
    }

    public function testThirdPricedDropdownThrowsInStrictMode(): void
    {
        $this->mode = 'strict';
        $dd = fn ($t) => $this->option('drop_down', $t, true, [['a', 0], ['b', 1.0]]);

        $this->expectException(LocalizedException::class);
        $this->manager(true)->extractPricedDropdowns($this->product([$dd('One'), $dd('Two'), $dd('Three')]));
    }

    private function takenOver(array $options, array $map): Product
    {
        $product = $this->createMock(Product::class);
        $product->method('getOptions')->willReturn($options);
        $product->method('getId')->willReturn(1);
        $product->method('getData')->willReturnCallback(
            fn ($key = '') => $key === 'ebay_sku_map' ? json_encode($map) : null
        );

        return $product;
    }

    public function testATakenOverListingKeepsOnlyTheVariationsItCameWith(): void
    {
        $product = $this->takenOver(
            [
                $this->option('drop_down', 'Size', true, [['S', 0], ['L', 2.0]]),
                $this->option('drop_down', 'Design Style', true, [['Classic', 0], ['Modern', 0]]),
                $this->option('field', 'Name', true),
            ],
            ['group' => 'G', 'variants' => ['s' => 'c1'], 'names' => ['Size' => 'Size (Width)']]
        );
        $manager = $this->manager(true);

        $this->assertSame(['Size'], array_column($manager->extractPricedDropdowns($product), 'title'));
        $this->assertSame(
            'Design Style (Classic/Modern); Name',
            $manager->extractPersonalizationInstructions($product)
        );
        $this->assertSame('Design Style (Classic/Modern)', $manager->describeChoicesOutsideTakeover($product));
    }

    public function testATakenOverSingleItemGainsNoVariations(): void
    {
        $product = $this->takenOver(
            [$this->option('drop_down', 'Style', true, [['A', 0], ['B', 0]])],
            ['single' => 'sku']
        );

        $this->assertSame([], $this->manager(true)->extractPricedDropdowns($product));
        $this->assertSame('Style (A/B)', $this->manager(true)->describeChoicesOutsideTakeover($product));
    }

    public function testANewPricedDropdownOnATakenOverListingIsRefusedInStrictMode(): void
    {
        $this->mode = 'strict';
        $product = $this->takenOver(
            [
                $this->option('drop_down', 'Size', true, [['S', 0], ['L', 2.0]]),
                $this->option('drop_down', 'Gift box', true, [['No', 0], ['Yes', 3.0]]),
            ],
            ['group' => 'G', 'variants' => ['s' => 'c1'], 'names' => ['Size' => 'Size']]
        );

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Gift box');
        $this->manager(true)->extractPricedDropdowns($product);
    }

    public function testAListingTheModuleCreatedHasNothingToAskFor(): void
    {
        $product = $this->product([$this->option('drop_down', 'Style', true, [['A', 0], ['B', 0]])]);

        $this->assertNull($this->manager(true)->describeChoicesOutsideTakeover($product));
    }

    public function testDuplicateValueLabelsGetUniqueSuffixes(): void
    {
        $product = $this->product([$this->option('drop_down', 'Size', true, [['Big', 0], ['Big', 1.0]])]);
        $labels = array_column($this->manager(true)->extractPricedDropdowns($product)[0]['values'], 'label');

        $this->assertSame(['Big', 'Big (2)'], $labels);
    }

    public function testInstructionsOverLimitAreTruncatedWithEllipsisInLenientMode(): void
    {
        $product = $this->product([$this->option('field', str_repeat('£', 300), true)]);
        $out = $this->manager()->extractPersonalizationInstructions($product);

        $this->assertSame(250, mb_strlen($out));
        $this->assertStringEndsWith('…', $out);
    }

    public function testInstructionsOverLimitThrowInStrictMode(): void
    {
        $this->mode = 'strict';
        $product = $this->product([$this->option('field', str_repeat('a', 300), true)]);

        $this->expectException(LocalizedException::class);
        $this->manager()->extractPersonalizationInstructions($product);
    }
}
