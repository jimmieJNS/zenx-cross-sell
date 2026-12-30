<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
use Zencart\PluginSupport\ScriptedInstaller as ScriptedInstallBase;

/**
 * zenX Cross Sell installer (v1.0.2).
 * Creates link + stats tables, Configuration > zenX Cross Sell settings,
 * and the Catalog > zenX Cross Sell admin page.
 * Uninstall deregisters the page and removes settings; link and stats
 * tables are retained so merchandising work is never destroyed.
 */
class ScriptedInstaller extends ScriptedInstallBase
{

    /** ScriptedInstallHelpers (addConfigurationKey/deleteConfigurationKeys)
     *  arrived in Zen Cart 2.0.1; on 2.0.0 do the same work directly. */
    private function zenxAddConfigurationKey(string $key, array $properties): void
    {
        if (method_exists($this, 'addConfigurationKey')) {
            $this->addConfigurationKey($key, $properties);
            return;
        }
        global $db;
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION
            : (defined('DB_PREFIX') ? (string)DB_PREFIX : '') . 'configuration';
        $exists = $db->Execute("SELECT configuration_id FROM " . $configTable
            . " WHERE configuration_key = '" . $db->prepare_input($key) . "' LIMIT 1");
        if (!$exists->EOF) return;
        $data = ['configuration_key' => $key, 'date_added' => 'now()'];
        foreach (['configuration_title', 'configuration_value', 'configuration_description',
                  'configuration_group_id', 'sort_order', 'use_function', 'set_function',
                  'val_function'] as $field) {
            if (isset($properties[$field])) $data[$field] = $properties[$field];
        }
        zen_db_perform($configTable, $data);
    }

    /** addConfigurationGroup() arrived in Zen Cart 2.0.1 with a
     *  (string $title, array $properties) signature; the array-only form
     *  arrived in 2.1.0. On 2.0.0 insert directly (existing group with
     *  the same title is reused, matching 2.1+ behaviour). */
    private function zenxAddConfigurationGroup(array $properties): int
    {
        if (method_exists($this, 'addConfigurationGroup')) {
            $params = (new ReflectionMethod($this, 'addConfigurationGroup'))->getParameters();
            $type = !empty($params) ? $params[0]->getType() : null;
            if ($type instanceof ReflectionNamedType && $type->getName() === 'string') {
                // Zen Cart 2.0.1's addConfigurationGroup() fatals in its
                // sort_order fix-up when no sort_order is supplied, so
                // pass a placeholder and then set sort_order to the new
                // group id, matching 2.1+ behaviour.
                $placeholder = empty($properties['sort_order']);
                if ($placeholder) $properties['sort_order'] = 9999;
                $groupId = (int)$this->addConfigurationGroup(
                    (string)($properties['configuration_group_title'] ?? ''), $properties);
                if ($placeholder && $groupId > 0) {
                    global $db;
                    $groupTable = defined('TABLE_CONFIGURATION_GROUP') ? TABLE_CONFIGURATION_GROUP
                        : (defined('DB_PREFIX') ? (string)DB_PREFIX : '') . 'configuration_group';
                    $db->Execute("UPDATE " . $groupTable . " SET sort_order = " . $groupId
                        . " WHERE configuration_group_id = " . $groupId);
                }
                return $groupId;
            }
            return (int)$this->addConfigurationGroup($properties);
        }
        global $db;
        $groupTable = defined('TABLE_CONFIGURATION_GROUP') ? TABLE_CONFIGURATION_GROUP
            : (defined('DB_PREFIX') ? (string)DB_PREFIX : '') . 'configuration_group';
        $title = (string)($properties['configuration_group_title'] ?? '');
        $exists = $db->Execute("SELECT configuration_group_id FROM " . $groupTable
            . " WHERE configuration_group_title = '" . $db->prepare_input($title) . "' LIMIT 1");
        if (!$exists->EOF) return (int)$exists->fields['configuration_group_id'];
        $data = [];
        foreach (['configuration_group_title', 'configuration_group_description',
                  'sort_order', 'visible'] as $field) {
            if (isset($properties[$field])) $data[$field] = $properties[$field];
        }
        zen_db_perform($groupTable, $data);
        $insertId = (int)$db->insert_ID();
        if (empty($data['sort_order']) && $insertId > 0) {
            $db->Execute("UPDATE " . $groupTable . " SET sort_order = " . $insertId
                . " WHERE configuration_group_id = " . $insertId);
        }
        return $insertId;
    }
    private function createTables(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $p . "zenx_cross_sell (
            cross_sell_id int(11) NOT NULL AUTO_INCREMENT,
            products_id int(11) NOT NULL DEFAULT 0,
            related_id int(11) NOT NULL DEFAULT 0,
            relation_type varchar(20) NOT NULL DEFAULT 'related',
            sort_order int(11) NOT NULL DEFAULT 0,
            status tinyint(1) NOT NULL DEFAULT 1,
            link_source varchar(30) NOT NULL DEFAULT 'manual',
            date_added datetime DEFAULT NULL,
            PRIMARY KEY (cross_sell_id),
            UNIQUE KEY idx_pair_type (products_id, related_id, relation_type),
            KEY idx_source (products_id, status, sort_order),
            KEY idx_related (related_id)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
        $db->Execute("CREATE TABLE IF NOT EXISTS " . $p . "zenx_cross_sell_stats (
            stat_id int(11) NOT NULL AUTO_INCREMENT,
            source_id int(11) NOT NULL DEFAULT 0,
            related_id int(11) NOT NULL DEFAULT 0,
            context varchar(20) NOT NULL DEFAULT 'product',
            impressions int(11) NOT NULL DEFAULT 0,
            clicks int(11) NOT NULL DEFAULT 0,
            adds int(11) NOT NULL DEFAULT 0,
            last_seen datetime DEFAULT NULL,
            PRIMARY KEY (stat_id),
            UNIQUE KEY idx_stat (source_id, related_id, context)
        ) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    }

