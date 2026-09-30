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
 * Class Condition
 * Source model for eBay's required item-condition enum. Every offer must carry one of
 * these exact values, unlike Etsy which has no equivalent field.
 */
class Condition extends AbstractSource
{
    /**
     * Retrieve all eBay condition options
     *
     * @return array
     */
    public function getAllOptions()
    {
        if ($this->_options === null) {
            $this->_options = [
                ['value' => 'NEW', 'label' => __('New')],
                ['value' => 'NEW_OTHER', 'label' => __('New (other) - open box')],
                ['value' => 'NEW_WITH_DEFECTS', 'label' => __('New with defects')],
                ['value' => 'USED_EXCELLENT', 'label' => __('Used - Excellent')],
                ['value' => 'USED_VERY_GOOD', 'label' => __('Used - Very Good')],
                ['value' => 'USED_GOOD', 'label' => __('Used - Good')],
                ['value' => 'USED_ACCEPTABLE', 'label' => __('Used - Acceptable')],
                ['value' => 'FOR_PARTS_OR_NOT_WORKING', 'label' => __('For parts or not working')],
            ];
        }
        return $this->_options;
    }
}
