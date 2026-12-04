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
namespace BluePrint3D\EbayIntegration\Observer;

use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\App\Config\ScopeConfigInterface;
use BluePrint3D\EbayIntegration\Service\ProductSync;
use BluePrint3D\EbayIntegration\Service\QueueManager;
use Magento\Framework\Message\ManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Class ProductSaveObserver
 * Intercepts product saves to trigger or queue eBay synchronization.
 *
 * No auto-renew handling here, unlike Etsy - eBay listings don't have Etsy's
 * pay-to-renew-every-4-months model, so there's nothing equivalent to force off.
 */
class ProductSaveObserver implements ObserverInterface
{
    /**
     * @var ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * @var ProductSync
     */
    protected $productSync;

    /**
     * @var QueueManager
     */
    protected $queueManager;

    /**
     * @var ManagerInterface
     */
    protected $messageManager;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * ProductSaveObserver constructor.
     *
     * @param ScopeConfigInterface $scopeConfig
     * @param ProductSync $productSync
     * @param QueueManager $queueManager
     * @param ManagerInterface $messageManager
     * @param LoggerInterface $logger
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        ProductSync $productSync,
        QueueManager $queueManager,
        ManagerInterface $messageManager,
        LoggerInterface $logger
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->productSync = $productSync;
        $this->queueManager = $queueManager;
        $this->messageManager = $messageManager;
        $this->logger = $logger;
    }

    /**
     * Executes the observer on catalog_product_save_after
     *
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer)
    {
        $product = $observer->getEvent()->getProduct();

        $syncEnabled = (bool)$product->getData('ebay_sync_enabled');

        if (!$syncEnabled) {
            return;
        }

        $syncMode = $this->scopeConfig->getValue('ebay_integration/sync_settings/mode');

        if ($syncMode === 'realtime') {
            // Free edition product limit.
            if (!$this->queueManager->canQueueProduct((int)$product->getId())) {
                $this->logger->warning("EBAY SYNC LIMIT REACHED: Product ID " . $product->getId() . " skipped.");
                $this->messageManager->addErrorMessage($this->queueManager->getLimitMessage());
                return;
            }
            try {
                $listingId = $this->productSync->syncRealTime($product);
                $this->queueManager->recordSynced((int)$product->getId());
                $report = $this->productSync->consumeReport();
                $this->messageManager->addSuccessMessage(
                    $report ?? __("Synced to eBay. Listing (item) ID: %1", $listingId)
                );
            } catch (\Exception $e) {
                $this->messageManager->addErrorMessage($e->getMessage());
            }
        } else {
            $this->queueManager->addToQueue($product->getId());
            $this->logger->info("EBAY SYNC: Queuing Product ID " . $product->getId() . " for background sync.");
            $this->messageManager->addNoticeMessage(__("Product queued for eBay background sync."));
        }
    }
}
