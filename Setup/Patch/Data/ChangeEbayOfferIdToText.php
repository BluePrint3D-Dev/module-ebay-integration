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

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\Eav\Setup\EavSetupFactory;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\EntityManager\MetadataPool;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Class ChangeEbayOfferIdToText
 * Moves ebay_offer_id from a 255-character field to a text field.
 *
 * A variation listing stores one offer ID per variant, so anything over about eight variants was cut off.
 * Existing values are carried across; ones already cut off are rebuilt with
 * bin/magento blueprint3d:ebay:repair-offer-ids.
 */
class ChangeEbayOfferIdToText implements DataPatchInterface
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
     * @var MetadataPool
     */
    private $metadataPool;

    /**
     * @param ModuleDataSetupInterface $moduleDataSetup
     * @param EavSetupFactory $eavSetupFactory
     * @param MetadataPool $metadataPool
     */
    public function __construct(
        ModuleDataSetupInterface $moduleDataSetup,
        EavSetupFactory $eavSetupFactory,
        MetadataPool $metadataPool
    ) {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->eavSetupFactory = $eavSetupFactory;
        $this->metadataPool = $metadataPool;
    }

    /**
     * Apply setup patch
     *
     * @return $this
     */
    public function apply()
    {
        $connection = $this->moduleDataSetup->getConnection();
        $connection->startSetup();

        $eavSetup = $this->eavSetupFactory->create(['setup' => $this->moduleDataSetup]);
        $attribute = $eavSetup->getAttribute(Product::ENTITY, 'ebay_offer_id');

        if ($attribute && $attribute['backend_type'] !== 'text') {
            $attributeId = (int)$attribute['attribute_id'];
            // entity_id on Open Source, row_id on Adobe Commerce.
            $linkField = $this->metadataPool->getMetadata(ProductInterface::class)->getLinkField();
            $columns = ['attribute_id', 'store_id', $linkField, 'value'];
            $from = $this->moduleDataSetup->getTable('catalog_product_entity_varchar');

            $select = $connection->select()->from($from, $columns)->where('attribute_id = ?', $attributeId);
            $connection->query($connection->insertFromSelect(
                $select,
                $this->moduleDataSetup->getTable('catalog_product_entity_text'),
                $columns,
                AdapterInterface::INSERT_ON_DUPLICATE
            ));
            $connection->delete($from, ['attribute_id = ?' => $attributeId]);

            $eavSetup->updateAttribute(
                Product::ENTITY,
                'ebay_offer_id',
                ['backend_type' => 'text', 'frontend_input' => 'textarea']
            );
        }

        $connection->endSetup();

        return $this;
    }

    /**
     * Get array of patches this patch depends on
     *
     * @return array
     */
    public static function getDependencies()
    {
        return [AddEbayOfferIdAttribute::class];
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
