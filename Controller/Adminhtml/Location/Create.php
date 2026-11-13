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
namespace BluePrint3D\EbayIntegration\Controller\Adminhtml\Location;

use BluePrint3D\EbayIntegration\Service\AccountSync;
use BluePrint3D\EbayIntegration\Service\LocationManager;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * Class Create
 * Creates an eBay inventory location from the Listing Defaults form, then refreshes the
 * Inventory Location dropdown so it can be picked straight away.
 */
class Create extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'BluePrint3D_EbayIntegration::config';

    /**
     * @var LocationManager
     */
    protected $locationManager;

    /**
     * @var AccountSync
     */
    protected $accountSync;

    /**
     * @var JsonFactory
     */
    protected $resultJsonFactory;

    /**
     * Create constructor.
     *
     * @param Context $context
     * @param LocationManager $locationManager
     * @param AccountSync $accountSync
     * @param JsonFactory $resultJsonFactory
     */
    public function __construct(
        Context $context,
        LocationManager $locationManager,
        AccountSync $accountSync,
        JsonFactory $resultJsonFactory
    ) {
        parent::__construct($context);
        $this->locationManager = $locationManager;
        $this->accountSync = $accountSync;
        $this->resultJsonFactory = $resultJsonFactory;
    }

    /**
     * Create the location and report the outcome as JSON.
     *
     * @return \Magento\Framework\Controller\Result\Json
     */
    public function execute()
    {
        $result = $this->resultJsonFactory->create();

        try {
            $key = $this->locationManager->create((array)$this->getRequest()->getPostValue());
        } catch (\Exception $e) {
            return $result->setData(['success' => false, 'message' => (string)$e->getMessage()]);
        }

        try {
            $this->accountSync->execute();
        } catch (\Exception $e) {
            // The location exists on eBay; the dropdown can be refreshed with the Sync button.
            $this->messageManager->addNoticeMessage(
                __('Location "%1" was created, but refreshing the lists failed. Use the Sync button.', $key)
            );

            return $result->setData(['success' => true, 'message' => (string)__('Created "%1".', $key)]);
        }

        $this->messageManager->addSuccessMessage(
            __('Inventory location "%1" was created on eBay. You can now select it below.', $key)
        );

        return $result->setData(['success' => true, 'message' => (string)__('Created "%1".', $key)]);
    }
}
