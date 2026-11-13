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
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Class AccountSync
 * Fetches the seller's eBay business policies (payment/fulfillment/return) and inventory
 * locations, and caches each as a small JSON option list for the config dropdowns to read.
 *
 * These lists are only ever a handful of items per seller, so a config cache is enough -
 * unlike Etsy's category taxonomy (thousands of nodes), this doesn't need its own DB table.
 */
class AccountSync
{
    /**
     * Policy endpoints to sync: config cache suffix => [API endpoint, response array key, id field].
     */
    private const POLICY_TYPES = [
        'payment_policy' => ['sell/account/v1/payment_policy', 'paymentPolicies', 'paymentPolicyId'],
        'fulfillment_policy' => ['sell/account/v1/fulfillment_policy', 'fulfillmentPolicies', 'fulfillmentPolicyId'],
        'return_policy' => ['sell/account/v1/return_policy', 'returnPolicies', 'returnPolicyId'],
    ];

    /**
     * @var EbayClient
     */
    protected $ebayClient;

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
     * @var Json
     */
    protected $json;

    /**
     * AccountSync constructor.
     *
     * @param EbayClient $ebayClient
     * @param ScopeConfigInterface $scopeConfig
     * @param WriterInterface $configWriter
     * @param TypeListInterface $cacheTypeList
     * @param Json $json
     */
    public function __construct(
        EbayClient $ebayClient,
        ScopeConfigInterface $scopeConfig,
        WriterInterface $configWriter,
        TypeListInterface $cacheTypeList,
        Json $json
    ) {
        $this->ebayClient = $ebayClient;
        $this->scopeConfig = $scopeConfig;
        $this->configWriter = $configWriter;
        $this->cacheTypeList = $cacheTypeList;
        $this->json = $json;
    }

    /**
     * Fetch and cache all four option lists. Each is synced independently - one failing
     * (e.g. a transient eBay API error) must not prevent the other three from saving, and
     * the config cache must always be flushed so whatever did succeed is visible.
     *
     * @return int Total number of options cached across all four lists
     * @throws LocalizedException If one or more of the four syncs failed
     */
    public function execute(): int
    {
        $marketplaceId = $this->scopeConfig->getValue('ebay_integration/api/marketplace_id') ?: 'EBAY_GB';
        $total = 0;
        $errors = [];

        foreach (self::POLICY_TYPES as $cacheSuffix => [$endpoint, $resultKey, $idField]) {
            try {
                $total += $this->syncPolicyList($cacheSuffix, $endpoint, $resultKey, $idField, $marketplaceId);
            } catch (\Exception $e) {
                $errors[] = ucfirst(str_replace('_', ' ', $cacheSuffix)) . ': ' . $e->getMessage();
            }
        }

        try {
            $total += $this->syncLocations();
        } catch (\Exception $e) {
            $errors[] = 'Inventory locations: ' . $e->getMessage();
        }

        $this->cacheTypeList->cleanType('config');

        if ($errors) {
            throw new LocalizedException(
                __(
                    "Synced %1 option(s) successfully, but %2 of 4 failed:\n%3",
                    $total,
                    count($errors),
                    implode("\n", $errors)
                )
            );
        }

        return $total;
    }

    /**
     * Fetch one policy list and cache it as a [{value, label}, ...] JSON option array.
     *
     * @param string $cacheSuffix
     * @param string $endpoint
     * @param string $resultKey
     * @param string $idField
     * @param string $marketplaceId
     * @return int
     * @throws LocalizedException
     */
    private function syncPolicyList(
        string $cacheSuffix,
        string $endpoint,
        string $resultKey,
        string $idField,
        string $marketplaceId
    ): int {
        $response = $this->ebayClient->request($endpoint, 'GET', ['marketplace_id' => $marketplaceId]);
        $items = $response[$resultKey] ?? [];

        $options = [];
        foreach ($items as $item) {
            if (!empty($item[$idField]) && !empty($item['name'])) {
                $options[] = ['value' => $item[$idField], 'label' => $item['name']];
            }
        }

        $this->configWriter->save(
            'ebay_integration/listing_defaults/' . $cacheSuffix . '_cache',
            $this->json->serialize($options)
        );

        return count($options);
    }

    /**
     * Fetch inventory locations and cache them as a [{value, label}, ...] JSON option array.
     *
     * @return int
     * @throws LocalizedException
     */
    private function syncLocations(): int
    {
        $response = $this->ebayClient->request('sell/inventory/v1/location', 'GET');
        $items = $response['locations'] ?? [];

        $options = [];
        foreach ($items as $item) {
            if (!empty($item['merchantLocationKey'])) {
                // eBay does not require a name on a location, so fall back to its key.
                $label = !empty($item['name']) ? $item['name'] : $item['merchantLocationKey'];
                $options[] = ['value' => $item['merchantLocationKey'], 'label' => $label];
            }
        }

        $this->configWriter->save(
            'ebay_integration/listing_defaults/inventory_location_cache',
            $this->json->serialize($options)
        );

        return count($options);
    }
}
