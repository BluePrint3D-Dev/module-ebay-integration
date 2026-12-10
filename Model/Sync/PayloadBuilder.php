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
namespace BluePrint3D\EbayIntegration\Model\Sync;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Media\Config as MediaConfig;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

/**
 * Class PayloadBuilder
 * Constructs the Inventory Item and Offer payloads required by eBay's Sell Inventory API.
 *
 * Two structural differences from Etsy worth noting: eBay's listingDescription accepts
 * HTML directly (Etsy requires stripped plain text), and eBay wants absolute image URLs
 * on the inventory item rather than a separate upload-then-attach step.
 */
class PayloadBuilder
{
    /**
     * eBay's fixed title length limit (80 characters, vs Etsy's 140).
     */
    private const TITLE_MAX_LENGTH = 80;

    /**
     * eBay's inventory item description is limited to 4000 characters (the offer's
     * listingDescription, which buyers see, allows far more). eBay measured a text cut at exactly
     * 4000 characters as too long (emoji and line breaks count for more), so keep a safety margin.
     */
    private const ITEM_DESCRIPTION_MAX_LENGTH = 3500;

    /**
     * The same limit counted in UTF-8 bytes.
     */
    private const ITEM_DESCRIPTION_MAX_BYTES = 3800;

    /**
     * eBay limits every item specific value to 65 characters.
     */
    private const ASPECT_VALUE_MAX_LENGTH = 65;

    /**
     * eBay accepts at most 24 image URLs per inventory item.
     */
    private const MAX_IMAGES = 24;

    /**
     * Currency per marketplace ID - covers the marketplaces BluePrint3D actually sells
     * into; extend this map before enabling a marketplace not listed here.
     */
    private const MARKETPLACE_CURRENCIES = [
        'EBAY_GB' => 'GBP',
        'EBAY_US' => 'USD',
        'EBAY_DE' => 'EUR',
        'EBAY_FR' => 'EUR',
        'EBAY_IT' => 'EUR',
        'EBAY_ES' => 'EUR',
        'EBAY_AU' => 'AUD',
        'EBAY_CA' => 'CAD',
    ];

    /**
     * @var StockRegistryInterface
     */
    protected $stockRegistry;

    /**
     * @var CategoryRepositoryInterface
     */
    protected $categoryRepository;

    /**
     * @var ScopeConfigInterface
     */
    protected $scopeConfig;

    /**
     * @var MediaConfig
     */
    protected $mediaConfig;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @var DescriptionSanitizer
     */
    protected $descriptionSanitizer;

    /**
     * @var ItemSpecifics
     */
    protected $itemSpecifics;

    /**
     * PayloadBuilder constructor.
     *
     * @param StockRegistryInterface $stockRegistry
     * @param CategoryRepositoryInterface $categoryRepository
     * @param ScopeConfigInterface $scopeConfig
     * @param MediaConfig $mediaConfig
     * @param LoggerInterface $logger
     * @param DescriptionSanitizer $descriptionSanitizer
     * @param ItemSpecifics $itemSpecifics
     */
    public function __construct(
        StockRegistryInterface $stockRegistry,
        CategoryRepositoryInterface $categoryRepository,
        ScopeConfigInterface $scopeConfig,
        MediaConfig $mediaConfig,
        LoggerInterface $logger,
        DescriptionSanitizer $descriptionSanitizer,
        ItemSpecifics $itemSpecifics
    ) {
        $this->stockRegistry = $stockRegistry;
        $this->categoryRepository = $categoryRepository;
        $this->scopeConfig = $scopeConfig;
        $this->mediaConfig = $mediaConfig;
        $this->logger = $logger;
        $this->descriptionSanitizer = $descriptionSanitizer;
        $this->itemSpecifics = $itemSpecifics;
    }

