<?php
if (!defined('IS_ADMIN_FLAG') && !is_file('includes/application_top.php')) { die('Illegal Access'); }
/**
 * zenX Cross Sell — admin.
 * Links manager, add links (search/autocomplete), bulk frequently-bought
 * generation with preview, legacy + CSV import/export, stats, settings.
 * Original code.
 */
require 'includes/application_top.php';
require_once dirname(__DIR__) . '/catalog/includes/classes/ZenxCrossSellManager.php';

function zcs_e($v) { return ZenxCrossSellManager::e($v); }
$tab = (string)($_GET['tab'] ?? 'links');
if (!in_array($tab, ['links', 'add', 'bulk', 'stats', 'settings'], true)) $tab = 'links';
$action = (string)($_GET['action'] ?? '');
$q = trim((string)($_GET['q'] ?? ''));
$typeFilter = (string)($_GET['type'] ?? 'all');
$sourceFilter = (string)($_GET['source'] ?? 'all');
$statusFilter = (string)($_GET['status'] ?? 'all');
$pageNum = max(1, (int)($_GET['page'] ?? 1));
$perPage = 50;
$token = $_SESSION['securityToken'] ?? '';
$p = ZenxCrossSellManager::dbPrefix();
$linksTable = ZenxCrossSellManager::linksTable();
$statsTable = ZenxCrossSellManager::statsTable();
$lang = (int)($_SESSION['languages_id'] ?? 1);
if ($lang <= 0) $lang = 1;

function zcs_redirect(string $params): void
{
    zen_redirect(zen_href_link(FILENAME_ZENX_CROSS_SELL, $params));
}

/** Resolve a model-or-id token to a product id (0 if not found). */
function zcs_resolve(string $token): int
{
    global $db;
    $token = trim($token);
    if ($token === '') return 0;
    if (ctype_digit($token)) {
        $r = $db->Execute("SELECT products_id FROM " . TABLE_PRODUCTS
            . " WHERE products_id = " . (int)$token);
        if (!$r->EOF) return (int)$token;
    }
    $r = $db->Execute("SELECT products_id FROM " . TABLE_PRODUCTS
        . " WHERE products_model = '" . zen_db_input($token) . "' ORDER BY products_id LIMIT 1");
    return $r->EOF ? 0 : (int)$r->fields['products_id'];
}

