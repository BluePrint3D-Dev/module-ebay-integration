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
namespace BluePrint3D\EbayIntegration\Test\Unit\Observer;

use BluePrint3D\EbayIntegration\Observer\ProductSaveObserver;
use BluePrint3D\EbayIntegration\Service\ProductSync;
use BluePrint3D\EbayIntegration\Service\QueueManager;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Framework\Message\ManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Real-time saves must count towards the product limit, just as queued ones do.
 */
class ProductSaveObserverLimitTest extends TestCase
{
    private function save(QueueManager $queue, ProductSync $sync, ManagerInterface $messages): void
    {
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturn('realtime');
        $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()
            ->onlyMethods(['getId'])->getMock();
        $product->method('getId')->willReturn(7);
        $product->setData('ebay_sync_enabled', 1);

        (new ProductSaveObserver($scope, $sync, $queue, $messages, $this->createStub(LoggerInterface::class)))
            ->execute(new Observer(['event' => new DataObject(['product' => $product])]));
    }

    public function testRealTimeSaveOverTheLimitIsNotSynced(): void
    {
        $queue = $this->createMock(QueueManager::class);
        $queue->method('canQueueProduct')->willReturn(false);
        $queue->method('getLimitMessage')->willReturn('limit');
        $queue->expects($this->never())->method('recordSynced');
        $sync = $this->createMock(ProductSync::class);
        $sync->expects($this->never())->method('syncRealTime');
        $messages = $this->createMock(ManagerInterface::class);
        $messages->expects($this->once())->method('addErrorMessage')->with('limit');

        $this->save($queue, $sync, $messages);
    }

    public function testSuccessfulRealTimeSyncTakesASlot(): void
    {
        $queue = $this->createMock(QueueManager::class);
        $queue->method('canQueueProduct')->willReturn(true);
        $queue->expects($this->once())->method('recordSynced')->with(7);
        $sync = $this->createMock(ProductSync::class);
        $sync->expects($this->once())->method('syncRealTime')->willReturn('123');

        $this->save($queue, $sync, $this->createStub(ManagerInterface::class));
    }

    public function testFailedRealTimeSyncDoesNotTakeASlot(): void
    {
        $queue = $this->createMock(QueueManager::class);
        $queue->method('canQueueProduct')->willReturn(true);
        $queue->expects($this->never())->method('recordSynced');
        $sync = $this->createMock(ProductSync::class);
        $sync->method('syncRealTime')->willThrowException(new \Exception('nope'));

        $this->save($queue, $sync, $this->createStub(ManagerInterface::class));
    }
}
