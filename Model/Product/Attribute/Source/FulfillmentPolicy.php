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
namespace BluePrint3D\EbayIntegration\Model\Product\Attribute\Source;

use BluePrint3D\EbayIntegration\Model\Config\Source\FulfillmentPolicy as CachedPolicies;
use Magento\Eav\Model\Entity\Attribute\Source\AbstractSource;

/**
 * Class FulfillmentPolicy
 * Product dropdown of the eBay postage policies last synced from the seller account.
 */
class FulfillmentPolicy extends AbstractSource
{
    /**
     * @var CachedPolicies
     */
    private $cachedPolicies;

    /**
     * FulfillmentPolicy constructor.
     *
     * @param CachedPolicies $cachedPolicies
     */
    public function __construct(CachedPolicies $cachedPolicies)
    {
        $this->cachedPolicies = $cachedPolicies;
    }

    /**
     * The "store default" choice followed by every synced policy.
     *
     * @return array
     */
    public function getAllOptions()
    {
        $options = [['value' => '', 'label' => __('Use the store default')]];
        foreach ($this->cachedPolicies->toOptionArray() as $option) {
            if ((string)$option['value'] !== '') {
                $options[] = $option;
            }
        }

        return $options;
    }
}