    private function installSettings(): void
    {
        $groupId = $this->zenxAddConfigurationGroup([
            'configuration_group_title' => 'zenX Cross Sell',
            'configuration_group_description' => 'Related products, frequently bought together and cart upsells',
            'visible' => 1,
        ]);
        $bool = "zen_cfg_select_option(['true', 'false'], ";
        $settings = [
            'ZENX_CROSS_SELL_ENABLED' => ['Cross Sell Enabled', 'true', 'Master switch for all cross-sell sections.', $bool],
            'ZENX_CROSS_SELL_ON_PRODUCT' => ['Show on Product Page', 'true', 'Show recommendations under the product.', $bool],
            'ZENX_CROSS_SELL_PRODUCT_HEADING' => ['Product Page Heading', 'You May Also Need', 'Heading above product-page recommendations.', null],
            'ZENX_CROSS_SELL_PRODUCT_MAX' => ['Product Page Max Items', '4', 'Maximum products shown on a product page (1-24).', null],
            'ZENX_CROSS_SELL_ON_CART' => ['Show on Cart Page', 'true', 'Show upsells based on everything in the cart.', $bool],
            'ZENX_CROSS_SELL_CART_HEADING' => ['Cart Heading', 'Complete Your Order', 'Heading above cart upsells.', null],
            'ZENX_CROSS_SELL_CART_MAX' => ['Cart Max Items', '4', 'Maximum products shown on the cart page (1-24).', null],
            'ZENX_CROSS_SELL_ON_CHECKOUT' => ['Show on Checkout', 'false', 'Also show upsells on checkout pages. Off by default so checkout stays focused.', $bool],
            'ZENX_CROSS_SELL_MANUAL' => ['Use Manual Links', 'true', 'Use links managed in Catalog > zenX Cross Sell first.', $bool],
            'ZENX_CROSS_SELL_FREQUENTLY' => ['Use Frequently Bought Together', 'true', 'Fill remaining slots from real order history (products bought in the same orders).', $bool],
            'ZENX_CROSS_SELL_MIN_ORDERS' => ['Frequently Bought: Minimum Orders', '2', 'A pair must appear together in at least this many orders.', null],
            'ZENX_CROSS_SELL_LOOKBACK_DAYS' => ['Frequently Bought: Lookback Days', '0', 'Only count orders from the last N days. 0 = all order history.', null],
            'ZENX_CROSS_SELL_PRODUCT_FALLBACK' => ['Product Page Same-Category Fallback', 'false', 'If no links or order history, fill with same-category products. Off by default if your template already shows related products.', $bool],
            'ZENX_CROSS_SELL_CART_FALLBACK' => ['Cart Same-Category Fallback', 'false', 'If no links or order history for the cart, fill with same-category products.', $bool],
            'ZENX_CROSS_SELL_COLUMNS' => ['Columns on Wide Screens', '4', 'Cards per row on wide screens (2-6).', null],
            'ZENX_CROSS_SELL_SHOW_PRICE' => ['Show Price', 'true', 'Show each recommended product price (call-for-price products show a badge).', $bool],
            'ZENX_CROSS_SELL_ADD_BUTTON' => ['Show Add to Cart Button', 'true', 'Direct add button. Products with attributes or call-for-price get a View/Choose Options button instead, so options are never bypassed.', $bool],
            'ZENX_CROSS_SELL_STATS' => ['Track Stats', 'true', 'Count impressions, clicks and adds per recommendation (Catalog > zenX Cross Sell > Stats).', $bool],
        ];
        $sort = 1;
        foreach ($settings as $key => [$title, $default, $description, $setFunction]) {
            $properties = [
                'configuration_title' => $title,
                'configuration_value' => $default,
                'configuration_description' => $description,
                'configuration_group_id' => $groupId,
                'sort_order' => $sort++,
            ];
            if ($setFunction !== null) $properties['set_function'] = $setFunction;
            $this->zenxAddConfigurationKey($key, $properties);
        }
    }

