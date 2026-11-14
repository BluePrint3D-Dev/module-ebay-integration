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

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\HTTP\Client\CurlFactory;
use Psr\Log\LoggerInterface;
use BluePrint3D\EbayIntegration\Model\Config\Source\Environment;

/**
 * Class EbayClient
 * Handles all HTTP communication with eBay's Sell REST APIs.
 *
 * Differences from EtsyClient worth noting: access tokens live only 2 hours (vs Etsy's
 * much longer window), so the 401-triggers-refresh path gets exercised far more often;
 * refresh uses HTTP Basic auth (app_id:cert_id) rather than a plain client_id post field;
 * and every call needs Content-Language and X-EBAY-C-MARKETPLACE-ID headers that Etsy
 * has no equivalent of.
 */
class EbayClient
{
    private const API_BASE_URL_PRODUCTION = 'https://api.ebay.com/';
    private const API_BASE_URL_SANDBOX = 'https://api.sandbox.ebay.com/';
    private const MEDIA_BASE_URL_PRODUCTION = 'https://apim.ebay.com/';
    private const MEDIA_BASE_URL_SANDBOX = 'https://apim.sandbox.ebay.com/';
    private const TOKEN_URL_PRODUCTION = 'https://api.ebay.com/identity/v1/oauth2/token';
    private const TOKEN_URL_SANDBOX = 'https://api.sandbox.ebay.com/identity/v1/oauth2/token';

    private const SCOPES = [
        'https://api.ebay.com/oauth/api_scope/sell.inventory',
        'https://api.ebay.com/oauth/api_scope/sell.account',
    ];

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
     * @var EncryptorInterface
     */
    protected $encryptor;

    /**
     * @var Json
     */
    protected $json;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @var CurlFactory
     */
    protected $curlFactory;

    /**
     * @var array Response headers of the most recent request.
     */
    private $lastResponseHeaders = [];

    /**
     * EbayClient constructor.
     *
     * @param ScopeConfigInterface $scopeConfig
     * @param WriterInterface $configWriter
     * @param TypeListInterface $cacheTypeList
     * @param EncryptorInterface $encryptor
     * @param Json $json
     * @param LoggerInterface $logger
     * @param CurlFactory $curlFactory
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        WriterInterface $configWriter,
        TypeListInterface $cacheTypeList,
        EncryptorInterface $encryptor,
        Json $json,
        LoggerInterface $logger,
        CurlFactory $curlFactory
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->configWriter = $configWriter;
        $this->cacheTypeList = $cacheTypeList;
        $this->encryptor = $encryptor;
        $this->json = $json;
        $this->logger = $logger;
        $this->curlFactory = $curlFactory;
    }

    /**
     * Send a standard REST request to eBay's Sell APIs.
     *
     * @param string $endpoint Path relative to the API base, e.g. "sell/inventory/v1/inventory_item/{sku}"
     * @param string $method
     * @param array $params
     * @param bool $isRetry
     * @param string|null $overrideToken
     * @return array
     * @throws LocalizedException
     */
    public function request($endpoint, $method = 'GET', $params = [], $isRetry = false, $overrideToken = null)
    {
        $accessToken = $overrideToken ?: $this->scopeConfig->getValue('ebay_integration/api/access_token');

        if (!$accessToken) {
            throw new LocalizedException(__('eBay API credentials missing. Please authenticate in the Admin.'));
        }

        $marketplaceId = $this->scopeConfig->getValue('ebay_integration/api/marketplace_id') ?: 'EBAY_GB';
        $url = strpos((string)$endpoint, 'https://') === 0
            ? $endpoint
            : $this->getApiBaseUrl() . ltrim($endpoint, '/');

        /** @var \Magento\Framework\HTTP\Client\Curl $curl */
        $curl = $this->curlFactory->create();
        $curl->setHeaders([
            'Authorization' => 'Bearer ' . $accessToken,
            'Content-Type' => 'application/json',
            'Content-Language' => 'en-GB',
            'X-EBAY-C-MARKETPLACE-ID' => $marketplaceId
        ]);

        if ($method === 'GET') {
            if (!empty($params)) {
                $url .= '?' . http_build_query($params);
            }
            $curl->get($url);
        } elseif ($method === 'POST') {
            $curl->post($url, $this->json->serialize($params));
        } elseif ($method === 'PUT') {
            $curl->setOption(CURLOPT_CUSTOMREQUEST, 'PUT');
            $curl->post($url, $this->json->serialize($params));
        } elseif ($method === 'DELETE') {
            $curl->setOption(CURLOPT_CUSTOMREQUEST, 'DELETE');
            $curl->get($url);
        }

        $responseBody = $curl->getBody();
        $statusCode = $curl->getStatus();
        $this->lastResponseHeaders = (array)$curl->getHeaders();

        if ($statusCode === 401 && !$isRetry) {
            $this->logger->info('eBay Access Token expired. Attempting automatic refresh...');
            $newAccessToken = $this->refreshAccessToken();
            return $this->request($endpoint, $method, $params, true, $newAccessToken);
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            $this->logger->error(
                'eBay API Error',
                ['status' => $statusCode, 'endpoint' => $url, 'response' => $responseBody]
            );
            throw new LocalizedException(__('eBay API Error (%1): %2', $statusCode, $responseBody));
        }

        return empty($responseBody) ? [] : $this->json->unserialize($responseBody);
    }