    /**
     * Assemble the Inventory Item payload (PUT /sell/inventory/v1/inventory_item/{sku}).
     *
     * This call is a full upsert - no create-vs-update branching needed, unlike Etsy.
     *
     * @param Product $product
     * @param string|null $personalizationInstructions
     * @return array
     */
    public function buildInventoryItem(Product $product, ?string $personalizationInstructions): array
    {
        $qty = max(0, (int)$this->stockRegistry->getStockItem($product->getId())->getQty());

        $productSection = [
            'title' => $this->buildTitle((string)$product->getName()),
            'description' => $this->formatItemDescription($product),
            'imageUrls' => $this->getImageUrls($product),
        ];

        $brand = $this->getBrand($product);
        if ($brand !== null) {
            $productSection['brand'] = $brand;
        }

        $aspects = $this->getItemSpecifics($product);

        // Some categories (Men's Wallets, for one) reject a listing with error "BrandMPN" unless the
        // brand and part number arrive together as product fields, not only as item specifics.
        $mpn = trim((string)($aspects['MPN'][0] ?? ''));
        $pairedBrand = $brand ?? trim((string)($aspects['Brand'][0] ?? ''));
        if ($mpn !== '' && $pairedBrand !== '') {
            $productSection['brand'] = mb_substr($pairedBrand, 0, self::ASPECT_VALUE_MAX_LENGTH);
            $productSection['mpn'] = mb_substr($mpn, 0, self::ASPECT_VALUE_MAX_LENGTH);
        }

        if ($brand !== null && !isset($aspects['Brand'])) {
            // Also sent as a specific, so it replaces a Brand an adopted listing already carries.
            $aspects['Brand'] = [$brand];
        }
        // A custom item specific must fit eBay's 65-character limit; a longer summary of the product's
        // options is left off rather than rejected (or cut into nonsense).
        if ($personalizationInstructions !== null && $personalizationInstructions !== ''
            && mb_strlen($personalizationInstructions) <= self::ASPECT_VALUE_MAX_LENGTH
        ) {
            $aspects['Personalization Instructions'] = [$personalizationInstructions];
        }
        if ($aspects) {
            $productSection['aspects'] = $aspects;
        }

        return [
            'condition' => $product->getData('ebay_condition') ?: 'NEW',
            'product' => $productSection,
            'availability' => [
                'shipToLocationAvailability' => ['quantity' => $qty]
            ]
        ];
    }

    /**
     * Shorten a product name to eBay's title limit without cutting a word in half.
     *
     * Prefers to stop at a natural break (" - ", " | " or a comma) when that keeps at least half of
     * the allowed length, otherwise at the last space.
     *
     * @param string $name
     * @return string
     */
    public function buildTitle(string $name): string
    {
        $title = trim((string)preg_replace('/\s+/u', ' ', strip_tags($name)));
        if (mb_strlen($title) <= self::TITLE_MAX_LENGTH) {
            return $title;
        }

        $head = mb_substr($title, 0, self::TITLE_MAX_LENGTH);
        $rest = mb_substr($title, self::TITLE_MAX_LENGTH, 1);
        $minimum = (int)(self::TITLE_MAX_LENGTH / 2);

        // The cut already falls on a word boundary.
        if ($rest === ' ') {
            return rtrim($head, " \t-–—|,:;(");
        }

        $cut = 0;
        foreach ([' – ', ' — ', ' - ', ' | ', ', '] as $separator) {
            $position = mb_strrpos($head, $separator);
            if ($position !== false && $position > $cut) {
                $cut = $position;
            }
        }
        if ($cut < $minimum) {
            $cut = (int)mb_strrpos($head, ' ');
        }

        return rtrim($cut > 0 ? mb_substr($head, 0, $cut) : $head, " \t-–—|,:;(");
    }

