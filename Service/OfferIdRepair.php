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
namespace BluePrint3D\EbayIntegration\Service;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Action as ProductAction;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;

/**
 * Class OfferIdRepair
 * Rebuilds variation offer ID lists that were cut off by the old 255-character field.
 *
 * Only reads from eBay; the single thing it writes is the product's own ebay_offer_id.
 */
class OfferIdRepair
{
    /**
     * @var CollectionFactory
     */
    private $collectionFactory;

    /**
     * @var ProductAction
     */
    private $productAction;

    /**
     * @var EbayClient
     */
    private $ebayClient;

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @param CollectionFactory $collectionFactory
     * @param ProductAction $productAction
     * @param EbayClient $ebayClient
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(
        CollectionFactory $collectionFactory,
        ProductAction $productAction,
        EbayClient $ebayClient,
        ScopeConfigInterface $scopeConfig
    ) {
        $this->collectionFactory = $collectionFactory;
        $this->productAction = $productAction;
        $this->ebayClient = $ebayClient;
        $this->scopeConfig = $scopeConfig;
    }

    /**
     * Products whose stored offer ID list is no longer readable.
     *
     * @return Product[]
     */
    public function findDamaged(): array
    {
        $collection = $this->collectionFactory->create();
        $collection->setStoreId(0);
        $collection->addAttributeToSelect(['ebay_offer_id', 'ebay_sku_map']);
        $collection->addAttributeToFilter('ebay_offer_id', ['like' => '{%']);

        $damaged = [];
        foreach ($collection as $product) {
            if ($this->isDamaged((string)$product->getData('ebay_offer_id'))) {
                $damaged[] = $product;
            }
        }

        return $damaged;
    }

    /**
     * Whether a stored value looks like an offer ID list but cannot be read.
     *
     * @param string $value
     * @return bool
     */
    public function isDamaged(string $value): bool
    {
        return str_starts_with($value, '{') && !is_array(json_decode($value, true));
    }

    /**
     * Ask eBay for the offer ID of every variant of the product's listing and store the full list.
     *
     * Nothing is stored unless every variant is found.
     *
     * @param Product $product
     * @return int Number of offer IDs restored.
     * @throws LocalizedException
     */
    public function repair(Product $product): int
    {
        $map = json_decode((string)$product->getData('ebay_sku_map'), true);
        $groupKey = (string)($map['group'] ?? $product->getSku());
        $marketplaceId = $this->scopeConfig->getValue('ebay_integration/api/marketplace_id') ?: 'EBAY_GB';

        $group = $this->ebayClient->request('sell/inventory/v1/inventory_item_group/' . rawurlencode($groupKey));
        $skus = (array)($group['variantSKUs'] ?? []);
        if (!$skus) {
            throw new LocalizedException(__('eBay lists no variations for %1.', $groupKey));
        }

        $offerIds = [];
        foreach ($skus as $sku) {
            $response = $this->ebayClient->request(
                'sell/inventory/v1/offer',
                'GET',
                ['sku' => $sku, 'marketplace_id' => $marketplaceId]
            );
            $offerId = $response['offers'][0]['offerId'] ?? null;
            if (!$offerId) {
                throw new LocalizedException(__('eBay has no offer for variation %1.', $sku));
            }
            $offerIds[(string)$sku] = (string)$offerId;
        }

        $this->productAction->updateAttributes(
            [$product->getId()],
            ['ebay_offer_id' => json_encode($offerIds)],
            0
        );

        return count($offerIds);
    }
}
