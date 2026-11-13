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
namespace BluePrint3D\EbayIntegration\Model\Config\Source;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Data\OptionSourceInterface;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Class AbstractCachedOptionSource
 * Base for config dropdowns backed by a small JSON option list cached via AccountSync's
 * "Sync from eBay" button - payment/fulfillment/return policies and inventory locations
 * are all a handful of items per seller, so a config-cached list is proportionate here
 * (unlike Etsy's category taxonomy, which is thousands of nodes and needs its own table).
 */
abstract class AbstractCachedOptionSource implements OptionSourceInterface
{
    /**
     * @var ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * @var Json
     */
    protected $json;

    /**
     * AbstractCachedOptionSource constructor.
     *
     * @param ScopeConfigInterface $scopeConfig
     * @param Json $json
     */
    public function __construct(ScopeConfigInterface $scopeConfig, Json $json)
    {
        $this->scopeConfig = $scopeConfig;
        $this->json = $json;
    }

    /**
     * The config path AccountSync caches this option list's JSON under.
     *
     * @return string
     */
    abstract protected function getConfigPath(): string;

    /**
     * The "please select" placeholder shown before anything is synced/chosen.
     *
     * @return \Magento\Framework\Phrase
     */
    abstract protected function getPlaceholderLabel();

    /**
     * Retrieve cached options for this dropdown, with a leading placeholder.
     *
     * @return array
     */
    public function toOptionArray()
    {
        $options = [['value' => '', 'label' => $this->getPlaceholderLabel()]];

        $cached = $this->scopeConfig->getValue($this->getConfigPath());

        if ($cached) {
            try {
                $decoded = $this->json->unserialize($cached);
                foreach ($decoded as $item) {
                    $options[] = $item;
                }
            } catch (\Exception $e) {
                // Stale/corrupt cache: fall back to just the placeholder rather than error.
                $options = [['value' => '', 'label' => $this->getPlaceholderLabel()]];
            }
        }

        return $options;
    }
}