    /**
     * Assemble the Offer payload (POST/PUT /sell/inventory/v1/offer[/{offerId}]).
     *
     * @param Product $product
     * @param string $categoryId
     * @return array
     * @throws LocalizedException
     */
    public function buildOffer(Product $product, string $categoryId): array
    {
        $marketplaceId = $this->scopeConfig->getValue('ebay_integration/api/marketplace_id') ?: 'EBAY_GB';
        $qty = max(0, (int)$this->stockRegistry->getStockItem($product->getId())->getQty());

        $paymentPolicyId = $this->scopeConfig->getValue('ebay_integration/listing_defaults/payment_policy_id');
        $fulfillmentPolicyId = $this->getFulfillmentPolicyId($product);
        $returnPolicyId = $this->scopeConfig->getValue('ebay_integration/listing_defaults/return_policy_id');
        $merchantLocationKey = $this->scopeConfig->getValue('ebay_integration/listing_defaults/merchant_location_key');

        $missing = [];
        foreach ([
            'Payment policy' => $paymentPolicyId,
            'Fulfillment (shipping) policy' => $fulfillmentPolicyId,
            'Return policy' => $returnPolicyId,
            'Inventory Location' => $merchantLocationKey,
        ] as $name => $value) {
            if (!$value) {
                $missing[] = $name;
            }
        }
        if ($missing) {
            throw new LocalizedException(
                __(
                    'Setup is not finished. Still to choose under eBay Integration > Listing Defaults: %1 '
                    . '(run "Sync from eBay" first if the list is empty).',
                    implode(', ', $missing)
                )
            );
        }

        return [
            'sku' => (string)$product->getSku(),
            'marketplaceId' => $marketplaceId,
            'format' => 'FIXED_PRICE',
            'availableQuantity' => $qty,
            'categoryId' => $categoryId,
            'listingDescription' => $this->formatDescription($product),
            'listingPolicies' => [
                'paymentPolicyId' => $paymentPolicyId,
                'fulfillmentPolicyId' => $fulfillmentPolicyId,
                'returnPolicyId' => $returnPolicyId,
            ],
            'merchantLocationKey' => $merchantLocationKey,
            'pricingSummary' => [
                'price' => [
                    'value' => number_format($this->getCalculatedPrice($product), 2, '.', ''),
                    'currency' => self::MARKETPLACE_CURRENCIES[$marketplaceId] ?? 'GBP',
                ]
            ]
        ];
    }

    /**
     * The product's own postage policy when one is chosen, otherwise the store default.
     *
     * @param Product $product
     * @return string|null
     */
    private function getFulfillmentPolicyId(Product $product): ?string
    {
        $override = trim((string)$product->getData('ebay_fulfillment_policy_id'));
        if ($override !== '') {
            return $override;
        }

        return $this->scopeConfig->getValue('ebay_integration/listing_defaults/fulfillment_policy_id');
    }

    /**
     * Calculates base product price.
     *
     * PUBLIC method so the Pro plugin (ApplyPriceRulePlugin) can intercept and apply markups.
     *
     * @param Product $product
     * @return float
     */
    public function getCalculatedPrice(Product $product): float
    {
        $price = $product->getFinalPrice() ?: $product->getPrice();
        return (float)$price;
    }

    /**
     * Brand for the eBay "Brand" item specific, which most categories require.
     *
     * Uses the product's own brand/manufacturer attribute, then the configured default.
     *
     * @param Product $product
     * @return string|null
     */
    public function getBrand(Product $product): ?string
    {
        foreach (['brand', 'manufacturer'] as $code) {
            $value = $product->getData($code);
            if (is_string($value) && trim($value) !== '') {
                return mb_substr(trim($value), 0, 65);
            }
        }

        $default = trim((string)$this->scopeConfig->getValue('ebay_integration/listing_defaults/default_brand'));

        return $default !== '' ? mb_substr($default, 0, 65) : null;
    }

    /**
     * Extracts the mapped eBay leaf Category ID from the product's categories.
     *
     * @param Product $product
     * @return string|null
     */
    public function getEbayCategoryId(Product $product): ?string
    {
        $category = $this->getMappedCategory($product);

        return $category ? trim((string)$category->getData('ebay_category_id')) : null;
    }

    /**
     * Item specifics for a product: the store-wide defaults, overridden by its mapped category's own.
     *
     * A listing missing any specific its category requires is rejected by eBay (Type for Cake
     * Toppers, for example), and the required ones differ per category, so they are set on it.
     *
     * @param Product $product
     * @return array Name => [values]
     */
    public function getItemSpecifics(Product $product): array
    {
        $aspects = $this->itemSpecifics->parse(
            (string)$this->scopeConfig->getValue('ebay_integration/listing_defaults/default_item_specifics')
        );

        $category = $this->getMappedCategory($product);
        if ($category) {
            $aspects = $this->itemSpecifics->parse((string)$category->getData('ebay_item_specifics')) + $aspects;
        }

        return $aspects;
    }

