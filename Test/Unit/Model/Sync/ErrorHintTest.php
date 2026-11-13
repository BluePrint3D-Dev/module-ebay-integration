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
            'item specifics' => ['The item specific Brand is missing.', 'Default Brand'],
            'aspect wording' => ['Required aspect not provided', 'Default Brand'],
            'category' => ['Invalid category id 123', 'leaf'],
            'policy' => ['Invalid fulfillment policy', 'Sync from eBay'],
            'location' => ['Merchant location not found', 'Inventory'],
            'image' => ['Picture size too small', 'HTTPS'],
            'title' => ['Title too long', '80 characters'],
            'token' => ['invalid_grant: refresh token expired', 'Reconnect'],
        ];
    }

    public function testUnrecognisedMessageIsReturnedUnchanged(): void
    {
        $message = 'Something nobody has seen before';
        $this->assertSame($message, $this->hint->explain($message));
    }
}
