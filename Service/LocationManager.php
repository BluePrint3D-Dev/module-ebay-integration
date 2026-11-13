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

use Magento\Framework\Exception\LocalizedException;

/**
 * Class LocationManager
 * Creates an eBay inventory location - eBay will not publish an offer without one, and a
 * new seller account has none. Addresses are validated here so mistakes are explained in
 * plain words before anything is sent to eBay.
 */
class LocationManager
{
    /**
     * @var EbayClient
     */
    protected $ebayClient;

    /**
     * LocationManager constructor.
     *
     * @param EbayClient $ebayClient
     */
    public function __construct(EbayClient $ebayClient)
    {
        $this->ebayClient = $ebayClient;
    }

    /**
     * Validate the address and create the location on eBay.
     *
     * @param array $data Keys: key, name, address_line1, address_line2, city, state, postcode, country
     * @return string The merchantLocationKey that was created.
     * @throws LocalizedException
     */
    public function create(array $data): string
    {
        $clean = $this->validate($data);

        $this->ebayClient->request(
            'sell/inventory/v1/location/' . rawurlencode($clean['key']),
            'POST',
            $this->buildPayload($clean)
        );

        return $clean['key'];
    }

    /**
     * Check and tidy the submitted fields.
     *
     * @param array $data
     * @return array
     * @throws LocalizedException
     */
    public function validate(array $data): array
    {
        $clean = [];
        foreach (['key', 'name', 'address_line1', 'address_line2', 'city', 'state', 'postcode', 'country'] as $field) {
            $clean[$field] = trim((string)($data[$field] ?? ''));
        }
        $clean['country'] = strtoupper($clean['country']);

        if (!preg_match('/^[A-Za-z0-9_-]{1,36}$/', $clean['key'])) {
            throw new LocalizedException(
                __('The location key must be 1-36 characters: letters, numbers, hyphens or underscores.')
            );
        }
        if ($clean['name'] === '' || mb_strlen($clean['name']) > 1000) {
            throw new LocalizedException(__('Please give the location a name.'));
        }
        if (!preg_match('/^[A-Z]{2}$/', $clean['country'])) {
            throw new LocalizedException(__('Country must be a 2-letter code, for example GB.'));
        }
        if ($clean['postcode'] === '' || mb_strlen($clean['postcode']) > 16) {
            throw new LocalizedException(__('Please enter the postcode (16 characters at most).'));
        }
        if ($clean['city'] === '') {
            throw new LocalizedException(__('Please enter the town or city.'));
        }
        foreach (['address_line1', 'address_line2', 'city', 'state'] as $field) {
            if (mb_strlen($clean[$field]) > 128) {
                throw new LocalizedException(__('Address fields must be 128 characters or fewer.'));
            }
        }

        return $clean;
    }

    /**
     * Build eBay's createInventoryLocation request body.
     *
     * @param array $clean
     * @return array
     */
    public function buildPayload(array $clean): array
    {
        $address = array_filter([
            'addressLine1' => $clean['address_line1'],
            'addressLine2' => $clean['address_line2'],
            'city' => $clean['city'],
            'stateOrProvince' => $clean['state'],
            'postalCode' => $clean['postcode'],
            'country' => $clean['country'],
        ], static fn ($value) => $value !== '');

        return [
            'name' => $clean['name'],
            'merchantLocationStatus' => 'ENABLED',
            'locationTypes' => ['WAREHOUSE'],
            'location' => ['address' => $address],
        ];
    }
}
