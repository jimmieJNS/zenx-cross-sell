<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * zenX Cross Sell — manager.
 * Manual related/accessory/upsell links, frequently-bought-together
 * recommendations from real order history, optional same-category
 * fallback, product-page and cart sections, impression/click/add stats.
 * Original code; no third-party cross-sell code used.
 *
 * @license GNU General Public License v2.0 (GPL-2.0) — see LICENSE
 */
class ZenxCrossSellManager
{
    public const VERSION = 'v1.0.3';
    public const TYPES = ['related', 'accessory', 'upsell', 'alternative'];

    public static function e($v): string
    {
        // zen_href_link() already returns &amp; — normalise so e() never double-escapes URLs.
        return htmlspecialchars(str_replace('&amp;', '&', (string)$v), ENT_QUOTES, 'UTF-8');
    }

    public static function dbPrefix(): string
    {
        return defined('DB_PREFIX') ? DB_PREFIX : '';
    }

    public static function setting(string $key, string $default = ''): string
    {
        return defined($key) ? (string)constant($key) : $default;
    }

    public static function enabled(string $key, bool $default = true): bool
    {
        if (!defined($key)) return $default;
        return strtolower(trim((string)constant($key))) === 'true';
    }

    public static function intSetting(string $key, int $default, int $min, int $max): int
    {
        $v = defined($key) ? (int)constant($key) : $default;
        return min($max, max($min, $v));
    }

    public static function tableExists(string $table): bool
    {
        global $db;
        static $cache = [];
        if (!isset($cache[$table])) {
            $r = $db->Execute("SHOW TABLES LIKE '" . zen_db_input($table) . "'");
            $cache[$table] = (!$r->EOF);
        }
        return $cache[$table];
    }

    public static function linksTable(): string
    {
        return self::dbPrefix() . 'zenx_cross_sell';
    }

    public static function statsTable(): string
    {
        return self::dbPrefix() . 'zenx_cross_sell_stats';
    }