    private function registerAdminPage(): void
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        if (function_exists('zen_register_admin_page') && function_exists('zen_page_key_exists')) {
            if (!zen_page_key_exists('zenxCrossSell')) {
                zen_register_admin_page('zenxCrossSell', 'BOX_ZENX_CROSS_SELL',
                    'FILENAME_ZENX_CROSS_SELL', '', 'catalog', 'Y', 37);
            }
        } else {
            $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages"
                . " (page_key, language_key, main_page, page_params, menu_key, display_on_menu, sort_order)"
                . " VALUES ('zenxCrossSell','BOX_ZENX_CROSS_SELL','FILENAME_ZENX_CROSS_SELL','','catalog','Y',37)");
        }
        $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages_to_profiles (profile_id, page_key) VALUES (1, 'zenxCrossSell')");
        $db->Execute("INSERT IGNORE INTO " . $p . "admin_pages_to_profiles (profile_id, page_key) VALUES (2, 'zenxCrossSell')");
    }

    protected function executeInstall()
    {
        $this->createTables();
        $this->installSettings();
        $this->registerAdminPage();
        parent::executeInstall();
    }
    protected function executeUpgrade($oldVersion = null)
    {
        $this->createTables();
        $this->installSettings();
        $this->registerAdminPage();
        parent::executeUpgrade($oldVersion);
    }
    protected function executeUninstall()
    {
        global $db;
        $p = defined('DB_PREFIX') ? DB_PREFIX : '';
        if (function_exists('zen_deregister_admin_pages')) {
            zen_deregister_admin_pages(['zenxCrossSell']);
        } else {
            $db->Execute("DELETE FROM " . $p . "admin_pages WHERE page_key = 'zenxCrossSell'");
        }
        $db->Execute("DELETE FROM " . $p . "admin_pages_to_profiles WHERE page_key = 'zenxCrossSell'");
        $configTable = defined('TABLE_CONFIGURATION') ? TABLE_CONFIGURATION : $p . 'configuration';
        $groupTable = defined('TABLE_CONFIGURATION_GROUP') ? TABLE_CONFIGURATION_GROUP : $p . 'configuration_group';
        $db->Execute("DELETE FROM " . $configTable . " WHERE configuration_key LIKE 'ZENX_CROSS_SELL_%'");
        $db->Execute("DELETE FROM " . $groupTable . " WHERE configuration_group_title = 'zenX Cross Sell'");
        // Link/stats tables retained intentionally; see README purge SQL.
        parent::executeUninstall();
    }
}
