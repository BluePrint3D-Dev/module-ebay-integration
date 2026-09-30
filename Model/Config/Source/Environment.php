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
namespace BluePrint3D\EbayIntegration\Model\Config\Source;

use Magento\Eav\Model\Entity\Attribute\Source\AbstractSource;

/**
 * Class Environment
 * Source model for choosing between eBay's Sandbox and Production environments.
 * eBay strictly separates these (different hostnames, different app credentials
 * per environment) - unlike Etsy, which has no sandbox at all.
 */
class Environment extends AbstractSource
{
    public const SANDBOX = 'sandbox';
    public const PRODUCTION = 'production';

    /**
     * Retrieve all options for the environment selector
     *
     * @return array
     */
    public function getAllOptions()
    {
        if ($this->_options === null) {
            $this->_options = [
                ['value' => self::SANDBOX, 'label' => __('Sandbox (testing)')],
                ['value' => self::PRODUCTION, 'label' => __('Production (live)')]
            ];
        }
        return $this->_options;
    }
}
