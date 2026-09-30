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
namespace BluePrint3D\EbayIntegration\Controller\Adminhtml\Policy;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use BluePrint3D\EbayIntegration\Service\AccountSync;

/**
 * Class Sync
 * Handles admin request to trigger eBay business-policy and inventory-location sync.
 */
class Sync extends Action
{
    /**
     * ACL resource
     */
    public const ADMIN_RESOURCE = 'Magento_Backend::all';

    /**
     * @var AccountSync
     */
    protected $accountSync;

    /**
     * Sync constructor.
     *
     * @param Context $context
     * @param AccountSync $accountSync
     */
    public function __construct(
        Context $context,
        AccountSync $accountSync
    ) {
        parent::__construct($context);
        $this->accountSync = $accountSync;
    }

    /**
     * Execute action
     *
     * @return \Magento\Framework\Controller\Result\Redirect
     */
    public function execute()
    {
        try {
            $count = $this->accountSync->execute();
            $this->messageManager->addSuccessMessage(
                __("Success! Synced %1 option(s) across your eBay policies and locations.", $count)
            );
        } catch (\Exception $e) {
            $this->messageManager->addErrorMessage(
                __("Error syncing eBay policies/locations: %1", $e->getMessage())
            );
        }

        $resultRedirect = $this->resultRedirectFactory->create();
        return $resultRedirect->setPath('adminhtml/system_config/edit', ['section' => 'ebay_integration']);
    }
}
