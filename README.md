# BluePrint3D – eBay Integration for Magento 2 🏷️

![Magento 2.4.x](https://img.shields.io/badge/Magento-2.4.x-orange.svg)
![PHP 8.1–8.5](https://img.shields.io/badge/PHP-8.1--8.5-blue.svg)
![eBay Sell Inventory API](https://img.shields.io/badge/eBay-Sell%20Inventory%20API-brightgreen.svg)
![Licence](https://img.shields.io/badge/Licence-Commercial_EULA-lightgrey.svg)

Lists your Magento products on eBay and keeps them up to date each time you save a product, talking to eBay directly through the Sell Inventory API. No spreadsheets or file uploads in between.

---

## 🛑 The Problem
Keeping eBay listings in step with Magento usually means bulk CSV uploads, a paid middleware subscription, or retyping titles, prices and photos in Seller Hub every time something changes.

## 🛠️ The Solution
Save a product in Magento and the module creates or updates its eBay listing: title, description, price, quantity, pictures, item specifics and product options. It can also take over a listing you already have, keeping its item number and history while Magento becomes the place you edit it.

## ✨ Features
- **Real-time or background sync:** sync on save, or queue it for the next cron run to keep saves fast on large catalogues.
- **Business policies and locations:** pulls your Payment, Fulfillment and Return policies and inventory locations from eBay, and can create a location for you.
- **Category mapping:** an eBay category ID and item specifics per Magento category, with a default brand and default item specifics.
- **Pictures and stock:** up to 24 gallery pictures in position order, and quantity from Magento stock.
- **Personalisation:** custom options are summarised as personalisation text, with a store-wide or per-product note at the top of the description.
- **Take over existing listings:** paste the eBay item number to adopt a listing instead of creating a duplicate.
- **Clear results:** every sync records when it ran and either OK or what to fix.
- **Safeguards:** *Strict* mode stops and tells you why; *Lenient* mode leaves out options eBay can't take and logs a warning.
- **Live listings are protected:** a change that would end a listing is stopped before anything is sent, and a sync only reports success when eBay shows the listing as live.
- **Per-product postage policy:** give a slower item its own eBay postage policy (and dispatch time) from the product page.

## 🚀 Free vs Pro
This free edition syncs up to **20 products**. [eBay Integration Pro](https://www.blueprint3d.dev/modules/ebay-integration-pro) adds unlimited products, eBay variations and price markup rules.

## 📋 Requirements
- An eBay seller account with **Business Policies** on, and at least one Payment, Fulfillment and Return policy.
- A free [eBay Developers Program](https://developer.ebay.com) account for the API keys.
- Magento admin on **HTTPS** (eBay only redirects back to HTTPS).
- Cron running, if you use background sync.

---

## 📦 Installation

```bash
composer require blueprint3d/module-ebay-integration
bin/magento module:enable BluePrint3D_EbayIntegration
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:flush
```

## ⚙️ Configuration
1. Create a Production keyset at developer.ebay.com, deal with the account-deletion notice requirement, and create a redirect (RuName) whose accepted URL is `https://YOUR-STORE/YOUR-ADMIN-PATH/blueprint3d_ebay/auth/callback/`.
2. Go to **Stores > Configuration > BluePrint3D > eBay Integration**, enter the environment, App ID, Cert ID, RuName and Marketplace ID (e.g. `EBAY_GB`), save, then click **Connect to eBay**.
3. Under **Listing Defaults**, click **Sync Policies and Locations from eBay**, pick your three policies and a location, and set a default brand.
4. Map categories under **Catalog > Categories > BluePrint3D eBay Integration**.
5. On a product, set **Sync to eBay** to *Yes* and save.

## 💡 Good to Know
- Listings are updated when you save in Magento. eBay orders and stock changes are not brought back into Magento.
- The module never ends or deletes an eBay listing. End listings in Seller Hub.
- Built and tested on the UK site (`EBAY_GB`). Other eBay sites use the same API but haven't been tested by us.

---

## 📖 Documentation
Full setup guide, including the eBay developer account steps: [`eBay Integration Setup Guide.pdf`](eBay%20Integration%20Setup%20Guide.pdf).

## 📜 Licence & Support
**Copyright © 2026 BluePrint3D Ltd. All rights reserved.**

The free edition is licensed under the BluePrint3D Commercial EULA: free to use, but resale, redistribution, sublicensing or public hosting of this source code is prohibited. Full terms in [`LICENSE.txt`](LICENSE.txt).

- **Website:** [blueprint3d.dev](https://www.blueprint3d.dev)
- **Support:** [support@blueprint3d.dev](mailto:support@blueprint3d.dev)
- **Company:** BluePrint3D Ltd, Company No. 13473806
