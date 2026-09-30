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

/**
 * Class FulfillmentPolicy
 * Config dropdown of the seller's eBay Fulfillment (shipping) Policies, cached by AccountSync.
 */
class FulfillmentPolicy extends AbstractCachedOptionSource
{
    /**
     * @inheritDoc
     */
    protected function getConfigPath(): string
    {
        return 'ebay_integration/listing_defaults/fulfillment_policy_cache';
    }

    /**
     * @inheritDoc
     */
    protected function getPlaceholderLabel()
    {
        return __('-- Please Select a Fulfillment Policy --');
    }
}