function zcs_product_label(int $id): string
{
    global $db, $lang;
    $r = $db->Execute("SELECT pd.products_name, p.products_model FROM " . TABLE_PRODUCTS . " p
        JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd
          ON pd.products_id = p.products_id AND pd.language_id = $lang
        WHERE p.products_id = $id");
    if ($r->EOF) return '#' . $id . ' (missing)';
    return $r->fields['products_name']
        . ($r->fields['products_model'] !== '' ? ' [' . $r->fields['products_model'] . ']' : '');
}

// Product search for autocomplete (admin session required by application_top).
if ($action === 'search') {
    $term = trim((string)($_GET['q'] ?? ''));
    $out = [];
    if (strlen($term) >= 2) {
        $like = '%' . zen_db_input(str_replace(['%', '_'], ['\\%', '\\_'], $term)) . '%';
        $r = $db->Execute("SELECT p.products_id, p.products_model, pd.products_name
            FROM " . TABLE_PRODUCTS . " p
            JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd
              ON pd.products_id = p.products_id AND pd.language_id = $lang
            WHERE p.products_status = 1
              AND (pd.products_name LIKE '$like' OR p.products_model LIKE '$like')
            ORDER BY pd.products_name, p.products_id LIMIT 20");
        while (!$r->EOF) {
            $out[] = ['id' => (int)$r->fields['products_id'],
                'model' => (string)$r->fields['products_model'],
                'name' => (string)$r->fields['products_name']];
            $r->MoveNext();
        }
    }
    header('Content-Type: application/json');
    echo json_encode($out);
    exit;
}

// CSV export (model based so it moves between stores).
if ($action === 'csv_export') {
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="zenx-cross-sell-links.csv"');
    $fh = fopen('php://output', 'w');
    fputcsv($fh, ['source_model', 'related_model', 'relation_type', 'sort_order', 'status', 'link_source']);
    $r = $db->Execute("SELECT p1.products_model AS sm, p2.products_model AS rm,
            l.relation_type, l.sort_order, l.status, l.link_source
        FROM $linksTable l
        JOIN " . TABLE_PRODUCTS . " p1 ON p1.products_id = l.products_id
        JOIN " . TABLE_PRODUCTS . " p2 ON p2.products_id = l.related_id
        ORDER BY l.products_id, l.sort_order, l.related_id");
    while (!$r->EOF) {
        fputcsv($fh, [$r->fields['sm'], $r->fields['rm'], $r->fields['relation_type'],
            $r->fields['sort_order'], $r->fields['status'], $r->fields['link_source']]);
        $r->MoveNext();
    }
    fclose($fh);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['securityToken']) || !isset($_SESSION['securityToken'])
        || $_POST['securityToken'] !== $_SESSION['securityToken']) {
        $messageStack->add_session('Security token mismatch', 'error');
        zcs_redirect('tab=' . $tab);
    }

    if ($action === 'add_links') {
        $sourceId = zcs_resolve((string)($_POST['source'] ?? ''));
        $relatedRaw = preg_split('/[\s,;]+/', trim((string)($_POST['related'] ?? '')), -1, PREG_SPLIT_NO_EMPTY);
        $type = (string)($_POST['relation_type'] ?? 'related');
        $sort = (int)($_POST['sort_order'] ?? 0);
        $reciprocal = !empty($_POST['reciprocal']);
        if ($sourceId <= 0 || !$relatedRaw) {
            $messageStack->add_session('Pick a source product and at least one related product (search above, or type models/IDs).', 'error');
            zcs_redirect('tab=add');
        }
        $added = 0; $missed = [];
        foreach ($relatedRaw as $token) {
            $relatedId = zcs_resolve($token);
            if ($relatedId <= 0) { $missed[] = $token; continue; }
            if (ZenxCrossSellManager::addLink($sourceId, $relatedId, $type, $sort, 'manual', $reciprocal)) {
                $added++;
            }
        }
        $msg = "Saved $added cross-sell link(s) from " . zcs_product_label($sourceId)
            . ($reciprocal ? ' (reciprocal links saved too)' : '') . '.';
        if ($missed) $msg .= ' Not found: ' . implode(', ', $missed) . '.';
        $messageStack->add_session($msg, $added ? 'success' : 'error');
        zcs_redirect('tab=links&q=' . urlencode((string)($_POST['source'] ?? '')));
    }

    if ($action === 'links_update') {
        $rows = is_array($_POST['row'] ?? null) ? $_POST['row'] : [];
        $delete = is_array($_POST['delete'] ?? null) ? $_POST['delete'] : [];
        $n = 0;
        foreach ($rows as $id => $row) {
            $id = (int)$id;
            if ($id <= 0) continue;
            if (!empty($delete[$id])) {
                $db->Execute("DELETE FROM $linksTable WHERE cross_sell_id = $id");
                $n++;
                continue;
            }
            $type = in_array(($row['relation_type'] ?? ''), ZenxCrossSellManager::TYPES, true)
                ? $row['relation_type'] : 'related';
            $sort = (int)($row['sort_order'] ?? 0);
            $status = !empty($row['status']) ? 1 : 0;
            $db->Execute("UPDATE $linksTable SET relation_type = '$type', sort_order = $sort,"
                . " status = $status WHERE cross_sell_id = $id");
            $n++;
        }
        $messageStack->add_session("Updated $n link(s).", 'success');
        zcs_redirect('tab=links&page=' . $pageNum . ($q !== '' ? '&q=' . urlencode($q) : ''));
    }

    if ($action === 'bulk_frequently') {
        $min = min(100, max(1, (int)($_POST['min_orders'] ?? 2)));
        $per = min(24, max(1, (int)($_POST['per_product'] ?? 8)));
        $pairs = ZenxCrossSellManager::frequentlyBoughtPairs($min, $per, 20000);
        if (!empty($_POST['preview'])) {
            $_SESSION['zenx_cs_bulk_preview'] = ['min' => $min, 'per' => $per,
                'count' => count($pairs),
                'sample' => array_slice($pairs, 0, 15)];
            zcs_redirect('tab=bulk');
        }
        $n = 0;
        foreach ($pairs as $i => $pair) {
            if (ZenxCrossSellManager::addLink($pair['products_id'], $pair['related_id'],
                'related', 100 - min(99, $pair['times']), 'frequently_bought', false)) $n++;
        }
        unset($_SESSION['zenx_cs_bulk_preview']);
        $messageStack->add_session("Saved $n frequently-bought link(s) (min $min orders together, top $per per product). Manual links are untouched and still show first.", 'success');
        zcs_redirect('tab=bulk');
    }

    if ($action === 'bulk_delete_auto') {
        $db->Execute("DELETE FROM $linksTable WHERE link_source = 'frequently_bought'");
        $messageStack->add_session('Deleted all auto-generated frequently-bought links. Manual links kept.', 'success');
        zcs_redirect('tab=bulk');
    }

    if ($action === 'legacy_import') {
        $legacy = $p . 'products_xsell';
        if (!ZenxCrossSellManager::tableExists($legacy)) {
            $messageStack->add_session('No legacy products_xsell table found on this store — nothing to import.', 'error');
            zcs_redirect('tab=bulk');
        }
        $cols = [];
        $r = $db->Execute("SHOW COLUMNS FROM $legacy");
        while (!$r->EOF) { $cols[] = $r->fields['Field']; $r->MoveNext(); }
        $srcCol = in_array('products_id', $cols, true) ? 'products_id' : null;
        $relCol = in_array('xsell_id', $cols, true) ? 'xsell_id'
            : (in_array('related_id', $cols, true) ? 'related_id' : null);
        if (!$srcCol || !$relCol) {
            $messageStack->add_session('Legacy table found but its columns were not recognised — nothing imported.', 'error');
            zcs_redirect('tab=bulk');
        }
        $sortCol = in_array('sort_order', $cols, true) ? 'sort_order' : '0';
        $r = $db->Execute("SELECT $srcCol AS s, $relCol AS r, $sortCol AS so FROM $legacy");
        $n = 0;
        while (!$r->EOF) {
            if (ZenxCrossSellManager::addLink((int)$r->fields['s'], (int)$r->fields['r'],
                'related', (int)$r->fields['so'], 'legacy', false)) $n++;
            $r->MoveNext();
        }
        $messageStack->add_session("Imported $n legacy cross-sell link(s). The legacy table was left untouched.", 'success');
        zcs_redirect('tab=bulk');
    }

    if ($action === 'csv_import') {
        if (empty($_FILES['csv_file']['tmp_name']) || !is_uploaded_file($_FILES['csv_file']['tmp_name'])) {
            $messageStack->add_session('Choose a CSV file first.', 'error');
            zcs_redirect('tab=bulk');
        }
        $previewOnly = !empty($_POST['preview']);
        $fh = fopen($_FILES['csv_file']['tmp_name'], 'r');
        $header = fgetcsv($fh);
        $header = array_map(static fn($h) => strtolower(trim((string)$h)), (array)$header);
        $idx = array_flip($header);
        $ok = 0; $bad = 0; $sample = [];
        while (($row = fgetcsv($fh)) !== false) {
            if (count(array_filter($row, static fn($v) => trim((string)$v) !== '')) === 0) continue;
            $src = zcs_resolve((string)($row[$idx['source_model'] ?? 0] ?? ''));
            $rel = zcs_resolve((string)($row[$idx['related_model'] ?? 1] ?? ''));
            if ($src <= 0 || $rel <= 0 || $src === $rel) { $bad++; continue; }
            $type = (string)($row[$idx['relation_type'] ?? 2] ?? 'related');
            $sort = (int)($row[$idx['sort_order'] ?? 3] ?? 0);
            if ($previewOnly) {
                if (count($sample) < 15) {
                    $sample[] = zcs_product_label($src) . ' → ' . zcs_product_label($rel) . " ($type)";
                }
            } else {
                ZenxCrossSellManager::addLink($src, $rel, $type, $sort, 'csv', false);
            }
            $ok++;
        }
        fclose($fh);
        if ($previewOnly) {
            $_SESSION['zenx_cs_csv_preview'] = ['ok' => $ok, 'bad' => $bad, 'sample' => $sample];
            zcs_redirect('tab=bulk');
        }
        unset($_SESSION['zenx_cs_csv_preview']);
        $messageStack->add_session("CSV import saved $ok link(s)" . ($bad ? ", skipped $bad row(s) with unknown/self products" : '') . '.', 'success');
        zcs_redirect('tab=bulk');
    }

    if ($action === 'copy_links') {
        $from = zcs_resolve((string)($_POST['copy_from'] ?? ''));
        $to = zcs_resolve((string)($_POST['copy_to'] ?? ''));
        if ($from <= 0 || $to <= 0 || $from === $to) {
            $messageStack->add_session('Pick two different products to copy links between.', 'error');
            zcs_redirect('tab=bulk');
        }
        $r = $db->Execute("SELECT related_id, relation_type, sort_order FROM $linksTable"
            . " WHERE products_id = $from AND status = 1");
        $n = 0;
        while (!$r->EOF) {
            if ((int)$r->fields['related_id'] !== $to
                && ZenxCrossSellManager::addLink($to, (int)$r->fields['related_id'],
                    (string)$r->fields['relation_type'], (int)$r->fields['sort_order'], 'manual', false)) $n++;
            $r->MoveNext();
        }
        $messageStack->add_session("Copied $n link(s) to " . zcs_product_label($to) . '.', 'success');
        zcs_redirect('tab=bulk');
    }

    if ($action === 'stats_reset') {
        $db->Execute("DELETE FROM $statsTable");
        $messageStack->add_session('Cross-sell stats cleared.', 'success');
        zcs_redirect('tab=stats');
    }

    if ($action === 'settings') {
        $boolKeys = ['ZENX_CROSS_SELL_ENABLED', 'ZENX_CROSS_SELL_ON_PRODUCT', 'ZENX_CROSS_SELL_ON_CART',
            'ZENX_CROSS_SELL_ON_CHECKOUT', 'ZENX_CROSS_SELL_MANUAL', 'ZENX_CROSS_SELL_FREQUENTLY',
            'ZENX_CROSS_SELL_PRODUCT_FALLBACK', 'ZENX_CROSS_SELL_CART_FALLBACK',
            'ZENX_CROSS_SELL_SHOW_PRICE', 'ZENX_CROSS_SELL_ADD_BUTTON', 'ZENX_CROSS_SELL_STATS'];
        foreach ($boolKeys as $key) {
            if (!isset($_POST[$key])) continue;
            $val = trim((string)$_POST[$key]) === 'true' ? 'true' : 'false';
            $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '$val',"
                . " last_modified = NOW() WHERE configuration_key = '$key'");
        }
        foreach (['ZENX_CROSS_SELL_PRODUCT_HEADING', 'ZENX_CROSS_SELL_CART_HEADING'] as $key) {
            if (!isset($_POST[$key])) continue;
            $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '"
                . zen_db_input(trim((string)$_POST[$key])) . "', last_modified = NOW()"
                . " WHERE configuration_key = '$key'");
        }
        $ints = ['ZENX_CROSS_SELL_PRODUCT_MAX' => [1, 24], 'ZENX_CROSS_SELL_CART_MAX' => [1, 24],
            'ZENX_CROSS_SELL_MIN_ORDERS' => [1, 100], 'ZENX_CROSS_SELL_LOOKBACK_DAYS' => [0, 3650],
            'ZENX_CROSS_SELL_COLUMNS' => [2, 6]];
        foreach ($ints as $key => [$lo, $hi]) {
            if (!isset($_POST[$key])) continue;
            $val = (string)min($hi, max($lo, (int)$_POST[$key]));
            $db->Execute("UPDATE " . TABLE_CONFIGURATION . " SET configuration_value = '$val',"
                . " last_modified = NOW() WHERE configuration_key = '$key'");
        }
        $messageStack->add_session('zenX Cross Sell settings saved.', 'success');
        zcs_redirect('tab=settings');
    }
}

