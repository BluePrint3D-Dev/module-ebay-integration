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
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\HTTP\Client\Curl;
use Psr\Log\LoggerInterface;
use BluePrint3D\EbayIntegration\Model\Config\Source\Environment;

/**
 * Class Callback
 * Handles the OAuth callback from eBay after a user grants authorization.
 *
 * Note: eBay's "redirect_uri" is the app's registered RuName, not a real URL - the
 * actual URL this controller lives at must be configured as that RuName's "Auth
 * Accepted URL" in the eBay Developer Portal (done once, out-of-band, per environment).
 */
class Callback extends Action
{
    public const ADMIN_RESOURCE = 'Magento_Backend::all';

    private const TOKEN_URL_PRODUCTION = 'https://api.ebay.com/identity/v1/oauth2/token';
    private const TOKEN_URL_SANDBOX = 'https://api.sandbox.ebay.com/identity/v1/oauth2/token';

    /**
     * @var ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * @var WriterInterface
     */
    protected $configWriter;

    /**
     * @var TypeListInterface
     */
    protected $cacheTypeList;

    /**
     * @var Curl
     */
    protected $curl;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @var EncryptorInterface
     */
    protected $encryptor;

    /**
     * Callback constructor.
     *
     * @param Context $context
     * @param ScopeConfigInterface $scopeConfig
     * @param WriterInterface $configWriter
     * @param TypeListInterface $cacheTypeList
     * @param Curl $curl
     * @param LoggerInterface $logger
     * @param EncryptorInterface $encryptor
     */
    public function __construct(
        Context $context,
        ScopeConfigInterface $scopeConfig,
        WriterInterface $configWriter,
        TypeListInterface $cacheTypeList,
        Curl $curl,
        LoggerInterface $logger,
        EncryptorInterface $encryptor
    ) {
        parent::__construct($context);
        $this->scopeConfig = $scopeConfig;
        $this->configWriter = $configWriter;
        $this->cacheTypeList = $cacheTypeList;
        $this->curl = $curl;
        $this->logger = $logger;
        $this->encryptor = $encryptor;
    }

    /**
     * Allow bypass of URL keys for the callback
     *
     * @return bool
     */
    public function _processUrlKeys()
    {
        return true;
    }

    /**
     * Execute the OAuth callback processing
     *
     * @return \Magento\Framework\Controller\Result\Redirect
     */
    public function execute()
    {
        $request = $this->getRequest();
        $session = $this->_getSession();

        $code = $request->getParam('code');
        $state = $request->getParam('state');

        $savedState = $session->getEbayAuthState();

        if (!$state || $state !== $savedState) {
            $this->messageManager->addErrorMessage(
                __('Security Error: eBay State mismatch. Please try connecting again.')
            );
            return $this->redirectBack();
        }

        if (!$code) {
            $this->messageManager->addErrorMessage(__('Missing authorization code from eBay.'));
            return $this->redirectBack();
        }

        $appId = $this->scopeConfig->getValue('ebay_integration/api/app_id');
        $certId = $this->scopeConfig->getValue('ebay_integration/api/cert_id');
        $ruName = $this->scopeConfig->getValue('ebay_integration/api/ru_name');
        $environment = $this->scopeConfig->getValue('ebay_integration/api/environment') ?: Environment::SANDBOX;

        // cert_id is saved via Magento\Config\Model\Config\Backend\Encrypted - decrypt before use
        $certIdDecrypted = $this->encryptor->decrypt($certId);

        $tokenUrl = $environment === Environment::PRODUCTION ? self::TOKEN_URL_PRODUCTION : self::TOKEN_URL_SANDBOX;

        $postData = http_build_query([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $ruName
        ]);

        try {
            $this->curl->addHeader('Content-Type', 'application/x-www-form-urlencoded');
            $this->curl->addHeader('Authorization', 'Basic ' . base64_encode($appId . ':' . $certIdDecrypted));
            $this->curl->post($tokenUrl, $postData);

            $responseBody = $this->curl->getBody();
            // phpcs:ignore Magento2.Functions.DiscouragedFunction
            $response = json_decode($responseBody, true);

            if (isset($response['error'])) {
                $errorMsg = $response['error_description'] ?? $response['error'];
                $this->messageManager->addErrorMessage(__('eBay Token Error: %1', $errorMsg));
                $this->logger->error('Ebay Token Exchange Error', ['response' => $responseBody]);
            } elseif (isset($response['access_token'])) {
                $this->configWriter->save('ebay_integration/api/access_token', $response['access_token']);
                $this->configWriter->save('ebay_integration/api/refresh_token', $response['refresh_token']);
                $this->cacheTypeList->cleanType('config');

                $session->unsEbayAuthState();

                $this->messageManager->addSuccessMessage(
                    __('Successfully authenticated with eBay! Your account is now connected.')
                );
            } else {
                $this->messageManager->addErrorMessage(
                    __('Unexpected response from eBay. Check logs for details.')
                );
            }
        } catch (\Exception $e) {
            $this->messageManager->addExceptionMessage(
                $e,
                __('An error occurred while connecting to eBay: %1', $e->getMessage())
            );
        }

        return $this->redirectBack();
    }

    /**
     * Standardized redirect back to the configuration page.
     *
     * @return \Magento\Framework\Controller\Result\Redirect
     */
    private function redirectBack()
    {
        $resultRedirect = $this->resultRedirectFactory->create();
        return $resultRedirect->setPath('adminhtml/system_config/edit', ['section' => 'ebay_integration']);
    }
}
