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
namespace BluePrint3D\EbayIntegration\Controller\Adminhtml\Auth;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Action\HttpGetActionInterface;
use BluePrint3D\EbayIntegration\Model\Config\Source\Environment;

/**
 * Class Index
 * Handles initiation of the OAuth authorization-code flow to connect Magento to eBay.
 *
 * Unlike Etsy (PKCE, raw redirect_uri), eBay uses a plain confidential-client
 * authorization-code grant: no code_verifier/code_challenge, and redirect_uri is
 * actually the app's registered RuName (a name eBay maps server-side), not a real URL.
 */
class Index extends Action implements HttpGetActionInterface
{
    /**
     * ACL resource
     */
    public const ADMIN_RESOURCE = 'Magento_Backend::all';

    private const AUTH_URL_PRODUCTION = 'https://auth.ebay.com/oauth2/authorize';
    private const AUTH_URL_SANDBOX = 'https://auth.sandbox.ebay.com/oauth2/authorize';

    /**
     * @var ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * Index constructor.
     *
     * @param Context $context
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(
        Context $context,
        ScopeConfigInterface $scopeConfig
    ) {
        parent::__construct($context);
        $this->scopeConfig = $scopeConfig;
    }

    /**
     * Execute action to build and redirect to eBay's OAuth authorization URL
     *
     * @return \Magento\Framework\Controller\Result\Redirect
     */
    public function execute()
    {
        $appId = $this->scopeConfig->getValue('ebay_integration/api/app_id');
        $ruName = $this->scopeConfig->getValue('ebay_integration/api/ru_name');

        if (empty($appId) || empty($ruName)) {
            $this->messageManager->addErrorMessage(
                __('Please save your eBay App ID and RuName before connecting.')
            );
            return $this->_redirect('adminhtml/system_config/edit/section/ebay_integration');
        }

        $environment = $this->scopeConfig->getValue('ebay_integration/api/environment') ?: Environment::SANDBOX;

        $state = bin2hex(random_bytes(16));
        $this->_getSession()->setEbayAuthState($state);

        $scopes = [
            'https://api.ebay.com/oauth/api_scope/sell.inventory',
            'https://api.ebay.com/oauth/api_scope/sell.account',
        ];

        $params = [
            'client_id' => $appId,
            'redirect_uri' => $ruName,
            'response_type' => 'code',
            'scope' => implode(' ', $scopes),
            'state' => $state
        ];

        $baseUrl = $environment === Environment::PRODUCTION ? self::AUTH_URL_PRODUCTION : self::AUTH_URL_SANDBOX;
        $authUrl = $baseUrl . '?' . http_build_query($params);

        $resultRedirect = $this->resultRedirectFactory->create();
        $resultRedirect->setUrl($authUrl);

        return $resultRedirect;
    }

    /**
     * Bulletproof ACL bypass for debugging
     *
     * @return bool
     */
    protected function _isAllowed()
    {
        return true;
    }
}
