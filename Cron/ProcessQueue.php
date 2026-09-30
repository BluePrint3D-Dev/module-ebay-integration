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
namespace BluePrint3D\EbayIntegration\Cron;

use BluePrint3D\EbayIntegration\Service\QueueManager;
use BluePrint3D\EbayIntegration\Service\ProductSync;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Class ProcessQueue
 * Cron task for processing queued eBay synchronization items in batches.
 */
class ProcessQueue
{
    /**
     * @var QueueManager
     */
    protected $queueManager;

    /**
     * @var ProductSync
     */
    protected $productSync;

    /**
     * @var ProductRepositoryInterface
     */
    protected $productRepository;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * ProcessQueue constructor.
     *
     * @param QueueManager $queueManager
     * @param ProductSync $productSync
     * @param ProductRepositoryInterface $productRepository
     * @param LoggerInterface $logger
     */
    public function __construct(
        QueueManager $queueManager,
        ProductSync $productSync,
        ProductRepositoryInterface $productRepository,
        LoggerInterface $logger
    ) {
        $this->queueManager = $queueManager;
        $this->productSync = $productSync;
        $this->productRepository = $productRepository;
        $this->logger = $logger;
    }

    /**
     * Process pending queue items in background batch.
     *
     * @return void
     */
    public function execute()
    {
        $pendingItems = $this->queueManager->getPendingItems(5);

        if (empty($pendingItems)) {
            return;
        }

        $this->logger->info("EBAY CRON: Processing " . count($pendingItems) . " queued products.");

        foreach ($pendingItems as $item) {
            try {
                $product = $this->productRepository->getById($item['product_id']);

                $this->productSync->syncRealTime($product);

                $this->queueManager->updateStatus($item['queue_id'], 'complete');

            } catch (\Exception $e) {
                $this->queueManager->markAsError($item['queue_id'], $e->getMessage());
                $this->logger->error("EBAY CRON FAILED for Product ID {$item['product_id']}: " . $e->getMessage());
            }
        }
    }
}