    /**
     * Ordered recommendation product ids for one or more source products.
     * Manual links first (sort order), then frequently bought together,
     * then optional same-category fallback. Honest sources only: the
     * fallback is same-category, never dressed up as purchase history.
     *
     * @return array<int,array{products_id:int,source:string,times:int}>
     */
    public static function recommendations(array $sourceIds, array $excludeIds, int $limit, string $context): array
    {
        global $db;
        $sourceIds = array_values(array_unique(array_filter(array_map('intval', $sourceIds))));
        if (!$sourceIds || $limit <= 0) return [];
        $exclude = array_values(array_unique(array_merge($sourceIds, array_map('intval', $excludeIds))));
        $out = [];
        $seen = array_flip($exclude);
        $srcList = implode(',', $sourceIds);
        $lang = (int)($_SESSION['languages_id'] ?? 1);
        if ($lang <= 0) $lang = 1;

        $add = static function (int $id, string $source, int $times = 0) use (&$out, &$seen, $limit): bool {
            if ($id <= 0 || isset($seen[$id])) return count($out) < $limit;
            $seen[$id] = true;
            $out[] = ['products_id' => $id, 'source' => $source, 'times' => $times];
            return count($out) < $limit;
        };

        // 1) Manual / generated links.
        if (self::enabled('ZENX_CROSS_SELL_MANUAL', true) && self::tableExists(self::linksTable())) {
            $r = $db->Execute("SELECT l.related_id, l.link_source
                FROM " . self::linksTable() . " l
                JOIN " . TABLE_PRODUCTS . " p ON p.products_id = l.related_id AND p.products_status = 1
                WHERE l.products_id IN ($srcList) AND l.status = 1
                ORDER BY l.sort_order, FIELD(l.relation_type,'accessory','related','upsell','alternative'), l.cross_sell_id");
            while (!$r->EOF) {
                if (!$add((int)$r->fields['related_id'], (string)$r->fields['link_source'])) return $out;
                $r->MoveNext();
            }
        }

        // 2) Frequently bought together from real orders.
        if (self::enabled('ZENX_CROSS_SELL_FREQUENTLY', true)
            && self::tableExists(TABLE_ORDERS_PRODUCTS) && self::tableExists(TABLE_ORDERS)) {
            $min = self::intSetting('ZENX_CROSS_SELL_MIN_ORDERS', 2, 1, 100);
            $days = self::intSetting('ZENX_CROSS_SELL_LOOKBACK_DAYS', 0, 0, 3650);
            $dateSql = $days > 0 ? " AND o.date_purchased >= DATE_SUB(NOW(), INTERVAL $days DAY)" : '';
            $r = $db->Execute("SELECT op2.products_id, COUNT(DISTINCT op2.orders_id) AS times_bought
                FROM " . TABLE_ORDERS_PRODUCTS . " op1
                JOIN " . TABLE_ORDERS_PRODUCTS . " op2
                  ON op2.orders_id = op1.orders_id AND op2.products_id <> op1.products_id
                JOIN " . TABLE_ORDERS . " o ON o.orders_id = op1.orders_id
                JOIN " . TABLE_PRODUCTS . " p ON p.products_id = op2.products_id AND p.products_status = 1
                WHERE op1.products_id IN ($srcList)$dateSql
                GROUP BY op2.products_id
                HAVING times_bought >= $min
                ORDER BY times_bought DESC, op2.products_id
                LIMIT " . ($limit * 3));
            while (!$r->EOF) {
                if (!$add((int)$r->fields['products_id'], 'frequently_bought', (int)$r->fields['times_bought'])) return $out;
                $r->MoveNext();
            }
        }

        // 3) Optional same-category fallback.
        $fallbackKey = $context === 'cart'
            ? 'ZENX_CROSS_SELL_CART_FALLBACK' : 'ZENX_CROSS_SELL_PRODUCT_FALLBACK';
        if (self::enabled($fallbackKey, false)) {
            $r = $db->Execute("SELECT DISTINCT master_categories_id FROM " . TABLE_PRODUCTS
                . " WHERE products_id IN ($srcList) AND master_categories_id > 0");
            $cats = [];
            while (!$r->EOF) { $cats[] = (int)$r->fields['master_categories_id']; $r->MoveNext(); }
            if ($cats) {
                $excludeList = implode(',', array_map('intval', array_keys($seen))) ?: '0';
                $r = $db->Execute("SELECT p.products_id
                    FROM " . TABLE_PRODUCTS . " p
                    JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd
                      ON pd.products_id = p.products_id AND pd.language_id = $lang
                    WHERE p.products_status = 1
                      AND p.master_categories_id IN (" . implode(',', $cats) . ")
                      AND p.products_id NOT IN ($excludeList)
                    ORDER BY p.products_sort_order, pd.products_name, p.products_id
                    LIMIT " . ($limit * 2));
                while (!$r->EOF) {
                    if (!$add((int)$r->fields['products_id'], 'same_category')) return $out;
                    $r->MoveNext();
                }
            }
        }
        return $out;
    }

    /** Product rows keyed in the requested order. */
    public static function productRows(array $ids): array
    {
        global $db;
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return [];
        $lang = (int)($_SESSION['languages_id'] ?? 1);
        if ($lang <= 0) $lang = 1;
        $r = $db->Execute("SELECT p.products_id, p.products_model, p.products_image,
                p.products_price, p.product_is_call, p.products_quantity,
                p.products_quantity_order_min, pd.products_name,
                m.manufacturers_name
            FROM " . TABLE_PRODUCTS . " p
            JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd
              ON pd.products_id = p.products_id AND pd.language_id = $lang
            LEFT JOIN " . TABLE_MANUFACTURERS . " m ON m.manufacturers_id = p.manufacturers_id
            WHERE p.products_status = 1 AND p.products_id IN (" . implode(',', $ids) . ")");
        $by = [];
        while (!$r->EOF) { $by[(int)$r->fields['products_id']] = $r->fields; $r->MoveNext(); }
        $out = [];
        foreach ($ids as $id) if (isset($by[$id])) $out[] = $by[$id];
        return $out;
    }

    public static function recordStat(int $sourceId, int $relatedId, string $context, string $field): void
    {
        global $db;
        if (!self::enabled('ZENX_CROSS_SELL_STATS', true)) return;
        if (!in_array($field, ['impressions', 'clicks', 'adds'], true)) return;
        if ($relatedId <= 0 || !self::tableExists(self::statsTable())) return;
        $context = in_array($context, ['product', 'cart', 'checkout'], true) ? $context : 'product';
        $db->Execute("INSERT INTO " . self::statsTable()
            . " (source_id, related_id, context, $field, last_seen) VALUES ("
            . max(0, $sourceId) . ", $relatedId, '$context', 1, NOW())"
            . " ON DUPLICATE KEY UPDATE $field = $field + 1, last_seen = NOW()");
    }

    /** Click / add tracking from card links and add-to-cart forms. */
    public static function handleTracking(): void
    {
        $raw = (string)($_GET['zenx_cs'] ?? $_POST['zenx_cs'] ?? '');
        if ($raw === '' || !preg_match('/^(\d+):(\d+):(product|cart|checkout)$/', $raw, $m)) return;
        $isAdd = isset($_POST['zenx_cs'])
            && (($_GET['action'] ?? '') === 'add_product' || ($_POST['action'] ?? '') === 'add_product');
        self::recordStat((int)$m[1], (int)$m[2], $m[3], $isAdd ? 'adds' : 'clicks');
    }

    private static function productUrl(int $id, string $track): string
    {
        $params = 'products_id=' . $id;
        if (function_exists('zen_get_info_page')) {
            $page = zen_get_info_page($id);
        } else {
            $page = defined('FILENAME_PRODUCT_INFO') ? FILENAME_PRODUCT_INFO : 'product_info';
        }
        if ($track !== '') $params .= '&zenx_cs=' . urlencode($track);
        return zen_href_link($page, $params);
    }

    private static function priceHtml(array $row): string
    {
        if (!self::enabled('ZENX_CROSS_SELL_SHOW_PRICE', true)) return '';
        if (!empty($row['product_is_call'])) {
            return '<span class="badge text-bg-warning">Call for Price</span>';
        }
        if (function_exists('zen_get_products_display_price')) {
            $price = zen_get_products_display_price((int)$row['products_id']);
            if (is_string($price) && trim(strip_tags($price)) !== '') return $price;
        }
        global $currencies;
        if (isset($currencies) && is_object($currencies)) {
            return self::e($currencies->format((float)$row['products_price']));
        }
        return self::e(number_format((float)$row['products_price'], 2));
    }

    private static function cardHtml(array $row, int $sourceId, string $context): string
    {
        $id = (int)$row['products_id'];
        $track = $sourceId . ':' . $id . ':' . $context;
        $url = self::productUrl($id, $track);
        $name = (string)($row['products_name'] ?? '');
        $img = trim((string)($row['products_image'] ?? ''));
        $imgHtml = $img !== ''
            ? '<img src="' . self::e((defined('DIR_WS_IMAGES') ? DIR_WS_IMAGES : 'images/') . $img)
                . '" alt="' . self::e($name) . '" loading="lazy" decoding="async" class="zenx-cs-img">'
            : '<span class="zenx-cs-noimg">Picture Coming Soon</span>';

        $hasAttributes = function_exists('zen_has_product_attributes')
            && zen_has_product_attributes($id);
        $isCall = !empty($row['product_is_call']);
        $action = '';
        if (self::enabled('ZENX_CROSS_SELL_ADD_BUTTON', true)) {
            if ($hasAttributes || $isCall) {
                $action = '<a class="btn btn-primary w-100" href="' . self::e($url) . '">'
                    . ($isCall ? 'View Product' : 'Choose Options') . '</a>';
            } else {
                $qty = max(1, (float)($row['products_quantity_order_min'] ?? 1));
                $qtyStr = rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.');
                $cartPage = defined('FILENAME_SHOPPING_CART') ? FILENAME_SHOPPING_CART : 'shopping_cart';
                $action = '<form method="post" action="'
                    . self::e(zen_href_link($cartPage, 'action=add_product')) . '">'
                    . '<input type="hidden" name="products_id" value="' . $id . '">'
                    . '<input type="hidden" name="cart_quantity" value="' . self::e($qtyStr) . '">'
                    . '<input type="hidden" name="zenx_cs" value="' . self::e($track) . '">'
                    . (function_exists('zen_draw_hidden_field') && isset($_SESSION['securityToken'])
                        ? zen_draw_hidden_field('securityToken', $_SESSION['securityToken']) : '')
                    . '<button type="submit" class="btn btn-primary w-100">Add to Cart</button></form>';
            }
        }

        return '<div class="col"><article class="card h-100 zenx-cs-card">'
            . '<a class="zenx-cs-imgwrap" href="' . self::e($url) . '" aria-label="' . self::e($name) . '">'
            . $imgHtml . '</a>'
            . '<div class="card-body d-flex flex-column">'
            . (!empty($row['manufacturers_name'])
                ? '<div class="small text-muted">' . self::e($row['manufacturers_name']) . '</div>' : '')
            . '<h3 class="h6 card-title"><a href="' . self::e($url) . '">' . self::e($name) . '</a></h3>'
            . (!empty($row['products_model'])
                ? '<div class="small text-muted">' . self::e($row['products_model']) . '</div>' : '')
            . '<div class="mt-auto pt-2"><div class="mb-2">' . self::priceHtml($row) . '</div>'
            . $action . '</div></div></article></div>';
    }

    public static function sectionHtml(array $sourceIds, array $excludeIds, string $context): string
    {
        if (!self::enabled('ZENX_CROSS_SELL_ENABLED', true)) return '';
        $limitKey = $context === 'cart' ? 'ZENX_CROSS_SELL_CART_MAX' : 'ZENX_CROSS_SELL_PRODUCT_MAX';
        $limit = self::intSetting($limitKey, 4, 1, 24);
        $recs = self::recommendations($sourceIds, $excludeIds, $limit, $context);
        if (!$recs) return '';
        $rows = self::productRows(array_column($recs, 'products_id'));
        if (!$rows) return '';

        $headingKey = $context === 'cart'
            ? 'ZENX_CROSS_SELL_CART_HEADING' : 'ZENX_CROSS_SELL_PRODUCT_HEADING';
        $heading = trim(self::setting($headingKey,
            $context === 'cart' ? 'Complete Your Order' : 'You May Also Need'));
        if ($heading === '') $heading = $context === 'cart' ? 'Complete Your Order' : 'You May Also Need';

        $sourceId = $context === 'product' && $sourceIds ? (int)$sourceIds[0] : 0;
        foreach ($rows as $row) {
            self::recordStat($sourceId, (int)$row['products_id'], $context, 'impressions');
        }

        $cols = self::intSetting('ZENX_CROSS_SELL_COLUMNS', 4, 2, 6);
        $html = '<section class="zenx-cross-sell mt-5" aria-labelledby="zenxCrossSellHeading"'
            . ' data-zenx-cross-sell="' . self::e($context) . '">'
            . '<h2 id="zenxCrossSellHeading" class="h4 fw-bold mb-3">' . self::e($heading) . '</h2>'
            . '<div class="row row-cols-2 row-cols-md-3 row-cols-xl-' . $cols . ' g-3">';
        foreach ($rows as $row) $html .= self::cardHtml($row, $sourceId, $context);
        $html .= '</div></section>'
            . '<style>.zenx-cs-imgwrap{display:flex;align-items:center;justify-content:center;'
            . 'aspect-ratio:4/3;overflow:hidden;background:#fff}'
            . '.zenx-cs-img{max-width:100%;max-height:100%;object-fit:contain}'
            . '.zenx-cs-noimg{color:#6c757d;font-size:.9rem}</style>'
            . '<script>(function(){var s=document.currentScript.previousElementSibling;'
            . 'while(s&&!s.classList.contains("zenx-cross-sell"))s=s.previousElementSibling;'
            . 'if(!s)return;var m=document.querySelector("main")||document.getElementById("mainWrapper");'
            . 'if(m&&s.parentNode!==m)m.appendChild(s);})();</script>';
        return $html;
    }

    /** Footer hook: product page and cart (checkout optional, off by default). */
    public static function renderForPage(): string
    {
        if (defined('IS_ADMIN_FLAG') && IS_ADMIN_FLAG) return '';
        $page = (string)($GLOBALS['current_page_base'] ?? ($_GET['main_page'] ?? ''));
        if ($page === 'product_info' && self::enabled('ZENX_CROSS_SELL_ON_PRODUCT', true)) {
            $pid = (int)($_GET['products_id'] ?? 0);
            if ($pid > 0) return self::sectionHtml([$pid], [$pid], 'product');
            return '';
        }
        $isCart = $page === 'shopping_cart';
        $isCheckout = in_array($page, ['checkout_shipping', 'checkout_payment', 'checkout_confirmation',
            'zenx_checkout', 'one_page_checkout'], true);
        if (($isCart && self::enabled('ZENX_CROSS_SELL_ON_CART', true))
            || ($isCheckout && self::enabled('ZENX_CROSS_SELL_ON_CHECKOUT', false))) {
            $cartIds = [];
            if (isset($_SESSION['cart']) && is_object($_SESSION['cart'])
                && method_exists($_SESSION['cart'], 'get_products')) {
                foreach ((array)$_SESSION['cart']->get_products() as $item) {
                    $cartIds[] = (int)($item['id'] ?? 0);
                }
            }
            $cartIds = array_values(array_unique(array_filter($cartIds)));
            if (!$cartIds) return '';
            return self::sectionHtml($cartIds, $cartIds, $isCart ? 'cart' : 'checkout');
        }
        return '';
    }

    /**
     * Frequently-bought pairs for the bulk tool.
     * @return array<int,array{products_id:int,related_id:int,times:int}>
     */
    public static function frequentlyBoughtPairs(int $minOrders, int $perProduct, int $maxPairs): array
    {
        global $db;
        if (!self::tableExists(TABLE_ORDERS_PRODUCTS)) return [];
        $minOrders = min(100, max(1, $minOrders));
        $perProduct = min(24, max(1, $perProduct));
        $maxPairs = min(20000, max(1, $maxPairs));
        $days = self::intSetting('ZENX_CROSS_SELL_LOOKBACK_DAYS', 0, 0, 3650);
        $dateSql = $days > 0 && self::tableExists(TABLE_ORDERS)
            ? " JOIN " . TABLE_ORDERS . " o ON o.orders_id = op1.orders_id"
              . " AND o.date_purchased >= DATE_SUB(NOW(), INTERVAL $days DAY)" : '';
        $r = $db->Execute("SELECT op1.products_id, op2.products_id AS related_id,
                COUNT(DISTINCT op1.orders_id) AS times_bought
            FROM " . TABLE_ORDERS_PRODUCTS . " op1
            JOIN " . TABLE_ORDERS_PRODUCTS . " op2
              ON op2.orders_id = op1.orders_id AND op2.products_id <> op1.products_id
            $dateSql
            JOIN " . TABLE_PRODUCTS . " p1 ON p1.products_id = op1.products_id AND p1.products_status = 1
            JOIN " . TABLE_PRODUCTS . " p2 ON p2.products_id = op2.products_id AND p2.products_status = 1
            GROUP BY op1.products_id, op2.products_id
            HAVING times_bought >= $minOrders
            ORDER BY op1.products_id, times_bought DESC, op2.products_id");
        $out = [];
        $perSource = [];
        while (!$r->EOF && count($out) < $maxPairs) {
            $src = (int)$r->fields['products_id'];
            $perSource[$src] = ($perSource[$src] ?? 0) + 1;
            if ($perSource[$src] <= $perProduct) {
                $out[] = ['products_id' => $src,
                    'related_id' => (int)$r->fields['related_id'],
                    'times' => (int)$r->fields['times_bought']];
            }
            $r->MoveNext();
        }
        return $out;
    }

    public static function addLink(int $sourceId, int $relatedId, string $type = 'related',
        int $sort = 0, string $linkSource = 'manual', bool $reciprocal = false): bool
    {
        global $db;
        if ($sourceId <= 0 || $relatedId <= 0 || $sourceId === $relatedId) return false;
        if (!in_array($type, self::TYPES, true)) $type = 'related';
        if (!in_array($linkSource, ['manual', 'frequently_bought', 'legacy', 'csv'], true)) {
            $linkSource = 'manual';
        }
        $sql = "INSERT INTO " . self::linksTable()
            . " (products_id, related_id, relation_type, sort_order, status, link_source, date_added)"
            . " VALUES (%d, %d, '%s', %d, 1, '%s', NOW())"
            . " ON DUPLICATE KEY UPDATE relation_type = VALUES(relation_type),"
            . " sort_order = VALUES(sort_order), status = 1";
        $db->Execute(sprintf($sql, $sourceId, $relatedId, $type, $sort, $linkSource));
        if ($reciprocal) {
            $db->Execute(sprintf($sql, $relatedId, $sourceId, $type, $sort, $linkSource));
        }
        return true;
    }
}
