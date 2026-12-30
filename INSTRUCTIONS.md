# zenX Cross Sell

Cross-sell and upsell suite for Zen Cart 2.0.0 through 2.2.3. Encapsulated plugin, no core edits.

## What it does

- **Manual links** — related, accessory, upsell and alternative links per product,
  with reciprocal linking, sort order and on/off per link
  (Catalog > zenX Cross Sell > Add Links, search by name or model).
- **Frequently bought together** — fills remaining slots from real order history
  (products bought in the same orders), with minimum-orders and lookback settings.
  Bulk Tools can preview and save these as links, top matches per product.
- **Same-category fallback** — optional per context, off by default so it never
  duplicates a template's own related-products section.
- **Product page + cart sections** — card grid with image, brand, model, price and
  Add to Cart. Attribute and call-for-price products get Choose Options / View
  Product instead, so options and calculators are never bypassed. Checkout
  display is optional and off by default.
- **Bulk tools** — frequently-bought generation with dry-run preview, legacy
  `products_xsell` import, CSV import (preview then apply) and export by model,
  copy links between products, delete auto-generated links.
- **Stats** — impressions, clicks and adds per recommended product and context.

Everything is toggleable in Catalog > zenX Cross Sell > Settings
(or Configuration > zenX Cross Sell).

## Install

Upload the `ZenxCrossSell` folder to `zc_plugins/`, then install and enable it in
Admin > Modules > Plugin Manager. The admin page appears under
Catalog > zenX Cross Sell.

## Notes

- Out-of-stock products are still recommended (quantity 0 often means
  drop-ship / ships from vendor). Turn a link off to hide a specific product.
- Uninstall removes settings and the admin page but keeps the link and stats
  tables. To purge them manually:
  `DROP TABLE zenx_cross_sell; DROP TABLE zenx_cross_sell_stats;`
  (with your DB prefix).

GPL-2.0. Original zenX code.

## Compatibility and changelog

- **v1.0.2 (2026-12-23):** Zen Cart **2.0.0 through 2.2.3**, PHP 8.0 or later (Zen Cart 2.2.x itself requires PHP 8.2+). Installer compatibility for Zen Cart 2.0.0/2.0.1 (ScriptedInstallHelpers arrived in 2.0.1 and the configuration-group signature changed in 2.1.0). No settings, data or feature changes.


## v1.0.3 (2026-12-30)

- Direct-access guards: opening a plugin PHP file by its web address now shows "Illegal Access" instead of a server error.
