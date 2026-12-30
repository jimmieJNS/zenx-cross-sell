<?php
return [
    'pluginVersion' => 'v1.0.3',
    'pluginName' => 'zenX Cross Sell',
    'pluginDescription' => 'Cross-sell and upsell suite for Zen Cart: manual related/accessory/upsell/alternative links with reciprocal linking, frequently-bought-together recommendations from real order history, optional same-category fallback, product-page and cart sections with add-to-cart cards (attribute and call-for-price products get Choose Options instead), bulk generation of frequently-bought links with preview, legacy products_xsell import, CSV import/export by model, and impression/click/add stats. Encapsulated, no core edits, everything toggleable.',
    'pluginAuthor' => 'zenX',
    'pluginId' => 0,
    'zcVersions' => ['v200', 'v201', 'v210', 'v221', 'v222', 'v223'],
    'changelog' => 'v1.0.3 2026-12-30: direct-access guards on plugin PHP files (typing a plugin file URL now shows Illegal Access instead of a server error). v1.0.2 2026-12-23: Zen Cart 2.0.0-2.2.3 compatibility (PHP 8.0 or later; Zen Cart 2.2.x itself requires PHP 8.2+). Installer no longer requires the ScriptedInstallHelpers added in 2.0.1 / changed in 2.1.0, and executeUpgrade signature matches the 2.0.x parent class. No settings, data or feature changes. v1.0.1 2026-12-21: Settings tab cleaned up into sections (layout only). v1.0.0 2026-12-20: initial release.',
    'github_repo' => '',
    'pluginGroups' => [],
    'removesOldVersions' => true,
];
