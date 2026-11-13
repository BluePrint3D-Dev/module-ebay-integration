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
 * Parses the "item specifics" a merchant types in the admin.
 *
 * Every eBay category requires its own item specifics (for Cake Toppers: Type, Brand ...), and
 * eBay rejects a listing that lacks one. One specific per line: "Name=Value", or several values
 * with "Name=Value1|Value2". Lines starting with # and blank lines are ignored.
 */
class ItemSpecifics
{
    /**
     * eBay limits an item specific name and each value to 65 characters.
     */
    private const MAX_LENGTH = 65;

    /**
     * Turn the typed text into eBay's aspects shape: name => [values].
     *
     * @param string|null $text
     * @return array
     */
    public function parse(?string $text): array
    {
        $aspects = [];

        foreach (preg_split('/\R/u', (string)$text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
                continue;
            }

            [$name, $rawValues] = explode('=', $line, 2);
            $name = mb_substr(trim($name), 0, self::MAX_LENGTH);
            $values = [];
            foreach (explode('|', $rawValues) as $value) {
                $value = mb_substr(trim($value), 0, self::MAX_LENGTH);
                if ($value !== '') {
                    $values[] = $value;
                }
            }

            if ($name !== '' && $values) {
                $aspects[$name] = $values;
            }
        }

        return $aspects;
    }
}
