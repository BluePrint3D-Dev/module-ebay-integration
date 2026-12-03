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
namespace BluePrint3D\EbayIntegration\Setup\Patch\Data;

use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Entity\Attribute\ScopedAttributeInterface;
use Magento\Eav\Setup\EavSetupFactory;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Class AddEbayFulfillmentPolicyAttribute
 * Data patch for installing the optional ebay_fulfillment_policy_id product attribute.
 */
class AddEbayFulfillmentPolicyAttribute implements DataPatchInterface
{
    /**
     * @var ModuleDataSetupInterface
     */
    private $moduleDataSetup;

    /**
     * @var EavSetupFactory
     */
    private $eavSetupFactory;

    /**
     * AddEbayFulfillmentPolicyAttribute constructor.
     *
     * @param ModuleDataSetupInterface $moduleDataSetup
     * @param EavSetupFactory $eavSetupFactory
     */
    public function __construct(
        ModuleDataSetupInterface $moduleDataSetup,
        EavSetupFactory $eavSetupFactory
    ) {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->eavSetupFactory = $eavSetupFactory;
    }

    /**
     * Apply setup patch
     *
     * @return $this
     */
    public function apply()
    {
        $this->moduleDataSetup->getConnection()->startSetup();
        $eavSetup = $this->eavSetupFactory->create(['setup' => $this->moduleDataSetup]);

        $eavSetup->addAttribute(Product::ENTITY, 'ebay_fulfillment_policy_id', [
            'type' => 'varchar',
            'label' => 'eBay Postage Policy',
            'input' => 'select',
            'source' => \BluePrint3D\EbayIntegration\Model\Product\Attribute\Source\FulfillmentPolicy::class,
            'required' => false,
            'global' => ScopedAttributeInterface::SCOPE_STORE,
            'group' => 'BluePrint3D Ebay Integration',
            'sort_order' => 40,
            'note' => 'Overrides the store default postage (fulfilment) policy for this product, for example one '
                . 'with a longer dispatch time. Leave on the store default if unsure. Run "Sync from eBay" in '
                . 'the eBay settings to refresh the list.',
        ]);

        $this->moduleDataSetup->getConnection()->endSetup();

        return $this;
    }

    /**
     * Get array of patches this patch depends on
     *
     * @return array
     */
    public static function getDependencies()
    {
        return [\BluePrint3D\EbayIntegration\Setup\Patch\Data\AddEbayProductAttributes::class];
    }

    /**
     * Get aliases
     *
     * @return array
     */
    public function getAliases()
    {
        return [];
    }
}