?>
<!doctype html>
<html <?php echo HTML_PARAMS; ?>>
<head>
<?php require DIR_WS_INCLUDES . 'admin_html_head.php'; ?>
</head>
<body>
<?php require DIR_WS_INCLUDES . 'header.php';

// Dashboard counts.
$counts = ['total' => 0, 'manual' => 0, 'auto' => 0, 'sources' => 0];
$r = $db->Execute("SELECT COUNT(*) AS total,
        SUM(link_source = 'manual') AS manual,
        SUM(link_source = 'frequently_bought') AS auto,
        COUNT(DISTINCT products_id) AS sources FROM $linksTable");
if (!$r->EOF) {
    foreach ($counts as $k => $_) $counts[$k] = (int)($r->fields[$k] ?? 0);
}
$tabs = ['links' => 'Links', 'add' => 'Add Links', 'bulk' => 'Bulk Tools',
    'stats' => 'Stats', 'settings' => 'Settings'];
?>
<div class="container-fluid zenx-cs-admin">
  <h1 class="h3">zenX Cross Sell <small class="text-muted"><?= ZenxCrossSellManager::VERSION ?></small></h1>
  <p class="text-muted">Manual related/accessory/upsell links first, then frequently bought
     together from real orders. Shows on product pages and in the cart.</p>
  <div class="row g-3 mb-3">
    <?php foreach ([['Total links', $counts['total']], ['Manual links', $counts['manual']],
        ['Frequently-bought links', $counts['auto']], ['Products with links', $counts['sources']]] as [$label, $num]) { ?>
    <div class="col-6 col-md-3"><div class="card"><div class="card-body">
      <div class="h4 mb-0"><?= number_format($num) ?></div>
      <div class="text-muted small"><?= zcs_e($label) ?></div>
    </div></div></div>
    <?php } ?>
  </div>
  <ul class="nav nav-tabs mb-3">
    <?php foreach ($tabs as $key => $label) { ?>
    <li class="nav-item"><a class="nav-link<?= $tab === $key ? ' active' : '' ?>"
      href="<?= zcs_e(zen_href_link(FILENAME_ZENX_CROSS_SELL, 'tab=' . $key)) ?>"><?= zcs_e($label) ?></a></li>
    <?php } ?>
  </ul>

<?php if ($tab === 'links') {
    $where = ['1=1'];
    if ($q !== '') {
        $like = '%' . zen_db_input(str_replace(['%', '_'], ['\\%', '\\_'], $q)) . '%';
        $where[] = "(pd1.products_name LIKE '$like' OR pd2.products_name LIKE '$like'"
            . " OR p1.products_model LIKE '$like' OR p2.products_model LIKE '$like')";
    }
    if (in_array($typeFilter, ZenxCrossSellManager::TYPES, true)) $where[] = "l.relation_type = '$typeFilter'";
    if (in_array($sourceFilter, ['manual', 'frequently_bought', 'legacy', 'csv'], true)) {
        $where[] = "l.link_source = '$sourceFilter'";
    }
    if ($statusFilter === 'on') $where[] = 'l.status = 1';
    if ($statusFilter === 'off') $where[] = 'l.status = 0';
    $whereSql = implode(' AND ', $where);
    $fromSql = "FROM $linksTable l
        JOIN " . TABLE_PRODUCTS . " p1 ON p1.products_id = l.products_id
        JOIN " . TABLE_PRODUCTS . " p2 ON p2.products_id = l.related_id
        JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd1 ON pd1.products_id = p1.products_id AND pd1.language_id = $lang
        JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd2 ON pd2.products_id = p2.products_id AND pd2.language_id = $lang
        WHERE $whereSql";
    $r = $db->Execute("SELECT COUNT(*) AS c $fromSql");
    $total = $r->EOF ? 0 : (int)$r->fields['c'];
    $pages = max(1, (int)ceil($total / $perPage));
    if ($pageNum > $pages) $pageNum = $pages;
    $offset = ($pageNum - 1) * $perPage;
    $r = $db->Execute("SELECT l.*, pd1.products_name AS source_name, p1.products_model AS source_model,
            pd2.products_name AS related_name, p2.products_model AS related_model
        $fromSql ORDER BY pd1.products_name, l.sort_order, pd2.products_name
        LIMIT $perPage OFFSET $offset");
?>
  <form method="get" class="row g-2 mb-3">
    <input type="hidden" name="cmd" value="zenx_cross_sell">
    <input type="hidden" name="tab" value="links">
    <div class="col-md-4"><label class="form-label">Search product or model</label>
      <input class="form-control" name="q" value="<?= zcs_e($q) ?>"></div>
    <div class="col-md-2"><label class="form-label">Type</label>
      <select class="form-select" name="type">
        <option value="all">All types</option>
        <?php foreach (ZenxCrossSellManager::TYPES as $t) { ?>
        <option value="<?= $t ?>"<?= $typeFilter === $t ? ' selected' : '' ?>><?= ucfirst($t) ?></option>
        <?php } ?></select></div>
    <div class="col-md-2"><label class="form-label">Source</label>
      <select class="form-select" name="source">
        <option value="all">All sources</option>
        <?php foreach (['manual', 'frequently_bought', 'legacy', 'csv'] as $s) { ?>
        <option value="<?= $s ?>"<?= $sourceFilter === $s ? ' selected' : '' ?>><?= ucfirst(str_replace('_', ' ', $s)) ?></option>
        <?php } ?></select></div>
    <div class="col-md-2"><label class="form-label">Status</label>
      <select class="form-select" name="status">
        <option value="all">All</option>
        <option value="on"<?= $statusFilter === 'on' ? ' selected' : '' ?>>On</option>
        <option value="off"<?= $statusFilter === 'off' ? ' selected' : '' ?>>Off</option>
      </select></div>
    <div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary w-100">Find links</button></div>
  </form>
  <p class="text-muted"><?= number_format($total) ?> link(s) — page <?= $pageNum ?> of <?= $pages ?>.
     Edit type/sort/status, tick Delete, then Save page.</p>
  <form method="post" action="<?= zcs_e(zen_href_link(FILENAME_ZENX_CROSS_SELL, 'tab=links&action=links_update&page=' . $pageNum . ($q !== '' ? '&q=' . urlencode($q) : ''))) ?>">
    <input type="hidden" name="securityToken" value="<?= zcs_e($token) ?>">
    <div class="table-responsive"><table class="table table-striped align-middle">
      <thead><tr><th>Product</th><th>Shows</th><th>Type</th><th>Sort</th><th>Source</th><th>On</th><th>Delete</th></tr></thead>
      <tbody>
      <?php if ($r->EOF) { ?><tr><td colspan="7" class="text-muted">No links found. Add some on the Add Links tab, or generate frequently-bought links in Bulk Tools.</td></tr><?php } ?>
      <?php while (!$r->EOF) { $id = (int)$r->fields['cross_sell_id']; ?>
      <tr>
        <td><?= zcs_e($r->fields['source_name']) ?><div class="small text-muted"><?= zcs_e($r->fields['source_model']) ?></div></td>
        <td><?= zcs_e($r->fields['related_name']) ?><div class="small text-muted"><?= zcs_e($r->fields['related_model']) ?></div></td>
        <td><select class="form-select form-select-sm" name="row[<?= $id ?>][relation_type]">
          <?php foreach (ZenxCrossSellManager::TYPES as $t) { ?>
          <option value="<?= $t ?>"<?= $r->fields['relation_type'] === $t ? ' selected' : '' ?>><?= ucfirst($t) ?></option>
          <?php } ?></select></td>
        <td style="width:90px"><input class="form-control form-control-sm" type="number"
          name="row[<?= $id ?>][sort_order]" value="<?= (int)$r->fields['sort_order'] ?>"></td>
        <td><span class="badge text-bg-secondary"><?= zcs_e(str_replace('_', ' ', $r->fields['link_source'])) ?></span></td>
        <td><input class="form-check-input" type="checkbox" name="row[<?= $id ?>][status]" value="1"
          <?= $r->fields['status'] ? 'checked' : '' ?>></td>
        <td><input class="form-check-input" type="checkbox" name="delete[<?= $id ?>]" value="1"></td>
      </tr>
      <?php $r->MoveNext(); } ?>
      </tbody></table></div>
    <button class="btn btn-success">Save page</button>
    <?php if ($pages > 1) { ?>
    <span class="ms-3">
      <?php if ($pageNum > 1) { ?><a class="btn btn-outline-secondary btn-sm"
        href="<?= zcs_e(zen_href_link(FILENAME_ZENX_CROSS_SELL, 'tab=links&page=' . ($pageNum - 1) . '&q=' . urlencode($q) . '&type=' . $typeFilter . '&source=' . $sourceFilter . '&status=' . $statusFilter)) ?>">← Prev</a><?php } ?>
      <?php if ($pageNum < $pages) { ?><a class="btn btn-outline-secondary btn-sm"
        href="<?= zcs_e(zen_href_link(FILENAME_ZENX_CROSS_SELL, 'tab=links&page=' . ($pageNum + 1) . '&q=' . urlencode($q) . '&type=' . $typeFilter . '&source=' . $sourceFilter . '&status=' . $statusFilter)) ?>">Next →</a><?php } ?>
    </span>
    <?php } ?>
  </form>

<?php } elseif ($tab === 'add') { ?>
  <form method="post" action="<?= zcs_e(zen_href_link(FILENAME_ZENX_CROSS_SELL, 'tab=add&action=add_links')) ?>">
    <input type="hidden" name="securityToken" value="<?= zcs_e($token) ?>">
    <div class="row g-3">
      <div class="col-md-6">
        <label class="form-label">Product (search by name or model)</label>
        <input class="form-control zcs-search" data-target="zcs-source" autocomplete="off"
          placeholder="Start typing…">
        <div class="list-group zcs-results"></div>
        <label class="form-label mt-2">Source model or ID</label>
        <input class="form-control" id="zcs-source" name="source" required>
      </div>
      <div class="col-md-6">
        <label class="form-label">Show these products (search, tap to add)</label>
        <input class="form-control zcs-search" data-target="zcs-related" data-multi="1" autocomplete="off"
          placeholder="Start typing…">
        <div class="list-group zcs-results"></div>
        <label class="form-label mt-2">Related models or IDs (comma separated)</label>
        <input class="form-control" id="zcs-related" name="related" required>
      </div>
      <div class="col-md-3"><label class="form-label">Type</label>
        <select class="form-select" name="relation_type">
          <?php foreach (ZenxCrossSellManager::TYPES as $t) { ?>
          <option value="<?= $t ?>"><?= ucfirst($t) ?></option><?php } ?>
        </select></div>
      <div class="col-md-3"><label class="form-label">Sort order</label>
        <input class="form-control" type="number" name="sort_order" value="0">
        <div class="form-text">Lower shows first. Accessories sort before related at the same number.</div></div>
      <div class="col-md-6 d-flex align-items-end">
        <div class="form-check"><input class="form-check-input" type="checkbox" name="reciprocal" value="1" id="zcsRecip" checked>
        <label class="form-check-label" for="zcsRecip">Also link back (each related product shows this product too)</label></div>
      </div>
    </div>
    <button class="btn btn-success mt-3">Save links</button>
  </form>
  <script>
  document.querySelectorAll('.zcs-search').forEach(function(input){
    var box = input.nextElementSibling, timer = null;
    input.addEventListener('input', function(){
      clearTimeout(timer);
      var term = input.value.trim();
      if (term.length < 2) { box.innerHTML = ''; return; }
      timer = setTimeout(function(){
        fetch('<?= zcs_e(zen_href_link(FILENAME_ZENX_CROSS_SELL, 'action=search')) ?>&q=' + encodeURIComponent(term))
          .then(function(r){ return r.json(); })
          .then(function(rows){
            box.innerHTML = '';
            rows.forEach(function(row){
              var b = document.createElement('button');
              b.type = 'button'; b.className = 'list-group-item list-group-item-action';
              b.textContent = row.name + (row.model ? ' [' + row.model + ']' : '');
              b.addEventListener('click', function(){
                var target = document.getElementById(input.dataset.target);
                var value = row.model || String(row.id);
                if (input.dataset.multi) {
                  var parts = target.value.split(',').map(function(s){return s.trim();}).filter(Boolean);
                  if (parts.indexOf(value) === -1) parts.push(value);
                  target.value = parts.join(', ');
                } else { target.value = value; }
                box.innerHTML = ''; input.value = '';
              });
              box.appendChild(b);
            });
          });
      }, 250);
    });
  });
  </script>

<?php } elseif ($tab === 'bulk') {
    $preview = $_SESSION['zenx_cs_bulk_preview'] ?? null;
    $csvPreview = $_SESSION['zenx_cs_csv_preview'] ?? null;
    $legacyExists = ZenxCrossSellManager::tableExists($p . 'products_xsell');
?>
  <div class="row g-3">
    <div class="col-lg-6"><div class="card h-100"><div class="card-body">
      <h2 class="h5">Frequently bought together</h2>
      <p class="text-muted">Build links from real orders: products bought in the same
         order, top matches per product. Preview first — nothing writes until you apply.
         Manual links are never touched and always show first.</p>
      <?php if ($preview) { ?>
      <div class="alert alert-info">Preview: <strong><?= number_format($preview['count']) ?></strong>
        link(s) at min <?= (int)$preview['min'] ?> orders together, top <?= (int)$preview['per'] ?> per product.
        <?php if ($preview['sample']) { ?><ul class="mb-0 mt-2">
          <?php foreach ($preview['sample'] as $pair) { ?>
          <li><?= zcs_e(zcs_product_label($pair['products_id'])) ?> → <?= zcs_e(zcs_product_label($pair['related_id'])) ?>
            <span class="text-muted">(<?= (int)$pair['times'] ?> orders)</span></li>
          <?php } ?></ul><?php } ?>
      </div>
      <?php } ?>
      <form method="post" action="<?= zcs_e(zen_href_link(FILENAME_ZENX_CROSS_SELL, 'tab=bulk&action=bulk_frequently')) ?>">
        <input type="hidden" name="securityToken" value="<?= zcs_e($token) ?>">
        <div class="row g-2">
          <div class="col-6"><label class="form-label">Min orders together</label>
            <input class="form-control" type="number" name="min_orders" min="1" max="100"
              value="<?= (int)($preview['min'] ?? ZenxCrossSellManager::intSetting('ZENX_CROSS_SELL_MIN_ORDERS', 2, 1, 100)) ?>"></div>
          <div class="col-6"><label class="form-label">Top per product</label>
            <input class="form-control" type="number" name="per_product" min="1" max="24"
              value="<?= (int)($preview['per'] ?? 8) ?>"></div>
        </div>
        <button class="btn btn-outline-primary mt-3" name="preview" value="1">Preview</button>
        <button class="btn btn-success mt-3">Apply links</button>
      </form>
      <form method="post" class="mt-3" action="<?= zcs_e(zen_href_link(FILENAME_ZENX_CROSS_SELL, 'tab=bulk&action=bulk_delete_auto')) ?>"
        onsubmit="return confirm('Delete all auto-generated frequently-bought links? Manual links are kept.')">
        <input type="hidden" name="securityToken" value="<?= zcs_e($token) ?>">
        <button class="btn btn-outline-danger btn-sm">Delete auto-generated links</button>
      </form>
    </div></div></div>

    <div class="col-lg-6"><div class="card h-100"><div class="card-body">
      <h2 class="h5">CSV import / export</h2>
      <p class="text-muted">Columns: <code>source_model, related_model, relation_type, sort_order, status</code>.
         Models move between stores; IDs also work. Preview counts rows without writing.</p>
      <?php if ($csvPreview) { ?>
      <div class="alert alert-info">CSV preview: <strong><?= number_format($csvPreview['ok']) ?></strong> good row(s),
        <?= number_format($csvPreview['bad']) ?> skipped.
        <?php if ($csvPreview['sample']) { ?><ul class="mb-0 mt-2">
          <?php foreach ($csvPreview['sample'] as $line) { ?><li><?= zcs_e($line) ?></li><?php } ?>
        </ul><?php } ?></div>
      <?php } ?>
      <form method="post" enctype="multipart/form-data"
        action="<?= zcs_e(zen_href_link(FILENAME_ZENX_CROSS_SELL, 'tab=bulk&action=csv_import')) ?>">
        <input type="hidden" name="securityToken" value="<?= zcs_e($token) ?>">
        <input class="form-control" type="file" name="csv_file" accept=".csv" required>
        <button class="btn btn-outline-primary mt-3" name="preview" value="1">Preview CSV</button>
        <button class="btn btn-success mt-3">Import CSV</button>
      </form>
      <a class="btn btn-outline-secondary mt-3"
        href="<?= zcs_e(zen_href_link(FILENAME_ZENX_CROSS_SELL, 'action=csv_export')) ?>">Export links CSV</a>
    </div></div></div>

    <div class="col-lg-6"><div class="card h-100"><div class="card-body">
      <h2 class="h5">Legacy cross-sell import</h2>
      <p class="text-muted"><?= $legacyExists
        ? 'A legacy <code>products_xsell</code> table was found. Import copies its links in; the old table is left untouched.'
        : 'No legacy <code>products_xsell</code> table on this store — nothing to import.' ?></p>
      <form method="post" action="<?= zcs_e(zen_href_link(FILENAME_ZENX_CROSS_SELL, 'tab=bulk&action=legacy_import')) ?>">
        <input type="hidden" name="securityToken" value="<?= zcs_e($token) ?>">
        <button class="btn btn-primary"<?= $legacyExists ? '' : ' disabled' ?>>Import legacy links</button>
      </form>
    </div></div></div>

    <div class="col-lg-6"><div class="card h-100"><div class="card-body">
      <h2 class="h5">Copy links between products</h2>
      <p class="text-muted">Give a similar product the same recommendations (models or IDs).</p>
      <form method="post" action="<?= zcs_e(zen_href_link(FILENAME_ZENX_CROSS_SELL, 'tab=bulk&action=copy_links')) ?>">
        <input type="hidden" name="securityToken" value="<?= zcs_e($token) ?>">
        <div class="row g-2">
          <div class="col-6"><label class="form-label">Copy from</label>
            <input class="form-control" name="copy_from" required></div>
          <div class="col-6"><label class="form-label">Copy to</label>
            <input class="form-control" name="copy_to" required></div>
        </div>
        <button class="btn btn-primary mt-3">Copy links</button>
      </form>
    </div></div></div>
  </div>

<?php } elseif ($tab === 'stats') {
    $r = $db->Execute("SELECT s.*, pd.products_name, p.products_model
        FROM $statsTable s
        JOIN " . TABLE_PRODUCTS . " p ON p.products_id = s.related_id
        JOIN " . TABLE_PRODUCTS_DESCRIPTION . " pd
          ON pd.products_id = p.products_id AND pd.language_id = $lang
        ORDER BY s.adds DESC, s.clicks DESC, s.impressions DESC LIMIT 100");
?>
  <p class="text-muted">Top recommendations by adds, then clicks. Impressions count every
     section render, so treat them as relative, not exact shopper counts.</p>
  <div class="table-responsive"><table class="table table-striped align-middle">
    <thead><tr><th>Recommended product</th><th>Where</th><th>Shown</th><th>Clicks</th><th>Adds</th><th>Last seen</th></tr></thead>
    <tbody>
    <?php if ($r->EOF) { ?><tr><td colspan="6" class="text-muted">No stats yet — they build as shoppers see the sections.</td></tr><?php } ?>
    <?php while (!$r->EOF) { ?>
    <tr><td><?= zcs_e($r->fields['products_name']) ?>
        <div class="small text-muted"><?= zcs_e($r->fields['products_model']) ?></div></td>
      <td><?= zcs_e(ucfirst($r->fields['context'])) ?></td>
      <td><?= number_format((int)$r->fields['impressions']) ?></td>
      <td><?= number_format((int)$r->fields['clicks']) ?></td>
      <td><?= number_format((int)$r->fields['adds']) ?></td>
      <td><?= zcs_e($r->fields['last_seen']) ?></td></tr>
    <?php $r->MoveNext(); } ?>
    </tbody></table></div>
  <form method="post" action="<?= zcs_e(zen_href_link(FILENAME_ZENX_CROSS_SELL, 'tab=stats&action=stats_reset')) ?>"
    onsubmit="return confirm('Clear all cross-sell stats?')">
    <input type="hidden" name="securityToken" value="<?= zcs_e($token) ?>">
    <button class="btn btn-outline-danger btn-sm">Clear stats</button>
  </form>

<?php } elseif ($tab === 'settings') {
    $bool = static fn($key, $default = true) => ZenxCrossSellManager::enabled($key, $default);
    $text = static fn($key, $default = '') => ZenxCrossSellManager::setting($key, $default);
    // Sectioned layout (v1.0.1, same standard as zenX Quote settings):
    // layout only — same field names, same save handler, same values.
    $sections = [
        ['General', 'Turn the whole feature on or off.', [
            ['bool', 'ZENX_CROSS_SELL_ENABLED', 'Cross Sell enabled', true,
                'Master switch. Off hides every cross-sell section on the storefront.'],
        ]],
        ['Where it shows', 'Which pages get a recommendations section.', [
            ['bool', 'ZENX_CROSS_SELL_ON_PRODUCT', 'Show on product page', true,
                'Show recommendations under the product details.'],
            ['bool', 'ZENX_CROSS_SELL_ON_CART', 'Show on cart page', true,
                'Show recommendations on the shopping cart page.'],
            ['bool', 'ZENX_CROSS_SELL_ON_CHECKOUT', 'Show on checkout', false,
                'Off keeps checkout focused — most stores leave this off.'],
        ]],
        ['Recommendations', 'Where the suggested products come from, in order.', [
            ['bool', 'ZENX_CROSS_SELL_MANUAL', 'Use manual links first', true,
                'Links you add by hand on the Add Links tab show before automatic ones.'],
            ['bool', 'ZENX_CROSS_SELL_FREQUENTLY', 'Fill from frequently bought together', true,
                'Fill remaining spots from real order history — products customers bought together.'],
            ['int', 'ZENX_CROSS_SELL_MIN_ORDERS', 'Min orders together', [2, 1, 100],
                'Two products must appear together in at least this many orders to count as frequently bought.'],
            ['int', 'ZENX_CROSS_SELL_LOOKBACK_DAYS', 'Lookback days (0 = all)', [0, 0, 3650],
                'How far back order history is checked. 0 means all orders, ever.'],
            ['bool', 'ZENX_CROSS_SELL_PRODUCT_FALLBACK', 'Product page same-category fallback', false,
                'If a product has no links, fill its section with other products from the same category.'],
            ['bool', 'ZENX_CROSS_SELL_CART_FALLBACK', 'Cart same-category fallback', false,
                'Same fallback for the cart section when nothing else matches.'],
        ]],
        ['Display', 'Headings, how many cards, and what each card shows.', [
            ['text', 'ZENX_CROSS_SELL_PRODUCT_HEADING', 'Product page heading', 'You May Also Need',
                'Heading above the recommendations on product pages.'],
            ['text', 'ZENX_CROSS_SELL_CART_HEADING', 'Cart heading', 'Complete Your Order',
                'Heading above the recommendations on the cart page.'],
            ['int', 'ZENX_CROSS_SELL_PRODUCT_MAX', 'Product max items', [4, 1, 24],
                'Most cards shown on a product page.'],
            ['int', 'ZENX_CROSS_SELL_CART_MAX', 'Cart max items', [4, 1, 24],
                'Most cards shown on the cart page.'],
            ['int', 'ZENX_CROSS_SELL_COLUMNS', 'Columns (wide)', [4, 2, 6],
                'Cards per row on a wide screen. Narrow screens stack automatically.'],
            ['bool', 'ZENX_CROSS_SELL_SHOW_PRICE', 'Show price', true,
                'Show the price on each recommendation card.'],
            ['bool', 'ZENX_CROSS_SELL_ADD_BUTTON', 'Show Add to Cart button', true,
                'Add to Cart on each card. Products with options or call-for-price get Choose Options instead.'],
        ]],
        ['Stats', 'Impression, click and add tracking for the Stats tab.', [
            ['bool', 'ZENX_CROSS_SELL_STATS', 'Track stats', true,
                'Count how often recommendations are seen, clicked and added to cart.'],
        ]],
    ];
?>
<style>
.zenx-cs-admin .zcs-set-toolbar{display:flex;gap:14px;flex-wrap:wrap;align-items:end;margin:6px 0 14px}
.zenx-cs-admin .zcs-set-search{flex:1 1 280px}
.zenx-cs-admin .zcs-set-search label{font-weight:700;margin-bottom:4px}
.zenx-cs-admin .zcs-set-tools{display:flex;gap:8px}
.zenx-cs-admin .zcs-set-btn{background:#fff;color:#1b3a5c;border:1px solid #b9c9dc;font-weight:600}
.zenx-cs-admin .zcs-set-btn:hover{background:#e8eef5;color:#1b3a5c}
body.zenx-admin-skin.zenx-dark .zenx-cs-admin .zcs-set-btn,body.zenx-dark .zenx-cs-admin .zcs-set-btn{background:#2c3846;color:#e6edf5;border-color:#46566b}
body.zenx-admin-skin.zenx-dark .zenx-cs-admin .zcs-set-btn:hover,body.zenx-dark .zenx-cs-admin .zcs-set-btn:hover{background:#37465a;color:#fff}
.zenx-cs-admin .zcs-set-count{flex-basis:100%;margin:0;color:#64748b}
body.zenx-admin-skin.zenx-dark .zenx-cs-admin .zcs-set-count,body.zenx-dark .zenx-cs-admin .zcs-set-count{color:#9aa7b5}
.zenx-cs-admin .zcs-set-section{border:1px solid #dbe4ef;border-radius:10px;margin:0 0 14px;background:#fff}
body.zenx-admin-skin.zenx-dark .zenx-cs-admin .zcs-set-section,body.zenx-dark .zenx-cs-admin .zcs-set-section{background:#232b36;border-color:#333c48}
.zenx-cs-admin .zcs-set-section>summary{cursor:pointer;padding:14px 16px;list-style:none}
.zenx-cs-admin .zcs-set-section>summary::-webkit-details-marker{display:none}
.zenx-cs-admin .zcs-set-section>summary:before{content:"\25B8";display:inline-block;margin-right:8px;color:#2b6cb0;font-weight:700}
.zenx-cs-admin .zcs-set-section[open]>summary:before{content:"\25BE"}
.zenx-cs-admin .zcs-set-title{font-size:17px;font-weight:700}
.zenx-cs-admin .zcs-set-badge{display:inline-block;margin-left:10px;padding:1px 9px;border-radius:10px;background:#e8eef5;color:#1b3a5c;font-size:12px;font-weight:700;vertical-align:2px}
body.zenx-admin-skin.zenx-dark .zenx-cs-admin .zcs-set-badge,body.zenx-dark .zenx-cs-admin .zcs-set-badge{background:#2c3846;color:#c7d5e4}
.zenx-cs-admin .zcs-set-section-help{display:block;margin:4px 0 0 22px;color:#64748b;font-size:13px}
body.zenx-admin-skin.zenx-dark .zenx-cs-admin .zcs-set-section-help,body.zenx-dark .zenx-cs-admin .zcs-set-section-help{color:#9aa7b5}
.zenx-cs-admin .zcs-set-body{padding:2px 16px 14px}
.zenx-cs-admin .zcs-set-row{display:grid;grid-template-columns:minmax(220px,340px) 1fr;gap:8px 22px;padding:11px 0;border-bottom:1px solid #e8eef5;align-items:start}
body.zenx-admin-skin.zenx-dark .zenx-cs-admin .zcs-set-row,body.zenx-dark .zenx-cs-admin .zcs-set-row{border-color:#333c48}
.zenx-cs-admin .zcs-set-row:last-child{border-bottom:0}
.zenx-cs-admin .zcs-set-label label{margin:6px 0 2px;font-weight:600}
.zenx-cs-admin .zcs-set-help{display:block;color:#64748b;font-size:13px}
body.zenx-admin-skin.zenx-dark .zenx-cs-admin .zcs-set-help,body.zenx-dark .zenx-cs-admin .zcs-set-help{color:#9aa7b5}
.zenx-cs-admin .zcs-set-field select,.zenx-cs-admin .zcs-set-field input{max-width:420px}
.zenx-cs-admin .zcs-set-note{background:#eef5fc;border:1px solid #c9def2;border-radius:8px;padding:9px 12px;margin:0 0 14px}
body.zenx-admin-skin.zenx-dark .zenx-cs-admin .zcs-set-note,body.zenx-dark .zenx-cs-admin .zcs-set-note{background:#16222f;border-color:#2b4a68}
.zenx-cs-admin .zcs-set-savebar{position:sticky;bottom:0;z-index:20;display:flex;gap:14px;align-items:center;justify-content:space-between;flex-wrap:wrap;background:#fff;border-top:2px solid #dbe4ef;padding:12px 4px;margin-top:14px}
body.zenx-admin-skin.zenx-dark .zenx-cs-admin .zcs-set-savebar,body.zenx-dark .zenx-cs-admin .zcs-set-savebar{background:#1e242e;border-color:#333c48}
.zenx-cs-admin .zcs-set-dirty{color:#64748b;font-weight:600}
body.zenx-admin-skin.zenx-dark .zenx-cs-admin .zcs-set-dirty,body.zenx-dark .zenx-cs-admin .zcs-set-dirty{color:#9aa7b5}
.zenx-cs-admin .zcs-set-savebar.zcs-set-dirty-on{border-top-color:#d97706}
.zenx-cs-admin .zcs-set-savebar.zcs-set-dirty-on .zcs-set-dirty{color:#b45309}
body.zenx-admin-skin.zenx-dark .zenx-cs-admin .zcs-set-savebar.zcs-set-dirty-on .zcs-set-dirty,body.zenx-dark .zenx-cs-admin .zcs-set-savebar.zcs-set-dirty-on .zcs-set-dirty{color:#fbbf24}
@media(max-width:700px){
 .zenx-cs-admin .zcs-set-row{grid-template-columns:1fr;gap:2px}
 .zenx-cs-admin .zcs-set-section-help{margin-left:0}
 .zenx-cs-admin .zcs-set-body{padding:2px 10px 12px}
 .zenx-cs-admin .zcs-set-section>summary{padding:12px 10px}
}
</style>
<p>Start at the top and work down. Open a section to change it, or type in the
   search box to jump straight to a setting. Nothing changes until you press
   <strong>Save settings</strong>.</p>
<div class="zcs-set-toolbar">
  <div class="zcs-set-search">
    <label for="zcsSettingsSearch">Search settings</label>
    <input type="search" id="zcsSettingsSearch" class="form-control"
      placeholder="Try: cart, heading, frequently, columns…" autocomplete="off">
  </div>
  <div class="zcs-set-tools">
    <button type="button" class="btn btn-default btn-sm zcs-set-btn" id="zcsSettingsExpand">Expand all</button>
    <button type="button" class="btn btn-default btn-sm zcs-set-btn" id="zcsSettingsCollapse">Collapse all</button>
  </div>
  <p class="zcs-set-count" id="zcsSettingsCount" aria-live="polite"></p>
</div>
<p id="zcsSettingsNoResults" hidden>No settings match that search. Clear the search box to see everything again.</p>
<form method="post" id="zcsSettingsForm"
  action="<?= zcs_e(zen_href_link(FILENAME_ZENX_CROSS_SELL, 'tab=settings&action=settings')) ?>">
  <input type="hidden" name="securityToken" value="<?= zcs_e($token) ?>">
  <?php foreach ($sections as $i => [$title, $sectionHelp, $fields]) { ?>
  <details class="zcs-set-section"<?= $i === 0 ? ' open' : '' ?>>
    <summary><span class="zcs-set-title"><?= zcs_e($title) ?></span><span
      class="zcs-set-badge"><?= count($fields) ?> setting<?= count($fields) === 1 ? '' : 's' ?></span><span
      class="zcs-set-section-help"><?= zcs_e($sectionHelp) ?></span></summary>
    <div class="zcs-set-body">
      <?php foreach ($fields as [$kind, $key, $label, $default, $help]) { ?>
      <div class="zcs-set-row" data-search="<?= zcs_e(strtolower($title . ' ' . $label . ' ' . $help . ' ' . $key)) ?>">
        <div class="zcs-set-label"><label for="<?= $key ?>"><?= zcs_e($label) ?></label>
          <span class="zcs-set-help"><?= zcs_e($help) ?></span></div>
        <div class="zcs-set-field">
          <?php if ($kind === 'bool') { ?>
          <select class="form-select" id="<?= $key ?>" name="<?= $key ?>">
            <option value="true"<?= $bool($key, $default) ? ' selected' : '' ?>>Yes</option>
            <option value="false"<?= !$bool($key, $default) ? ' selected' : '' ?>>No</option>
          </select>
          <?php } elseif ($kind === 'int') { ?>
          <input class="form-control" type="number" id="<?= $key ?>" name="<?= $key ?>"
            min="<?= $default[1] ?>" max="<?= $default[2] ?>"
            value="<?= ZenxCrossSellManager::intSetting($key, $default[0], $default[1], $default[2]) ?>">
          <?php } else { ?>
          <input class="form-control" id="<?= $key ?>" name="<?= $key ?>"
            value="<?= zcs_e($text($key, $default)) ?>">
          <?php } ?>
        </div>
      </div>
      <?php } ?>
    </div>
  </details>
  <?php } ?>
  <p class="zcs-set-note">Out-of-stock / drop-ship products are still shown — quantity 0
     often means ships from vendor. Turn a link off on the Links tab to hide one product.</p>
  <div class="zcs-set-savebar" id="zcsSettingsSavebar">
    <span class="zcs-set-dirty" id="zcsSettingsDirty">No unsaved changes</span>
    <button class="btn btn-success">Save settings</button>
  </div>
</form>
<script>
(function () {
  var form = document.getElementById('zcsSettingsForm');
  if (!form) return;
  var search = document.getElementById('zcsSettingsSearch');
  var count = document.getElementById('zcsSettingsCount');
  var noResults = document.getElementById('zcsSettingsNoResults');
  var sections = Array.prototype.slice.call(form.querySelectorAll('.zcs-set-section'));
  var initialOpen = sections.map(function (s) { return s.open; });
  function applySearch() {
    var q = (search.value || '').trim().toLowerCase();
    var terms = q === '' ? [] : q.split(/\s+/);
    var matches = 0;
    sections.forEach(function (section, i) {
      var sectionMatches = 0;
      section.querySelectorAll('.zcs-set-row').forEach(function (row) {
        var hay = row.getAttribute('data-search') || '';
        var show = terms.every(function (t) { return hay.indexOf(t) !== -1; });
        row.style.display = show ? '' : 'none';
        if (show) { sectionMatches++; matches++; }
      });
      section.style.display = sectionMatches > 0 ? '' : 'none';
      section.open = terms.length > 0 ? sectionMatches > 0 : initialOpen[i];
    });
    count.textContent = terms.length === 0 ? '' :
      matches + (matches === 1 ? ' setting matches' : ' settings match');
    noResults.hidden = !(terms.length > 0 && matches === 0);
  }
  if (search) {
    search.addEventListener('input', applySearch);
    search.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') e.preventDefault();
    });
  }
  var expand = document.getElementById('zcsSettingsExpand');
  var collapse = document.getElementById('zcsSettingsCollapse');
  if (expand) expand.addEventListener('click', function () {
    sections.forEach(function (s) { s.open = true; });
  });
  if (collapse) collapse.addEventListener('click', function () {
    sections.forEach(function (s) { s.open = false; });
  });
  var saveBar = document.getElementById('zcsSettingsSavebar');
  var dirtyLabel = document.getElementById('zcsSettingsDirty');
  var inputs = Array.prototype.slice.call(form.querySelectorAll('[name^="ZENX_CROSS_SELL_"]'));
  var initial = inputs.map(function (el) { return el.value; });
  var submitting = false;
  function isDirty() {
    return inputs.some(function (el, i) { return el.value !== initial[i]; });
  }
  function refreshDirty() {
    var dirty = isDirty();
    dirtyLabel.textContent = dirty ? 'Unsaved changes — press Save settings' : 'No unsaved changes';
    saveBar.classList.toggle('zcs-set-dirty-on', dirty);
  }
  inputs.forEach(function (el) {
    el.addEventListener('input', refreshDirty);
    el.addEventListener('change', refreshDirty);
  });
  form.addEventListener('submit', function () { submitting = true; });
  window.addEventListener('beforeunload', function (e) {
    if (!submitting && isDirty()) {
      e.preventDefault();
      e.returnValue = '';
    }
  });
  refreshDirty();
})();
</script>
<?php } ?>
</div>
<?php require DIR_WS_INCLUDES . 'footer.php'; ?>
</body>
</html>
<?php require DIR_WS_INCLUDES . 'application_bottom.php'; ?>