    /**
     * Upload a picture to eBay's own picture hosting (Media API) and return its eBay-hosted address.
     *
     * Listings must not mix pictures hosted by eBay with pictures hosted elsewhere, so a listing that eBay already
     * hosts is given eBay-hosted pictures only. eBay fetches the picture from $imageUrl itself.
     *
     * @param string $imageUrl Public HTTPS address of the picture.
     * @return string
     * @throws LocalizedException
     */
    public function uploadPicture(string $imageUrl): string
    {
        $base = $this->getMediaBaseUrl() . 'commerce/media/v1_beta/image/';
        $created = $this->request($base . 'create_image_from_url', 'POST', ['imageUrl' => $imageUrl]);
        if (!empty($created['imageUrl'])) {
            return (string)$created['imageUrl'];
        }

        $location = '';
        foreach ($this->lastResponseHeaders as $name => $value) {
            if (strtolower((string)$name) === 'location') {
                $location = (string)$value;
            }
        }
        $imageId = trim((string)substr($location, (int)strrpos($location, '/')), '/');
        if ($imageId === '') {
            throw new LocalizedException(__('eBay did not return an address for the uploaded picture.'));
        }

        $image = $this->request($base . rawurlencode($imageId));
        if (empty($image['imageUrl'])) {
            throw new LocalizedException(__('eBay did not return an address for the uploaded picture.'));
        }

        return (string)$image['imageUrl'];
    }

    /**
     * Automatically refresh an expired eBay OAuth access token.
     *
     * @return string
     * @throws LocalizedException
     */
    private function refreshAccessToken()
    {
        $appId = $this->scopeConfig->getValue('ebay_integration/api/app_id');
        $encryptedCertId = $this->scopeConfig->getValue('ebay_integration/api/cert_id');
        $refreshToken = $this->scopeConfig->getValue('ebay_integration/api/refresh_token');

        if (!$appId || !$encryptedCertId || !$refreshToken) {
            throw new LocalizedException(__('Cannot refresh eBay token: Missing credentials.'));
        }

        $certId = $this->encryptor->decrypt($encryptedCertId);

        $postData = http_build_query([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'scope' => implode(' ', self::SCOPES)
        ]);

        /** @var \Magento\Framework\HTTP\Client\Curl $curl */
        $curl = $this->curlFactory->create();
        $curl->setHeaders([
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Authorization' => 'Basic ' . base64_encode($appId . ':' . $certId)
        ]);

        $curl->post($this->getTokenUrl(), $postData);

        $responseBody = $curl->getBody();
        $response = $this->json->unserialize($responseBody);

        if (isset($response['error'])) {
            throw new LocalizedException(
                __('Token Refresh Error: %1', $response['error_description'] ?? $response['error'])
            );
        }

        if (!isset($response['access_token'])) {
            throw new LocalizedException(__('Failed to parse new access token from eBay.'));
        }

        $this->configWriter->save('ebay_integration/api/access_token', $response['access_token']);

        // eBay's refresh grant may or may not echo back a refresh_token - only overwrite
        // the stored one if it actually sent a new value, rather than assume either way.
        if (!empty($response['refresh_token'])) {
            $this->configWriter->save('ebay_integration/api/refresh_token', $response['refresh_token']);
        }

        $this->cacheTypeList->cleanType('config');

        return $response['access_token'];
    }

    /**
     * The Sell API base URL for whichever environment (Sandbox/Production) is configured.
     *
     * @return string
     */
    private function getApiBaseUrl(): string
    {
        $environment = $this->scopeConfig->getValue('ebay_integration/api/environment');
        return $environment === Environment::PRODUCTION ? self::API_BASE_URL_PRODUCTION : self::API_BASE_URL_SANDBOX;
    }

    /**
     * The Media API base URL (picture hosting) for the configured environment.
     *
     * @return string
     */
    private function getMediaBaseUrl(): string
    {
        $environment = $this->scopeConfig->getValue('ebay_integration/api/environment');
        return $environment === Environment::PRODUCTION
            ? self::MEDIA_BASE_URL_PRODUCTION
            : self::MEDIA_BASE_URL_SANDBOX;
    }

    /**
     * The OAuth token endpoint for whichever environment (Sandbox/Production) is configured.
     *
     * @return string
     */
    private function getTokenUrl(): string
    {
        $environment = $this->scopeConfig->getValue('ebay_integration/api/environment');
        return $environment === Environment::PRODUCTION ? self::TOKEN_URL_PRODUCTION : self::TOKEN_URL_SANDBOX;
    }
}
