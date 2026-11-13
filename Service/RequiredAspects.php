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

use BluePrint3D\EbayIntegration\Model\Config\Source\Environment;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\Serialize\Serializer\Json;
use Psr\Log\LoggerInterface;

/**
 * Class RequiredAspects
 * Looks up which item specifics eBay requires for a category, so a "specific X is missing" rejection
 * can list all of them at once instead of one per attempt.
 *
 * Uses eBay's public Taxonomy API with an application token (not the seller's token). It only ever
 * runs after eBay has already rejected a listing, and any failure here is swallowed.
 */
class RequiredAspects
{
    /**
     * @var ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * @var EncryptorInterface
     */
    protected $encryptor;

    /**
     * @var CurlFactory
     */
    protected $curlFactory;

    /**
     * @var Json
     */
    protected $json;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * RequiredAspects constructor.
     *
     * @param ScopeConfigInterface $scopeConfig
     * @param EncryptorInterface $encryptor
     * @param CurlFactory $curlFactory
     * @param Json $json
     * @param LoggerInterface $logger
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        EncryptorInterface $encryptor,
        CurlFactory $curlFactory,
        Json $json,
        LoggerInterface $logger
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->encryptor = $encryptor;
        $this->curlFactory = $curlFactory;
        $this->json = $json;
        $this->logger = $logger;
    }

    /**
     * Advice to append to an eBay error about a missing item specific.
     *
     * Lists the category's required item specifics; empty for any other error or if the lookup fails.
     *
     * @param string $errorMessage
     * @param string $categoryId
     * @return string
     */
    public function describeIfMissing(string $errorMessage, string $categoryId): string
    {
        if (!preg_match('/25002|item specific/i', $errorMessage)) {
            return '';
        }

        try {
            $required = $this->fetchRequired($categoryId);
        } catch (\Throwable $e) {
            $this->logger->info('eBay required item specifics lookup failed: ' . $e->getMessage());
            return '';
        }

        if (!$required) {
            return '';
        }

        return ' | Required item specifics for eBay category ' . $categoryId . ': ' . implode(', ', $required)
            . '. Set them as Name=Value lines under eBay Item Specifics on the Magento category.';
    }

    /**
     * Names of the required aspects in a Taxonomy getItemAspectsForCategory response.
     *
     * @param array $response
     * @return string[]
     */
    public function extractRequired(array $response): array
    {
        $names = [];
        foreach ($response['aspects'] ?? [] as $aspect) {
            if (!empty($aspect['aspectConstraint']['aspectRequired']) && !empty($aspect['localizedAspectName'])) {
                $names[] = (string)$aspect['localizedAspectName'];
            }
        }

        return $names;
    }

    /**
     * Fetch the required aspect names for a category from eBay.
     *
     * @param string $categoryId
     * @return string[]
     * @throws \Exception
     */
    protected function fetchRequired(string $categoryId): array
    {
        $base = $this->isProduction() ? 'https://api.ebay.com' : 'https://api.sandbox.ebay.com';
        $marketplace = $this->scopeConfig->getValue('ebay_integration/api/marketplace_id') ?: 'EBAY_GB';
        $token = $this->applicationToken($base);

        $tree = $this->get(
            $base . '/commerce/taxonomy/v1/get_default_category_tree_id?marketplace_id=' . rawurlencode($marketplace),
            $token
        );
        $treeId = (string)($tree['categoryTreeId'] ?? '');
        if ($treeId === '') {
            return [];
        }

        return $this->extractRequired($this->get(
            $base . '/commerce/taxonomy/v1/category_tree/' . rawurlencode($treeId)
            . '/get_item_aspects_for_category?category_id=' . rawurlencode($categoryId),
            $token
        ));
    }

    /**
     * Application (client credentials) token: the Taxonomy API does not accept the seller's token.
     *
     * @param string $base
     * @return string
     * @throws \Exception
     */
    private function applicationToken(string $base): string
    {
        $appId = (string)$this->scopeConfig->getValue('ebay_integration/api/app_id');
        $certId = $this->encryptor->decrypt((string)$this->scopeConfig->getValue('ebay_integration/api/cert_id'));

        $curl = $this->curlFactory->create();
        $curl->setHeaders([
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Authorization' => 'Basic ' . base64_encode($appId . ':' . $certId),
        ]);
        $curl->post(
            $base . '/identity/v1/oauth2/token',
            http_build_query(['grant_type' => 'client_credentials', 'scope' => 'https://api.ebay.com/oauth/api_scope'])
        );

        $response = $this->json->unserialize($curl->getBody());
        if (empty($response['access_token'])) {
            throw new \RuntimeException('no application token');
        }

        return (string)$response['access_token'];
    }

    /**
     * GET a Taxonomy API URL and decode the JSON.
     *
     * @param string $url
     * @param string $token
     * @return array
     */
    private function get(string $url, string $token): array
    {
        $curl = $this->curlFactory->create();
        $curl->setHeaders(['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json']);
        $curl->get($url);

        return (array)$this->json->unserialize($curl->getBody());
    }

    /**
     * Whether the Production environment is configured.
     *
     * @return bool
     */
    private function isProduction(): bool
    {
        return $this->scopeConfig->getValue('ebay_integration/api/environment') === Environment::PRODUCTION;
    }
}