    /**
     * The first of the product's categories that has an eBay category ID.
     *
     * @param Product $product
     * @return \Magento\Catalog\Api\Data\CategoryInterface|null
     */
    private function getMappedCategory(Product $product)
    {
        foreach ($product->getCategoryIds() as $categoryId) {
            $category = $this->categoryRepository->get($categoryId);
            if (trim((string)$category->getData('ebay_category_id')) !== '') {
                return $category;
            }
        }

        return null;
    }

    /**
     * Sanitise the product description for eBay's listingDescription.
     *
     * Because eBay accepts HTML directly, the description is sanitised
     * (no scripts, iframes, forms or links, no Magento directives) rather than converted
     * to plain text the way Etsy's formatDescription() does.
     *
     * @param Product $product
     * @return string
     */
    private function formatDescription(Product $product): string
    {
        $desc = (string)($product->getDescription() ?: $product->getName());

        return $this->descriptionSanitizer->sanitize($this->withPersonalisationNote($product, $desc));
    }

    /**
     * The full note for the top of the description.
     *
     * Adds a request for any choice the listing cannot offer as a variation (see ProductSync).
     *
     * @param Product $product
     * @return string Empty when there is nothing to say.
     */
    public function getPersonalisationNote(Product $product): string
    {
        $note = $this->getBaseNote($product);
        $choices = trim((string)$product->getData('ebay_choices_to_ask_for'));
        if ($choices === '') {
            return $note;
        }

        return trim($note . "\n" . 'Please also tell us your choice of: ' . $choices);
    }

    /**
     * The note telling buyers what to type in eBay's personalisation box.
     *
     * The product's own note wins. Otherwise the store default applies to personalisable products,
     * those whose item specifics say Personalise = Yes.
     *
     * @param Product $product
     * @return string Empty when there is no note.
     */
    private function getBaseNote(Product $product): string
    {
        $note = trim((string)$product->getData('ebay_personalisation_note'));
        if ($note !== '') {
            return $note;
        }

        foreach ($this->getItemSpecifics($product) as $name => $values) {
            $value = (string)(((array)$values)[0] ?? '');
            if (preg_match('/^personali[sz]e$/i', (string)$name) && strcasecmp(trim($value), 'yes') === 0) {
                return trim((string)$this->scopeConfig->getValue(
                    'ebay_integration/sync_settings/default_personalisation_note'
                ));
            }
        }

        return '';
    }

    /**
     * Put the personalisation note, as its own paragraph, in front of a description.
     *
     * @param Product $product
     * @param string $description
     * @return string
     */
    private function withPersonalisationNote(Product $product, string $description): string
    {
        $note = $this->getPersonalisationNote($product);
        if ($note === '') {
            return $description;
        }

        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- plain escaping; no Escaper is injected here
        $safe = nl2br(htmlspecialchars($note, ENT_QUOTES, 'UTF-8'), false);

        return '<p><strong>Personalisation:</strong> ' . $safe . '</p>' . $description;
    }

    /**
     * Plain-text description for the inventory item, within eBay's 4000-character limit.
     *
     * @param Product $product
     * @return string
     */
    private function formatItemDescription(Product $product): string
    {
        $text = $this->descriptionSanitizer->toPlainText(
            $this->withPersonalisationNote($product, (string)($product->getDescription() ?: $product->getName())),
            self::ITEM_DESCRIPTION_MAX_LENGTH,
            self::ITEM_DESCRIPTION_MAX_BYTES
        );

        return $text !== '' ? $text : $this->buildTitle((string)$product->getName());
    }

    /**
     * Absolute image URLs for the product's gallery, in position order.
     *
     * Capped at eBay's per-item limit.
     *
     * @param Product $product
     * @return string[]
     */
    private function getImageUrls(Product $product): array
    {
        $galleryImages = $product->getMediaGalleryImages();
        if (!$galleryImages || $galleryImages->getSize() === 0) {
            return [];
        }

        $imagesArray = $galleryImages->getItems();
        usort($imagesArray, function ($a, $b) {
            return (int)$a->getPosition() <=> (int)$b->getPosition();
        });

        $urls = [];
        foreach ($imagesArray as $image) {
            if (count($urls) >= self::MAX_IMAGES) {
                break;
            }
            $file = $image->getFile();
            if ($file) {
                $urls[] = $this->mediaConfig->getMediaUrl($file);
            }
        }

        return $urls;
    }
}
