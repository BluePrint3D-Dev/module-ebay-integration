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

use BluePrint3D\EbayIntegration\Model\Sync\ErrorHint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ErrorHintTest extends TestCase
{
    /** @var ErrorHint */
    private ErrorHint $hint;

    protected function setUp(): void
    {
        $this->hint = new ErrorHint();
    }

    #[DataProvider('messageProvider')]
    public function testAddsAHintForKnownProblems(string $message, string $expectedFragment): void
    {
        $out = $this->hint->explain($message);
        $this->assertStringStartsWith($message, $out);
        $this->assertStringContainsString('Hint:', $out);
        $this->assertStringContainsString($expectedFragment, $out);
    }

    public static function messageProvider(): array
    {
        return [
            'item specifics' => ['eBay API Error (400): The item specific Brand is missing.', 'eBay Item Specifics'],
            'aspect wording' => ['eBay API Error (400): Required aspect not provided', '65 characters'],
            'category' => ['eBay API Error (400): Invalid category id 123', 'leaf'],
            'policy' => ['eBay API Error (400): Invalid fulfillment policy', 'Sync from eBay'],
            'location' => ['eBay API Error (404): Merchant location not found', 'Inventory'],
            'image' => ['eBay API Error (400): Picture size too small', 'HTTPS'],
            'title' => ['eBay API Error (400): Title too long', '80 characters'],
            'token' => ['Cannot refresh eBay token: invalid_grant: refresh token expired', 'Reconnect'],
        ];
    }

    public function testOurOwnMessagesGetNoHintEvenWhenTheyMentionPolicies(): void
    {
        $message = 'eBay Listing Defaults are incomplete - Payment/Fulfillment/Return Policy and '
            . 'Inventory Location must all be selected before any product can sync.';
        $this->assertSame($message, $this->hint->explain($message));
    }

    public function testHintsReadEbaysMessageNotTheFieldNamesAroundIt(): void
    {
        $message = 'EBAY SYNC FAILED: eBay API Error (400): {"errors":[{"errorId":25718,"domain":"API_INVENTORY",'
            . '"category":"Request","message":"Invalid value for description. The length should be between 1 '
            . 'and 4000 characters."}]}';
        $out = $this->hint->explain($message);

        $this->assertStringContainsString('rejected the description', $out);
        $this->assertStringNotContainsString('rejected the category', $out);
    }

    public function testUnrecognisedMessageIsReturnedUnchanged(): void
    {
        $message = 'Something nobody has seen before';
        $this->assertSame($message, $this->hint->explain($message));
    }
}
