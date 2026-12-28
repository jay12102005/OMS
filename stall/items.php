<?php
// Super Admin: items, menus and counters - separately for each category (Garam / Namkeen / Ice) - are shared by all stalls. For every stall you pick the sellers who get the item (and its stock in that stall).
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/pl_report.php';
require_once __DIR__ . '/../includes/stall_menu.php';
$me = require_login(['super_admin', 'stall_admin']);
$stallMode = $me['role'] === 'stall_admin';   // Menu permission ON: a stall admin sees only the menu part, for his own stall
$msid = $stallMode ? (int)$me['stall_id'] : 0;   // menus.stall_id of the menus this page works on (0 = the Super Admin's menus)
if ($stallMode && !smk_can($me)) { flash(t('err.access_denied'), 'error'); redirect('stall/menu.php'); }
$mScope = menu_stall_ready() ? ' AND stall_id = ' . $msid : '';
$pdo = db();
// opening an item / menu for editing switches to its category
foreach (['edit' => 'items', 'menu_edit' => 'menus'] as $qk => $tb) if (isset($_GET[$qk])) {
    $cq = $pdo->prepare("SELECT category FROM $tb WHERE id = ? AND event_id = ?"); $cq->execute([(int)$_GET[$qk], ev()]); $cc0 = (string)$cq->fetchColumn();
    if (cat_valid($cc0)) $_GET['cat'] = $cc0;
}
if (isset($_POST['cat'])) $_GET['cat'] = $_POST['cat'];   // a form always acts on the category it was opened in
$stallCats = [];
if ($stallMode) {   // only the categories of his stall
    $stallCats = array_values(array_filter(stall_cats($msid), 'cat_valid'));
    if (!$stallCats) { flash(t('smk.no_cat'), 'error'); redirect('stall/menu.php'); }
    if (!isset($_GET['cat']) || !in_array($_GET['cat'], $stallCats, true)) $_GET['cat'] = $stallCats[0];
}
if (!$stallMode && bom_ready() && !isset($_GET['src_json']) && isset(bom_cats()[(string)($_GET['cat'] ?? $_SESSION['cat_items'] ?? '')])) {   // a BOM category (raw materials): its own small form and list
    $_SESSION['cat_items'] = (string)($_GET['cat'] ?? $_SESSION['cat_items']);
    require_once __DIR__ . '/../includes/bom.php'; bom_items_page($_SESSION['cat_items']); exit;
}
$cat = cat_pick('items', false, true);   // OFF categories can still get items
$catOn = cat_is_on($cat, $msid);
$isBc = cat_is_barcode($cat, $msid);   // Barcode system: no sellers, so a menu is only a list of items
$noServ = $isBc || !$catOn;      // an OFF category has no Serving either: its menu is also only a list of items

$stalls = $pdo->query("SELECT id, name FROM stalls WHERE event_id = " . ev() . " AND type = 'food' AND is_active = 1" . ($stallMode ? ' AND id = ' . $msid : '') . " ORDER BY name")->fetchAll();
$stalls = array_values(array_filter($stalls, fn($x) => stall_cat_ok((int)$x['id'], $cat)));   // a stall appears here only for the categories ticked for it (Stalls page)
$sellersBy = [];   // stall id => sellers
$q = $pdo->query("SELECT id, username, stall_id FROM users WHERE event_id = " . ev() . " AND role = 'seller' AND category = '$cat' AND is_active = 1 AND stall_id IS NOT NULL" . ($stallMode ? ' AND stall_id = ' . $msid : '') . " ORDER BY id");
$dnStalls = $noServ ? [] : array_column(array_filter($stalls, fn($x) => dn_on((int)$x['id'])), 'name', 'id');   // Order person Yes: such a stall needs no Serving in the menu
$noSell = $noServ || ($dnStalls && count($dnStalls) === count($stalls));   // nobody needs a Serving: the menu is only a list of items
foreach ($q->fetchAll() as $s) if (stall_cat_ok((int)$s['stall_id'], $cat) && !isset($dnStalls[(int)$s['stall_id']])) $sellersBy[(int)$s['stall_id']][] = $s;   // only the stalls this category is ticked for

// ---- "Add existing items": the OTHER active events, and the items of one of them (JSON for the popup) ----
$srcAll = active_events();   // Food: the other Food events; Book: the other Book events (items of a Food event are never offered to a Book event and the other way round)
if (section_ready()) { try { $sq = $pdo->prepare('SELECT * FROM events WHERE is_active = 1 AND section = ? ORDER BY id'); $sq->execute([is_book() ? 'book' : 'food']); $srcAll = $sq->fetchAll(); } catch (Throwable $e) { error_log('[OMS items src] ' . $e->getMessage()); } }
$srcEvents = array_values(array_filter($srcAll, fn($x) => (int)$x['id'] !== ev()));
$srcOk = function (int $sid) use ($srcEvents): bool { foreach ($srcEvents as $x) if ((int)$x['id'] === $sid) return true; return false; };
$srcCatName = function (string $k, ?string $nm): string { return ($nm !== null && trim($nm) !== '') ? $nm : (isset(CAT_DEFAULTS[$k]) ? t('cash.cat.' . $k) : $k); };
if (isset($_GET['src_json'])) {
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    $sid = (int)$_GET['src_json'];
    if (!$srcOk($sid)) { http_response_code(403); echo json_encode(['err' => 1]); exit; }
    $cats = [];   // the categories of the source event, in its own order
    try { $cq = $pdo->prepare('SELECT cat_key, name FROM categories WHERE event_id = ? ORDER BY sort_order, id'); $cq->execute([$sid]); foreach ($cq->fetchAll() as $r) $cats[$r['cat_key']] = $srcCatName($r['cat_key'], $r['name']); } catch (Throwable $e) { $cats = []; }
    if (!$cats) foreach (CAT_DEFAULTS as $k => $i) $cats[$k] = $srcCatName($k, null);
    $iq = $pdo->prepare('SELECT id, category, name, ' . (barcode_ready() ? 'barcode' : 'NULL AS barcode') . ', price, weight, pack_charge FROM items WHERE event_id = ? AND stock_only = 0 AND is_active = 1 ORDER BY ' . code_order_sql(''));
    $iq->execute([$sid]);
    $by = [];
    foreach ($iq->fetchAll() as $r) { if (!isset($cats[$r['category']])) $cats[$r['category']] = $srcCatName($r['category'], null); $by[$r['category']][] = ['id' => (int)$r['id'], 'name' => $r['name'], 'code' => (string)($r['barcode'] ?? ''), 'price' => money($r['price']), 'pack' => (float)$r['pack_charge'] > 0]; }
    $tc = []; $tnames = [];   // the categories of THIS event, and the item names already in each
    foreach (cat_all() as $k) { $tc[] = ['key' => $k, 'name' => cat_name($k)]; $tnames[$k] = []; }
    foreach ($pdo->query('SELECT category, name' . (barcode_ready() ? ', barcode' : ", '' AS barcode") . ' FROM items WHERE event_id = ' . ev() . ' AND stock_only = 0')->fetchAll() as $r) $tnames[$r['category']][] = mb_strtolower(trim($r['name'])) . '|' . mb_strtolower(trim((string)($r['barcode'] ?? '')));   // name + item number: the same name with another number is another pack size
    $tcodes = [];   // item numbers already used in this event (unique inside an event)
    if (barcode_ready()) foreach ($pdo->query('SELECT barcode FROM items WHERE event_id = ' . ev() . ' AND barcode IS NOT NULL AND barcode <> \'\'')->fetchAll(PDO::FETCH_COLUMN) as $c0) $tcodes[] = mb_strtolower((string)$c0);
    $out = [];
    foreach ($cats as $k => $nm) {
        if (empty($by[$k])) continue;
        $def = $cat; foreach ($tc as $x) if (mb_strtolower(trim($x['name'])) === mb_strtolower(trim($nm))) { $def = $x['key']; break; }   // same category name here: that one; else the category open now
        $out[] = ['key' => (string)$k, 'name' => $nm, 'def' => $def, 'items' => $by[$k]];
    }
    echo json_encode(['cats' => $out, 'tcats' => $tc, 'have' => (object)$tnames, 'codes' => $tcodes], JSON_UNESCAPED_UNICODE); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    if ($stallMode && !in_array($action, ['menu_save', 'menu_delete'], true)) { flash(t('err.access_denied'), 'error'); redirect('stall/items.php'); }
    $id = (int)($_POST['id'] ?? 0);
    $own = function (int $id) use ($pdo, $cat): bool { $st = $pdo->prepare('SELECT 1 FROM items WHERE id = ? AND event_id = ? AND stock_only = 0 AND category = ?'); $st->execute([$id, ev(), $cat]); return (bool)$st->fetchColumn(); };
    if ($action === 'save') {
        $name = trim($_POST['name'] ?? '');
        $price = $_POST['price'] ?? '';
        if (ctry_ready()) { $price = 0; if ($id > 0) { $pq = $pdo->prepare('SELECT price FROM items WHERE id = ? AND event_id = ?'); $pq->execute([$id, ev()]); $price = (float)$pq->fetchColumn(); } }   // the price is typed on Settings > Countries > Define sale price
        $weight = wt_on() ? ($_POST['weight'] ?? '') : '0';   // Book section: no weight
        $packOn = ($_POST['pack'] ?? '0') === '1'; $packRaw = $_POST['pack_charge'] ?? '';
        $pack = $packOn && is_numeric($packRaw) ? round((float)$packRaw, 2) : 0.0;
        $discRaw = trim((string)($_POST['discount_pct'] ?? '')); $disc = 0.0; $badDisc = false;   // Book stall: discount in percent replaces the packing charge
        if (is_book()) { if ($discRaw !== '') { if (is_numeric($discRaw) && $discRaw >= 0 && $discRaw <= 100) $disc = round((float)$discRaw, 2); else $badDisc = true; } }
        $barcode = trim(preg_replace('/\s+/', ' ', (string)($_POST['barcode'] ?? '')));   // item number / barcode, e.g. RE00-1
        $bcDup = false; $hasIsbn = is_book() && isbn_ready();
        $isbn = $hasIsbn ? trim(preg_replace('/\s+/', ' ', (string)($_POST['isbn'] ?? ''))) : '';   // Book stall: optional ISBN code, the Coupon Cashier can scan it like the barcode
        $isbnDup = false;
        if (barcode_ready() && $barcode !== '') { $d = $pdo->prepare('SELECT 1 FROM items WHERE event_id = ? AND (barcode = ?' . ($hasIsbn ? ' OR isbn = ?' : '') . ') AND id <> ?'); $d->execute($hasIsbn ? [ev(), $barcode, $barcode, $id] : [ev(), $barcode, $id]); $bcDup = (bool)$d->fetchColumn(); }   // a barcode is also not used as another item's ISBN
        if ($hasIsbn && $isbn !== '') { $d = $pdo->prepare('SELECT 1 FROM items WHERE event_id = ? AND (barcode = ? OR isbn = ?) AND id <> ?'); $d->execute([ev(), $isbn, $isbn, $id]); $isbnDup = (bool)$d->fetchColumn(); }
        $isbnSame = $hasIsbn && $isbn !== '' && strcasecmp($isbn, $barcode) === 0;
        $costRaw = trim((string)($_POST['cost_price'] ?? '')); $badCost = pl_ready() && $costRaw !== '' && (!is_numeric($costRaw) || $costRaw < 0 || $costRaw > 99999999);   // Book: cost price, optional (Profit / Loss report)
        $actRaw = trim((string)($_POST['actual_price'] ?? '')); $badAct = pl_ready() && pl_actual_ready() && $actRaw !== '' && (!is_numeric($actRaw) || $actRaw < 0 || $actRaw > 99999999);   // optional actual price (Profit / Loss report can be seen on it)
        $carry = ($_POST['carry'] ?? '0') === '1' ? 1 : 0;   // yes: yesterday's stall stock stays + one first assign only; no: stock starts from 0 every day
        $gIn = trim((string)($_POST['godown'] ?? ''));   // quantity for the godown (central stock); it never goes straight into a stall
        $badStock = $gIn !== '' && !preg_match('/^\d{1,9}$/', $gIn);
        $pIn = trim((string)($_POST['prediction'] ?? ''));   // stock prediction: a note for the super admin only, used nowhere else
        $badPred = $pIn !== '' && !preg_match('/^\d{1,9}$/', $pIn);
        if (barcode_ready() && $id === 0 && $barcode === '') flash(t('items.err_barcode'), 'error');
        elseif (barcode_ready() && str_len($barcode) > 60) flash(t('items.err_barcode_len'), 'error');
        elseif ($bcDup) flash(t('items.err_barcode_dup', ['code' => $barcode]), 'error');
        elseif ($hasIsbn && str_len($isbn) > 60) flash(t('items.err_isbn_len'), 'error');
        elseif ($isbnSame) flash(t('items.err_isbn_same'), 'error');
        elseif ($isbnDup) flash(t('items.err_barcode_dup', ['code' => $isbn]), 'error');
        elseif ($name === '' || str_len($name) > 150) flash(t('items.err_name'), 'error');
        elseif (!is_numeric($price) || $price < 0 || $price > 99999999) flash(t('items.err_price'), 'error');
        elseif ($badCost) flash(t('pl.err_cost'), 'error');
        elseif ($badAct) flash(t('pl.err_actual'), 'error');
        elseif (!is_numeric($weight) || $weight < 0 || $weight > 99999999 || (wt_on() && round((float)$weight, 2) <= 0)) flash(t('items.err_weight'), 'error');
        elseif ($badDisc) flash(t('items.err_disc'), 'error');
        elseif ($packOn && (!is_numeric($packRaw) || $packRaw <= 0 || $packRaw > 99999999)) flash(t('items.err_pack'), 'error');
        elseif ($badStock) flash(t('items.err_stock'), 'error');
        elseif ($badPred) flash(t('items.err_pred'), 'error');
        elseif ($id > 0 && !$own($id)) flash(t('err.access_denied'), 'error');
        else {
            $wasEdit = $id > 0; $stockMsg = '';
            $pdo->beginTransaction();
            try {
                if ($id > 0) {
                    if (wt_on()) { require_once __DIR__ . '/../includes/mfg.php'; mfg_pack_weight($pdo, $id, (float)$weight); }
                    $pdo->prepare('UPDATE items SET name=?, ' . (ctry_ready() ? '' : 'price=?, ') . 'weight=?, pack_charge=? WHERE id=? AND event_id = ? AND stock_only = 0')->execute(array_merge([$name], ctry_ready() ? [] : [$price], [$weight, $pack, $id, ev()]));
                    if (is_book() && disc_ready()) $pdo->prepare('UPDATE items SET discount_pct = ? WHERE id = ? AND event_id = ? AND stock_only = 0')->execute([$disc, $id, ev()]);
                    if (pl_ready()) $pdo->prepare('UPDATE items SET cost_price = ? WHERE id = ? AND event_id = ? AND stock_only = 0')->execute([$costRaw === '' ? null : round((float)$costRaw, 2), $id, ev()]);
                    if (pl_ready() && pl_actual_ready()) $pdo->prepare('UPDATE items SET actual_price = ? WHERE id = ? AND event_id = ? AND stock_only = 0')->execute([$actRaw === '' ? null : round((float)$actRaw, 2), $id, ev()]);
                    if (carry_ready()) $pdo->prepare('UPDATE items SET carry_forward = ? WHERE id = ? AND event_id = ? AND stock_only = 0')->execute([$carry, $id, ev()]);
                    if (barcode_ready()) $pdo->prepare('UPDATE items SET barcode = ? WHERE id = ? AND event_id = ? AND stock_only = 0')->execute([$barcode === '' ? null : $barcode, $id, ev()]);
                    if ($hasIsbn) $pdo->prepare('UPDATE items SET isbn = ? WHERE id = ? AND event_id = ? AND stock_only = 0')->execute([$isbn === '' ? null : $isbn, $id, ev()]);
                    if (pred_ready()) $pdo->prepare('UPDATE items SET stock_prediction = ? WHERE id = ? AND event_id = ? AND stock_only = 0')->execute([$pIn === '' ? null : (int)$pIn, $id, ev()]);
                    flash(t('items.updated'));
                } else {
                    $pdo->prepare('INSERT INTO items (event_id, category, stall_id, name, price, weight, pack_charge) VALUES (?,?,NULL,?,?,?,?)')->execute([ev(), $cat, $name, $price, $weight, $pack]);
                    $id = (int)$pdo->lastInsertId();
                    if (is_book() && disc_ready()) $pdo->prepare('UPDATE items SET discount_pct = ? WHERE id = ?')->execute([$disc, $id]);
                    if (pl_ready() && $costRaw !== '') $pdo->prepare('UPDATE items SET cost_price = ? WHERE id = ?')->execute([round((float)$costRaw, 2), $id]);
                    if (pl_ready() && pl_actual_ready() && $actRaw !== '') $pdo->prepare('UPDATE items SET actual_price = ? WHERE id = ?')->execute([round((float)$actRaw, 2), $id]);
                    if (carry_ready()) $pdo->prepare('UPDATE items SET carry_forward = ? WHERE id = ?')->execute([$carry, $id]);
                    if (barcode_ready()) $pdo->prepare('UPDATE items SET barcode = ? WHERE id = ?')->execute([$barcode, $id]);
                    if ($hasIsbn && $isbn !== '') $pdo->prepare('UPDATE items SET isbn = ? WHERE id = ?')->execute([$isbn, $id]);
                    if (pred_ready() && $pIn !== '') $pdo->prepare('UPDATE items SET stock_prediction = ? WHERE id = ?')->execute([(int)$pIn, $id]);
                    flash(t('items.added') . (ctry_ready() ? ' ' . t(mp_ready() && !empty($_POST['multi_price']) ? 'mp.added_hint' : 'cp.added_hint') : ''));
                }
                if (mp_ready()) $pdo->prepare('UPDATE items SET multi_price = ? WHERE id = ? AND event_id = ?')->execute([empty($_POST['multi_price']) ? 0 : 1, $id, ev()]);
                $up = $pdo->prepare('INSERT IGNORE INTO stall_items (item_id, stall_id, stock) VALUES (?,?,0)');   // every stall has a stock row; its stock comes only from dispatched stock orders
                foreach ($stalls as $s) $up->execute([$id, (int)$s['id']]);
                if ($wasEdit) {   // EDIT: the number written is the new godown stock (100 -> 50 written = 50); an empty box or an unchanged number leaves the stock as it is
                    // godown_was = the stock the form showed when it was opened. Stock may have moved since then (orders of the stalls, stock added by the Godown admin):
                    // only the DIFFERENCE typed by the admin is applied, so saving e.g. a new price never brings an old stock number back
                    $gWas = trim((string)($_POST['godown_was'] ?? '')); $gKey = (string)($_POST['godown_key'] ?? ''); $gOnce = in_array($gKey, $_SESSION['gdw_keys'] ?? [], true);
                    $_SESSION['gdw_keys'] = array_values(array_diff($_SESSION['gdw_keys'] ?? [], [$gKey]));   // one-time key: a double click can not apply the difference twice
                    if ($gOnce && $gIn !== '' && preg_match('/^-?\d{1,9}$/', $gWas) && (int)$gIn !== (int)$gWas) {
                        $cur = $pdo->prepare('SELECT warehouse_stock FROM items WHERE id = ? AND event_id = ? AND stock_only = 0 FOR UPDATE'); $cur->execute([$id, ev()]); $was = (int)$cur->fetchColumn();
                        $gNew = max(0, $was + (int)$gIn - (int)$gWas);
                        if ($was !== $gNew) { $pdo->prepare('UPDATE items SET warehouse_stock = ? WHERE id = ? AND event_id = ? AND stock_only = 0')->execute([$gNew, $id, ev()]); wh_log($pdo, $id, $gNew - $was, 'in'); require_once __DIR__ . '/../includes/mfg.php'; mfg_pack_stock($pdo, $id, $gNew - $was); $stockMsg = t('items.stock_set', ['new' => number_format($gNew), 'old' => number_format($was)]); }
                    }
                } elseif ($gIn !== '' && (int)$gIn > 0) { $pdo->prepare('UPDATE items SET warehouse_stock = warehouse_stock + ? WHERE id = ? AND event_id = ? AND stock_only = 0')->execute([(int)$gIn, $id, ev()]); wh_log($pdo, $id, (int)$gIn, 'in'); }   // NEW item: its first godown stock
                $pdo->commit(); if ($stockMsg !== '') flash($stockMsg);
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS items] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
        }
    } elseif ($action === 'copy_items') {   // copies (NOT links) the picked items of another active event into this event: afterwards they are completely separate
        $srcId = (int)($_POST['src'] ?? 0);
        $pick = []; foreach ((array)($_POST['items'] ?? []) as $v) { $v = (int)$v; if ($v > 0 && !in_array($v, $pick, true)) $pick[] = $v; }
        $map = (array)($_POST['map'] ?? []);
        if (!$srcOk($srcId)) flash(t('items.copy_err_event'), 'error');
        elseif (!$pick) flash(t('items.copy_err_none'), 'error');
        else {
            $rq = $pdo->prepare('SELECT * FROM items WHERE event_id = ? AND stock_only = 0 AND is_active = 1 AND id IN (' . implode(',', array_fill(0, count($pick), '?')) . ') ORDER BY ' . code_order_sql(''));   // only items of THAT event
            $rq->execute(array_merge([$srcId], $pick)); $rows = $rq->fetchAll();
            $have = [];   // items already in this event, per category: the SAME NAME *and* the same item number (barcode). The same name with another number is another pack size / price (e.g. "Sev" 250 g and 500 g) and is copied.
            foreach ($pdo->query('SELECT category, name' . (barcode_ready() ? ', barcode' : ", '' AS barcode") . ' FROM items WHERE event_id = ' . ev() . ' AND stock_only = 0')->fetchAll() as $r) $have[$r['category']][mb_strtolower(trim($r['name'])) . '|' . mb_strtolower(trim((string)($r['barcode'] ?? '')))] = true;
            $codes = [];   // item numbers (barcodes) already used in this event: unique inside an event
            if (barcode_ready()) foreach ($pdo->query('SELECT barcode FROM items WHERE event_id = ' . ev() . ' AND barcode IS NOT NULL AND barcode <> \'\'')->fetchAll(PDO::FETCH_COLUMN) as $c0) $codes[mb_strtolower((string)$c0)] = true;
            $cpIsbn = is_book() && isbn_ready();   // Book: the ISBN code is copied together with the barcode
            if ($cpIsbn) foreach ($pdo->query('SELECT isbn FROM items WHERE event_id = ' . ev() . ' AND isbn IS NOT NULL AND isbn <> \'\'')->fetchAll(PDO::FETCH_COLUMN) as $c1) $codes[mb_strtolower((string)$c1)] = true;   // barcode and ISBN must not repeat inside an event
            $stallsFor = [];   // food stalls of this event that work with a category: each gets a stock row (0) like a normally added item
            $allStalls = $pdo->query("SELECT id FROM stalls WHERE event_id = " . ev() . " AND type = 'food' AND is_active = 1")->fetchAll(PDO::FETCH_COLUMN);
            $cols = ['event_id', 'category', 'stall_id', 'name', 'price', 'weight', 'pack_charge']; if (barcode_ready()) $cols[] = 'barcode'; if ($cpIsbn) $cols[] = 'isbn'; if (carry_ready()) $cols[] = 'carry_forward';
            $ins = $pdo->prepare('INSERT INTO items (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
            $rowIns = $pdo->prepare('INSERT IGNORE INTO stall_items (item_id, stall_id, stock) VALUES (?,?,0)');
            $added = 0; $perCat = []; $skipName = []; $skipCode = [];
            $pdo->beginTransaction();
            try {
                foreach ($rows as $r) {
                    $tc = (string)($map[$r['category']] ?? ''); if (!cat_valid($tc)) $tc = $cat;   // a category of this event; else the one open now
                    $bc = trim((string)($r['barcode'] ?? '')); $nk = mb_strtolower(trim($r['name'])) . '|' . mb_strtolower($bc);
                    if (isset($have[$tc][$nk])) { $skipName[] = $r['name']; continue; }
                    if ($bc !== '' && isset($codes[mb_strtolower($bc)])) { $skipCode[] = $r['name'] . ' (' . $bc . ')'; continue; }
                    $v = [ev(), $tc, null, $r['name'], $r['price'], $r['weight'], $r['pack_charge']];
                    if (barcode_ready()) $v[] = $bc === '' ? null : $bc;
                    $isb = $cpIsbn ? trim((string)($r['isbn'] ?? '')) : '';
                    if ($isb !== '' && (isset($codes[mb_strtolower($isb)]) || strcasecmp($isb, $bc) === 0)) $isb = '';   // this ISBN is already used here: the item is still copied, without it
                    if ($cpIsbn) $v[] = $isb === '' ? null : $isb;
                    if (carry_ready()) $v[] = (int)($r['carry_forward'] ?? 1);
                    $ins->execute($v); $nid = (int)$pdo->lastInsertId();
                    if (mp_ready() && !empty($r['multi_price'])) { $pdo->prepare('UPDATE items SET multi_price = 1 WHERE id = ?')->execute([$nid]); $pdo->prepare('INSERT INTO item_multi_prices (item_id, country_id, price, sort_order) SELECT ?, 0, price, sort_order FROM item_multi_prices WHERE item_id = ? AND country_id = 0')->execute([$nid, (int)$r['id']]); }   // its other prices too   // a NEW item with its own id: no link to the source item (godown stock starts at 0)
                    if (!isset($stallsFor[$tc])) $stallsFor[$tc] = array_values(array_filter($allStalls, fn($sid3) => stall_cat_ok((int)$sid3, $tc)));
                    foreach ($stallsFor[$tc] as $sid3) $rowIns->execute([$nid, (int)$sid3]);
                    $have[$tc][$nk] = true; if ($bc !== '') $codes[mb_strtolower($bc)] = true; if ($isb !== '') $codes[mb_strtolower($isb)] = true;
                    $added++; $perCat[$tc] = ($perCat[$tc] ?? 0) + 1;
                }
                $pdo->commit();
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS items copy] ' . $e->getMessage()); $added = -1; }
            if ($added < 0) flash(t('api.server'), 'error');
            else {
                $se = event_row($srcId); $parts = [];
                foreach ($perCat as $k3 => $n3) $parts[] = cat_name($k3) . ': ' . $n3;
                $msg = $added ? t('items.copy_done', ['n' => $added, 'ev' => (string)($se['name'] ?? ''), 'cats' => implode(', ', $parts)]) : '';
                $lim = fn(array $a) => implode(', ', array_slice($a, 0, 6)) . (count($a) > 6 ? ' …' : '');
                if ($skipName) $msg .= ($msg ? ' ' : '') . t('items.copy_skip_name', ['n' => count($skipName), 'names' => $lim($skipName)]);
                if ($skipCode) $msg .= ($msg ? ' ' : '') . t('items.copy_skip_code', ['n' => count($skipCode), 'names' => $lim($skipCode)]);
                flash($msg !== '' ? $msg : t('items.copy_err_none'), $added ? 'success' : 'error');
            }
        }
    } elseif ($action === 'restock') {   // quantity added by the super admin goes to the godown (stock manager); stall admins order it from there
        $add = $_POST['add'] ?? '';
        if (!preg_match('/^\d{1,7}$/', (string)$add) || (int)$add < 1) flash(t('items.err_restock'), 'error');
        elseif (!$own($id)) flash(t('err.access_denied'), 'error');
        else { $pdo->beginTransaction(); $pdo->prepare('UPDATE items SET warehouse_stock = warehouse_stock + ? WHERE id = ? AND event_id = ?')->execute([(int)$add, $id, ev()]); wh_log($pdo, $id, (int)$add, 'in'); require_once __DIR__ . '/../includes/mfg.php'; mfg_pack_stock($pdo, $id, (int)$add); $pdo->commit(); flash(t('items.restocked', ['n' => (int)$add])); }
    } elseif ($action === 'menu_save') {
        $mid = (int)($_POST['menu_id'] ?? 0);
        $today = business_date();
        $d = trim((string)($_POST['menu_date'] ?? ''));
        $dt = DateTime::createFromFormat('Y-m-d', $d);
        $pick = [];
        foreach ((array)($_POST['menu_items'] ?? []) as $v) { $v = (int)$v; if ($v > 0 && !in_array($v, $pick, true)) $pick[] = $v; }
        $ok = $pdo->prepare('SELECT COUNT(*) FROM items WHERE event_id = ' . ev() . ' AND stock_only = 0 AND category = \'' . $cat . '\' AND is_active = 1 AND id IN (' . ($pick ? implode(',', array_fill(0, count($pick), '?')) : '0') . ')');
        $ok->execute($pick);
        if ($mid > 0) {   // editing: the date stays, only today/future menus can be changed
            $cur = $pdo->prepare('SELECT menu_date FROM menus WHERE id = ? AND event_id = ? AND category = ?' . $mScope); $cur->execute([$mid, ev(), $cat]); $d = (string)$cur->fetchColumn();
            if ($d === '' || $d < $today) { flash(t('menu.err_past'), 'error'); redirect('stall/items.php'); }
        } elseif (!$dt || $dt->format('Y-m-d') !== $d || $d < $today || $d > date('Y-m-d', strtotime($today . ' +1 year'))) { flash(t('menu.err_date'), 'error'); redirect('stall/items.php'); }
        $dates = [$d];   // DATE RANGE: the same menu is created for every day from "date" to "to date" (a day that already has a menu is skipped)
        if ($mid === 0 && ($_POST['menu_mode'] ?? '') === 'range') {
            $d2 = trim((string)($_POST['menu_date_to'] ?? '')); $dt2 = DateTime::createFromFormat('Y-m-d', $d2);
            if (!$dt2 || $dt2->format('Y-m-d') !== $d2 || $d2 < $d || $d2 > date('Y-m-d', strtotime($today . ' +2 year'))) { flash(t('menu.err_range'), 'error'); redirect('stall/items.php'); }
            $span = (int)round((strtotime($d2) - strtotime($d)) / 86400) + 1;
            if ($span > 366) { flash(t('menu.err_range_max'), 'error'); redirect('stall/items.php'); }
            $dates = []; for ($k = 0; $k < $span; $k++) $dates[] = date('Y-m-d', strtotime($d . ' +' . $k . ' day'));
        }
        if (!$pick || (int)$ok->fetchColumn() !== count($pick)) { flash(t('menu.err_items'), 'error'); redirect('stall/items.php' . ($mid ? '?menu_edit=' . $mid : '')); }
        // sellers of every picked item for that day (only active sellers of a stall are accepted; at least one per item)
        $allowedSellers = [];
        foreach ($sellersBy as $sid2 => $list) foreach ($list as $se) $allowedSellers[(int)$se['id']] = (int)$sid2;
        $unameById = []; foreach ($sellersBy as $list0) foreach ($list0 as $se0) $unameById[(int)$se0['id']] = $se0['username'];
        $mSell = []; $mCnt = []; $itemNames = array_column($pdo->query('SELECT id, name FROM items WHERE event_id = ' . ev())->fetchAll(), 'name', 'id');
        foreach ($pick as $iid2) {
            if ($noSell) { $mSell[$iid2] = []; continue; }   // Barcode system / OFF category: no sellers / counters
            $m = array_values(array_unique(array_filter(array_map('intval', (array)(($_POST['menu_sellers'] ?? [])[$iid2] ?? [])), fn($x) => isset($allowedSellers[$x]))));
            if (!$m && $dnStalls) { $mSell[$iid2] = []; continue; }   // only for the stalls with an Order person
            if (!$m) { flash(t('menu.err_sellers', ['name' => $itemNames[$iid2] ?? $iid2]), 'error'); redirect('stall/items.php' . ($mid ? '?menu_edit=' . $mid : '')); }
            foreach ($m as $sellerId) {   // every chosen seller needs a counter (1-20) for this item
                $c = (int)((($_POST['menu_counters'] ?? [])[$iid2] ?? [])[$sellerId] ?? 0);
                if ($c < 1 || $c > MAX_COUNTER) { flash(t('menu.err_counter', ['name' => $itemNames[$iid2] ?? $iid2, 'seller' => $unameById[$sellerId] ?? $sellerId]), 'error'); redirect('stall/items.php' . ($mid ? '?menu_edit=' . $mid : '')); }
                $mCnt[$iid2][$sellerId] = $c;
            }
            $mSell[$iid2] = $m;
        }
        $combos = []; $comboErr = '';   // Book section: combo groups of this menu (name, pick N, discount %, items, compulsory items); every item must be in the menu; one item may be in SEVERAL groups
        if (is_book() && combo_ready()) {
            foreach ((array)($_POST['combos'] ?? []) as $cb) {
                $cn = trim((string)($cb['name'] ?? '')); $cd = str_replace(',', '.', digits_ascii(trim((string)($cb['disc'] ?? '')))); $cp = (int)digits_ascii((string)($cb['pick'] ?? '')); $ci = [];
                foreach ((array)($cb['items'] ?? []) as $v) { $v = (int)$v; if ($v > 0) $ci[$v] = 1; }
                $sq = []; foreach (explode(',', is_string($cb['seq'] ?? null) ? $cb['seq'] : '') as $v) if (isset($ci[(int)$v])) $sq[(int)$v] = 1;   $ci = $sq + $ci;   // the sequence in which the items were ticked
                if ($cn === '' && !$ci) continue;   // an empty block is ignored
                if ($cn === '' || str_len($cn) > 100) { $comboErr = t('combo.err_name'); break; }
                if ($cp < 2 || $cp > 999) { $comboErr = t('combo.err_pick', ['name' => $cn]); break; }
                if ($cd !== '' && !(is_numeric($cd) && $cd >= 0 && $cd <= 100)) { $comboErr = t('items.err_disc'); break; }
                if (!$ci) { $comboErr = t('combo.err_items', ['name' => $cn]); break; }
                foreach ($ci as $iid5 => $q5) {
                    if (!in_array($iid5, $pick, true)) { $comboErr = t('combo.err_notmenu', ['name' => $cn]); break 2; }
                }
                $lim = []; foreach ($ci as $iid6 => $q6) { $lv = trim(digits_ascii((string)(($cb['cnt'] ?? [])[$iid6] ?? ''))); if ($lv === '') continue; if (!ctype_digit($lv) || (int)$lv < 1 || (int)$lv > 999999) { $comboErr = t('combo.err_count', ['name' => $cn]); break 2; } $lim[$iid6] = (int)$lv; }
                $all = !empty($cb['all']); $rq = []; if (combo_req_ready()) foreach ($ci as $iid7 => $q7) if ($all || !empty(($cb['req'] ?? [])[$iid7])) $rq[$iid7] = 1;
                if (count($rq) > $cp) { $comboErr = t('combo.err_req', ['name' => $cn, 'n' => count($rq)]); break; }   // the compulsory items must fit into one combo
                $combos[] = ['name' => $cn, 'disc' => $cd === '' ? 0.0 : round((float)$cd, 2), 'pick' => $cp, 'items' => $ci, 'limits' => $lim, 'all' => $all, 'selall' => ($cb['selall'] ?? '') === '1', 'req' => $rq];
            }
            if ($comboErr !== '') { flash($comboErr, 'error'); redirect('stall/items.php' . ($mid ? '?menu_edit=' . $mid : '') . '#menuBox'); }
        }
        if ($mid > 0 && ($blk = menu_removal_block(menu_group_ids($mid, $cat, $today), $pick))) { flash(t('menu.err_pending', ['name' => $blk[0], 'n' => $blk[1]]), 'error'); redirect('stall/items.php?menu_edit=' . $mid . '#menuBox'); }   // paid packets of a removed item would have nobody to deliver them
        $allSel = []; foreach ($mSell as $l0) foreach ($l0 as $x0) $allSel[] = (int)$x0;
        if ($mid > 0 && !$stallMode) {   // the Super Admin edits a menu: he cannot take over a stall that made its own menu on one of its days
            foreach (menu_group_ids($mid, $cat, $today) as $g0) { $gd = $pdo->prepare('SELECT menu_date FROM menus WHERE id = ?'); $gd->execute([$g0]); if (($b0 = smk_day_blocked($cat, (string)$gd->fetchColumn(), 0, $noServ, $allSel))) { flash(t($b0[0], $b0[1]), 'error'); redirect('stall/items.php?menu_edit=' . $mid . '#menuBox'); } }
        }
        foreach ($dnStalls as $ds => $dn0) stall_rows_ensure((int)$ds);   // stock rows (a chosen Serving makes them for the other stalls)
        $pdo->beginTransaction();
        try {
            $cOk = menu_counter_ready();
            $ins = $pdo->prepare('INSERT INTO menu_items (menu_id, item_id, sort_order) VALUES (?,?,?)');
            $insS = $pdo->prepare($cOk ? 'INSERT INTO menu_item_sellers (menu_id, item_id, seller_id, counter) VALUES (?,?,?,?)' : 'INSERT INTO menu_item_sellers (menu_id, item_id, seller_id) VALUES (?,?,?)');
            $row = $pdo->prepare('INSERT IGNORE INTO stall_items (item_id, stall_id, stock) VALUES (?,?,0)');   // the stall of a chosen seller must have a stock row for the item
            $fill = function (int $menuId) use ($pick, $mSell, $mCnt, $cOk, $ins, $insS, $row, $allowedSellers, $combos, $pdo) {
                foreach ($pick as $n => $iid2) $ins->execute([$menuId, $iid2, $n + 1]);
                foreach ($combos as $k5 => $cb5) {
                    $pdo->prepare('INSERT INTO menu_combos (menu_id, name, discount_pct, pick_count, sort_order' . (combo_req_ready() ? ', all_required' : '') . (combo_selall_ready() ? ', select_all' : '') . ') VALUES (?,?,?,?,?' . (combo_req_ready() ? ',?' : '') . (combo_selall_ready() ? ',?' : '') . ')')->execute(array_merge([$menuId, $cb5['name'], $cb5['disc'], $cb5['pick'], $k5 + 1], combo_req_ready() ? [$cb5['all'] ? 1 : 0] : [], combo_selall_ready() ? [$cb5['selall'] ? 1 : 0] : [])); $cid5 = (int)$pdo->lastInsertId();
                    $sq5 = 0; foreach ($cb5['items'] as $iid5 => $q5) { $sq5++; $cols5 = ['combo_id', 'item_id', 'qty']; $vals5 = [$cid5, $iid5, $q5]; if (combo_limit_ready()) { $cols5[] = 'qty_limit'; $vals5[] = $cb5['limits'][$iid5] ?? null; } if (combo_seq_ready()) { $cols5[] = 'sort_order'; $vals5[] = $sq5; } if (combo_req_ready()) { $cols5[] = 'required'; $vals5[] = isset($cb5['req'][$iid5]) && !$cb5['all'] ? 1 : 0; } $pdo->prepare('INSERT INTO menu_combo_items (' . implode(',', $cols5) . ') VALUES (' . implode(',', array_fill(0, count($cols5), '?')) . ')')->execute($vals5); }
                }
                foreach ($mSell as $iid2 => $list) foreach ($list as $sellerId) { $insS->execute($cOk ? [$menuId, $iid2, $sellerId, $mCnt[$iid2][$sellerId]] : [$menuId, $iid2, $sellerId]); $row->execute([$iid2, $allowedSellers[$sellerId]]); }
            };
            if ($mid === 0) {
                $ex = $pdo->prepare('SELECT id FROM menus WHERE event_id = ? AND category = ? AND menu_date = ?' . $mScope); $made = 0; $skipped = 0; $madeIds = []; $blkMsg = '';
                foreach ($dates as $dd) {
                    $ex->execute([ev(), $cat, $dd]);
                    if ($ex->fetchColumn()) { $skipped++; continue; }
                    if (($b1 = smk_day_blocked($cat, $dd, $msid, $noServ, $allSel))) { $skipped++; if ($blkMsg === '') $blkMsg = t($b1[0], $b1[1]); continue; }   // the other side (Super Admin / stall) already made the menu of that day
                    if (menu_stall_ready()) $pdo->prepare('INSERT INTO menus (event_id, category, stall_id, menu_date) VALUES (?,?,?,?)')->execute([ev(), $cat, $msid, $dd]);
                    else $pdo->prepare('INSERT INTO menus (event_id, category, menu_date) VALUES (?,?,?)')->execute([ev(), $cat, $dd]);
                    $madeIds[] = (int)$pdo->lastInsertId(); $fill($madeIds[count($madeIds) - 1]); $made++;
                }
                if ($made === 0) { $pdo->rollBack(); flash($blkMsg !== '' ? $blkMsg : t('menu.err_exists'), 'error'); redirect('stall/items.php'); }
                if ($made > 1 && menu_range_ready()) $pdo->prepare('UPDATE menus SET range_id = ? WHERE id IN (' . implode(',', array_map('intval', $madeIds)) . ')')->execute([$madeIds[0]]);   // one card for the whole range
                flash(count($dates) > 1 ? t('menu.saved_range', ['n' => $made, 'skip' => $skipped]) : t('menu.saved'));
            } else {
                foreach (menu_group_ids($mid, $cat, $today) as $gid) {   // a date-range menu is one card: the change applies to every day of it that is still today or later
                    $pdo->prepare('DELETE FROM menu_items WHERE menu_id = ?')->execute([$gid]); $pdo->prepare('DELETE FROM menu_item_sellers WHERE menu_id = ?')->execute([$gid]);
                    if (combo_ready()) $pdo->prepare('DELETE FROM menu_combos WHERE menu_id = ?')->execute([$gid]);
                    $fill($gid);
                }
                flash(t('menu.updated'));
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS menu] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
    } elseif ($action === 'menu_delete') {
        $mid = (int)($_POST['menu_id'] ?? 0);
        $gids = menu_group_ids($mid, $cat, business_date()); $n = 0;
        if (($blk = menu_removal_block($gids, []))) { flash(t('menu.err_pending', ['name' => $blk[0], 'n' => $blk[1]]), 'error'); redirect('stall/items.php'); }   // a date-range menu is one card: it is deleted for every day that is still today or later
        foreach ($gids as $gid) { $r = $pdo->prepare('DELETE FROM menus WHERE id = ? AND event_id = ? AND category = ? AND menu_date >= ?' . $mScope); $r->execute([$gid, ev(), $cat, business_date()]); $n += $r->rowCount(); }
        flash($n ? t('menu.deleted') : t('menu.err_past'), $n ? 'success' : 'error');
    } elseif ($action === 'toggle') {
        if ($own($id)) { $pdo->prepare('UPDATE items SET is_active = 1 - is_active WHERE id = ? AND event_id = ? AND stock_only = 0')->execute([$id, ev()]); flash(t('items.toggled')); }
    }
    redirect('stall/items.php');
}

$edit = null; $editSellers = []; $editStock = [];
if (isset($_GET['edit'])) {
    $st = $pdo->prepare('SELECT * FROM items WHERE id = ? AND event_id = ? AND stock_only = 0 AND category = ?'); $st->execute([(int)$_GET['edit'], ev(), $cat]); $edit = $st->fetch() ?: null;
    if ($edit) {
        $st = $pdo->prepare('SELECT seller_id FROM item_sellers WHERE item_id = ?'); $st->execute([$edit['id']]); $editSellers = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        $st = $pdo->prepare('SELECT stall_id, stock FROM stall_items WHERE item_id = ?'); $st->execute([$edit['id']]); $editStock = array_column($st->fetchAll(), 'stock', 'stall_id');
    }
}
$items = $pdo->query('SELECT * FROM items WHERE event_id = ' . ev() . ' AND stock_only = 0 AND category = \'' . $cat . '\' ORDER BY is_active DESC, ' . code_order_sql(''))->fetchAll();
$predById = array_filter(array_column($items, 'stock_prediction', 'id'), fn($v) => $v !== null); $dmgById = array_column($items, 'damage_stock', 'id'); $whById = array_column($items, 'warehouse_stock', 'id'); $itemCodeById = array_column($items, 'barcode', 'id');
// per item and stall: stock + the sellers of that stall who get the item
$per = [];
foreach ($pdo->query('SELECT si.item_id, si.stall_id, si.stock, s.name stall_name FROM stall_items si JOIN stalls s ON s.id = si.stall_id JOIN items i ON i.id = si.item_id WHERE i.event_id = ' . ev() . ' AND i.stock_only = 0 AND i.category = \'' . $cat . '\' ORDER BY s.name')->fetchAll() as $r)
    $per[$r['item_id']][$r['stall_id']] = ['stall' => $r['stall_name'], 'stock' => (int)$r['stock'], 'sellers' => []];
// sellers shown here = the sellers of TODAY (the menu of today decides; without a menu the default sellers of the item)
foreach ($pdo->query("SELECT i.id AS item_id, u.stall_id, u.username AS name FROM items i JOIN users u ON u.role = 'seller' AND u.is_active = 1 AND u.stall_id IS NOT NULL
                      WHERE i.event_id = " . ev() . " AND i.stock_only = 0 AND i.category = '$cat' AND u.category = '$cat' AND " . eff_seller_sql('i.id', "'" . business_date() . "'", 'u.id') . ' ORDER BY u.id')->fetchAll() as $r)
    if (isset($per[$r['item_id']][$r['stall_id']])) $per[$r['item_id']][$r['stall_id']]['sellers'][] = $r['name'];
$self = url('stall/items.php');

// ---- menus ----
$today = business_date();
$menuEdit = null; $menuOrder = [];
if (isset($_GET['menu_edit'])) {
    $st = $pdo->prepare('SELECT * FROM menus WHERE id = ? AND event_id = ? AND category = ? AND menu_date >= ?' . $mScope); $st->execute([(int)$_GET['menu_edit'], ev(), $cat, $today]); $menuEdit = $st->fetch() ?: null;
    if ($menuEdit && menu_range_ready() && !empty($menuEdit['range_id'])) { $st = $pdo->prepare('SELECT MIN(menu_date), MAX(menu_date), COUNT(*) FROM menus WHERE range_id = ? AND event_id = ? AND category = ? AND menu_date >= ?'); $st->execute([$menuEdit['range_id'], ev(), $cat, $today]); [$menuEdit['_from'], $menuEdit['_to'], $menuEdit['_n']] = $st->fetch(PDO::FETCH_NUM); }
    if ($menuEdit) { $st = $pdo->prepare('SELECT item_id FROM menu_items WHERE menu_id = ? ORDER BY sort_order'); $st->execute([$menuEdit['id']]); $menuOrder = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)); }
}
$menuItems = array_values(array_filter($items, fn($i) => (int)$i['is_active'] === 1));
if ($stallMode && ($cpA = ctry_alt($msid))) { $cpQ = $pdo->prepare('SELECT p.item_id, p.price FROM item_prices p JOIN items i ON i.id = p.item_id WHERE p.country_id = ? AND i.event_id = ?'); $cpQ->execute([$cpA, ev()]); $cpP = $cpQ->fetchAll(PDO::FETCH_KEY_PAIR); foreach ($menuItems as &$mi0) $mi0['price'] = (float)($cpP[(int)$mi0['id']] ?? 0); unset($mi0); }   // his own menu: the prices of his country
$menus = []; $menuNames = [];
try {
    $up = $pdo->prepare('SELECT * FROM menus WHERE event_id = ? AND category = ? AND menu_date >= ?' . $mScope . ' ORDER BY menu_date'); $up->execute([ev(), $cat, $today]);
    $pa = $pdo->prepare('SELECT * FROM menus WHERE event_id = ? AND category = ? AND menu_date < ?' . $mScope . ' ORDER BY menu_date DESC LIMIT 30'); $pa->execute([ev(), $cat, $today]);
    $menus = array_merge($up->fetchAll(), $pa->fetchAll());
    if ($menus) {
        $ids = array_column($menus, 'id');
        $q = $pdo->query('SELECT mi.menu_id, i.name FROM menu_items mi JOIN items i ON i.id = mi.item_id WHERE mi.menu_id IN (' . implode(',', array_map('intval', $ids)) . ') ORDER BY mi.menu_id, mi.sort_order');
        foreach ($q->fetchAll() as $r) $menuNames[$r['menu_id']][] = $r['name'];
    }
} catch (Throwable $e) { $menus = []; error_log('[OMS menu list] ' . $e->getMessage()); }
$defaultSellers = []; $menuCounters = []; $menuSellers = []; $menuData = []; $menuSellerNames = [];
foreach ($pdo->query('SELECT x.item_id, x.seller_id FROM item_sellers x JOIN items i ON i.id = x.item_id WHERE i.event_id = ' . ev())->fetchAll() as $r) $defaultSellers[(int)$r['item_id']][] = (int)$r['seller_id'];
$sellerName = [];
foreach ($sellersBy as $list) foreach ($list as $se) $sellerName[(int)$se['id']] = $se['username'];
if ($menus && menu_alloc_ready()) {
    $q = $pdo->query('SELECT menu_id, item_id, seller_id, ' . (menu_counter_ready() ? 'counter' : 'NULL AS counter') . ' FROM menu_item_sellers WHERE menu_id IN (' . implode(',', array_map('intval', array_column($menus, 'id'))) . ') ORDER BY seller_id');
    foreach ($q->fetchAll() as $r) { $menuSellers[(int)$r['menu_id']][(int)$r['item_id']][] = (int)$r['seller_id']; $menuCounters[(int)$r['menu_id']][(int)$r['item_id']][(int)$r['seller_id']] = $r['counter'] === null ? 0 : (int)$r['counter']; }
}
// data for "copy from an earlier menu" and for editing: item order + sellers per item (older menus without sellers fall back to the item's default sellers)
$q = $pdo->query('SELECT menu_id, item_id FROM menu_items WHERE menu_id IN (' . ($menus ? implode(',', array_map('intval', array_column($menus, 'id'))) : '0') . ') ORDER BY menu_id, sort_order');
$mi = []; foreach ($q->fetchAll() as $r) $mi[(int)$r['menu_id']][] = (int)$r['item_id'];
foreach ($menus as $m) {
    $mid3 = (int)$m['id']; $sel = [];
    foreach ($mi[$mid3] ?? [] as $iid3) $sel[$iid3] = $menuSellers[$mid3][$iid3] ?? ($defaultSellers[$iid3] ?? []);
    $cn = []; foreach ($mi[$mid3] ?? [] as $iid3) $cn[$iid3] = (object)($menuCounters[$mid3][$iid3] ?? []);
    $menuData[$mid3] = ['items' => $mi[$mid3] ?? [], 'sellers' => (object)$sel, 'counters' => (object)$cn];
}
$comboBy = (is_book() && $menus) ? combos_of(array_column($menus, 'id')) : [];   // Book section: combos of every menu
foreach ($comboBy as $cm => $cl) if (isset($menuData[$cm])) $menuData[$cm]['combos'] = array_map(fn($c) => ['name' => $c['name'], 'disc' => $c['disc'], 'pick' => $c['pick'], 'all' => !empty($c['allreq']), 'selall' => !empty($c['selall']), 'req' => array_values(array_map(fn($x) => $x['item_id'], array_filter($c['items'], fn($x) => !empty($x['req']) && empty($c['allreq'])))), 'items' => array_map(fn($x) => $x['item_id'], $c['items']), 'limits' => (object)array_filter(array_column($c['items'], 'limit', 'item_id'), fn($v) => $v !== null)], $cl);
$itemNameById = array_column($items, 'name', 'id');
// one CARD per menu: the days made together with a date range (range_id) are one card showing "from -> to"
$cards = []; $seenG = [];
foreach ($menus as $m) {
    $g = menu_range_ready() && !empty($m['range_id']) ? (int)$m['range_id'] : 0;
    if ($g && isset($seenG[$g])) { $c =& $cards[$seenG[$g]]; $c['_from'] = min($c['_from'], $m['menu_date']); $c['_to'] = max($c['_to'], $m['menu_date']); $c['_n']++; unset($c); continue; }
    if ($g) $seenG[$g] = count($cards);
    $cards[] = $m + ['_from' => $m['menu_date'], '_to' => $m['menu_date'], '_n' => 1];
}
$fmtRange = fn(string $a, string $b, int $n) => date('d-m-Y', strtotime($a)) . ' → ' . date('d-m-Y', strtotime($b)) . ' (' . t('menu.days', ['n' => $n]) . ')';
$fmtDay = fn(string $d) => date('d-m-Y', strtotime($d)) . ' · ' . t('menu.day_' . date('w', strtotime($d)));

// Super Admin: the menus the Stall Admins made for their own stalls (only to see; the Super Admin cannot change them)
$smenus = []; $smItems = []; $smSell = []; $smCombos = [];
if (!$stallMode && menu_stall_ready()) {
    try {
        $q = $pdo->prepare('SELECT m.id, m.menu_date, m.stall_id, s.name AS stall_name FROM menus m JOIN stalls s ON s.id = m.stall_id WHERE m.event_id = ? AND m.category = ? AND m.stall_id > 0 AND m.menu_date >= ? ORDER BY m.menu_date, s.name');
        $q->execute([ev(), $cat, $today]); $smenus = $q->fetchAll();
        if ($smenus) {
            $in = implode(',', array_map('intval', array_column($smenus, 'id')));
            foreach ($pdo->query("SELECT mi.menu_id, mi.item_id, i.name FROM menu_items mi JOIN items i ON i.id = mi.item_id WHERE mi.menu_id IN ($in) ORDER BY mi.menu_id, mi.sort_order")->fetchAll() as $r) $smItems[(int)$r['menu_id']][] = $r;
            if (menu_alloc_ready()) foreach ($pdo->query('SELECT s.menu_id, s.item_id, u.username, ' . (menu_counter_ready() ? 's.counter' : 'NULL') . " AS counter FROM menu_item_sellers s JOIN users u ON u.id = s.seller_id WHERE s.menu_id IN ($in) ORDER BY s.seller_id")->fetchAll() as $r) $smSell[(int)$r['menu_id']][(int)$r['item_id']][] = $r;
            if (is_book() && combo_ready()) $smCombos = combos_of(array_column($smenus, 'id'));
        }
    } catch (Throwable $e) { $smenus = []; error_log('[OMS stall menus] ' . $e->getMessage()); }
}
$showPred = pred_ready() && !$stallMode; $showDmg = dmg_ready() && !$stallMode;
render_header($stallMode ? t('smk.title') : t('items.title'), $stallMode ? 'smenu' : 'items');
?>
<div class="page-head"><h1 class="page-title"><?= e($stallMode ? t('smk.title') : t('items.heading')) ?></h1>
  <?php if ($stallMode): ?><a class="btn btn-outline" href="<?= e(url('stall/menu.php')) ?>">← <?= e(t('nav.stall_menu')) ?></a><?php else: ?><button type="button" class="btn btn-outline" id="cpOpen">➕ <?= e(t('items.copy_btn')) ?></button><?php endif; ?></div>
<?php if ($stallMode): ?><p class="muted small"><?= e(t('smk.hint')) ?></p><?php endif; ?>
<?= cat_chips($stallMode ? $stallCats : array_merge(cat_all(), bom_ready() ? array_keys(bom_cats()) : []), $cat, false) ?>
<?php if (!$catOn): ?><div class="alert alert-info">ℹ️ <?= e(t('cat.off_note', ['cat' => cat_name($cat)])) ?></div><?php endif; ?>


<?php if (!$stallMode): ?>
<div class="modal" id="cpModal" hidden role="dialog" aria-modal="true" aria-labelledby="cpTitle">
  <div class="modal-box modal-wide">
    <div class="modal-head"><h2 id="cpTitle"><?= e(t('items.copy_title')) ?></h2><button type="button" class="btn btn-ghost btn-sm" data-cp-close><?= e(t('common.close')) ?></button></div>
    <div id="cpStep1">
      <p class="muted small"><?= e(t('items.copy_pick_event')) ?></p>
      <?php if (!$srcEvents): ?><p class="empty"><?= e(t('items.copy_no_events')) ?></p><?php endif; ?>
      <div class="cp-evs">
      <?php foreach ($srcEvents as $x): ?><button type="button" class="cp-ev" data-ev="<?= (int)$x['id'] ?>" data-name="<?= e($x['name']) ?>"><b><?= e($x['name']) ?></b></button><?php endforeach; ?>
      </div>
    </div>
    <form method="post" id="cpForm" hidden>
      <?= csrf_field() ?><input type="hidden" name="cat" value="<?= e($cat) ?>"><input type="hidden" name="action" value="copy_items"><input type="hidden" name="src" id="cpSrc" value="">
      <div class="cp-top"><button type="button" class="btn btn-ghost btn-sm" id="cpBack">← <?= e(t('items.copy_back')) ?></button> <b id="cpEvName"></b>
        <label class="chk"><input type="checkbox" id="cpAll"> <?= e(t('items.copy_all')) ?></label></div>
      <p class="muted small"><?= e(t('items.copy_note')) ?></p>
      <div id="cpBody"></div>
      <div class="modal-actions"><span class="muted" id="cpCount"></span>
        <button type="button" class="btn" data-cp-close><?= e(t('common.cancel')) ?></button>
        <button class="btn btn-primary" id="cpGo" disabled><?= e(t('items.copy_do')) ?></button></div>
    </form>
  </div>
</div>
<script>(function(){
  var modal=document.getElementById('cpModal'),open=document.getElementById('cpOpen');if(!modal||!open)return;
  var S=<?= json_encode(['url' => $self, 'loading' => t('items.copy_loading'), 'none' => t('items.copy_none'), 'into' => t('items.copy_into'), 'exists' => t('items.copy_exists'), 'codeUsed' => t('items.copy_code_used'), 'sel' => t('items.copy_selected'), 'fail' => t('api.server'), 'pack' => t('items.copy_pack')], JSON_UNESCAPED_UNICODE) ?>;
  var st1=document.getElementById('cpStep1'),form=document.getElementById('cpForm'),body=document.getElementById('cpBody'),all=document.getElementById('cpAll'),go=document.getElementById('cpGo'),cnt=document.getElementById('cpCount'),D=null;
  function el(t,c,x){var e=document.createElement(t);if(c)e.className=c;if(x!=null)e.textContent=x;return e;}
  function show(v){modal.hidden=!v;document.body.style.overflow=v?'hidden':'';}
  function reset(){st1.hidden=false;form.hidden=true;body.textContent='';D=null;}
  open.addEventListener('click',function(){reset();show(true);});
  modal.addEventListener('click',function(e){if(e.target===modal||e.target.closest('[data-cp-close]'))show(false);});
  document.addEventListener('keydown',function(e){if(e.key==='Escape'&&!modal.hidden)show(false);});
  document.getElementById('cpBack').addEventListener('click',reset);
  function boxes(sec){return sec?sec.querySelectorAll('.cp-item input:not(:disabled)'):body.querySelectorAll('.cp-item input:not(:disabled)');}
  function count(){var n=0,t=0;boxes().forEach(function(b){t++;if(b.checked)n++;});
    cnt.textContent=S.sel.replace('{n}',n);go.disabled=n<1;
    all.checked=t>0&&n===t;all.indeterminate=n>0&&n<t;
    body.querySelectorAll('.cp-sec').forEach(function(sec){var a=0,c=0;boxes(sec).forEach(function(b){a++;if(b.checked)c++;});var h=sec.querySelector('.cp-all');h.checked=a>0&&c===a;h.indeterminate=c>0&&c<a;h.disabled=a===0;});}
  function mark(sec){   // items that already exist in this event (same name in the category picked on the right) cannot be picked again
    var tk=sec.querySelector('select').value,have=(D.have[tk]||[]),codes=D.codes||[];
    sec.querySelectorAll('.cp-item').forEach(function(r){var ex=have.indexOf(r.dataset.n+'|'+(r.dataset.c||''))>-1,cu=!ex&&r.dataset.c!==''&&codes.indexOf(r.dataset.c)>-1,b=r.querySelector('input'),d=r.querySelector('.cp-dup');
      b.disabled=ex||cu;if(ex||cu)b.checked=false;r.classList.toggle('is-dup',ex||cu);d.hidden=!(ex||cu);d.textContent=cu?S.codeUsed:S.exists;});}
  function build(){
    body.textContent='';
    if(!D.cats.length){body.appendChild(el('p','empty',S.none));count();return;}
    D.cats.forEach(function(c){
      var sec=el('div','cp-sec'),head=el('div','cp-sec-head'),lab=el('label','chk'),ck=el('input','cp-all');ck.type='checkbox';lab.appendChild(ck);lab.appendChild(el('b','',' '+c.name));lab.appendChild(el('span','muted small',' ('+c.items.length+')'));
      head.appendChild(lab);
      var into=el('label','cp-into'),sel=el('select'),k;into.appendChild(el('span','muted small',S.into+' '));
      D.tcats.forEach(function(t){var o=el('option','',t.name);o.value=t.key;if(t.key===c.def)o.selected=true;sel.appendChild(o);});
      sel.name='map['+c.key+']';into.appendChild(sel);head.appendChild(into);sec.appendChild(head);
      var list=el('div','cp-list');
      c.items.forEach(function(it){
        var r=el('label','cp-item chk'),b=el('input');b.type='checkbox';b.name='items[]';b.value=it.id;r.dataset.n=it.name.trim().toLowerCase();r.dataset.c=(it.code||'').trim().toLowerCase();
        r.appendChild(b);if(it.code){r.appendChild(el('span','badge b-blue mono',it.code));}
        r.appendChild(el('b','',' '+it.name));r.appendChild(el('span','muted small',' '+it.price+(it.pack?' · '+S.pack:'')));
        var d=el('span','badge b-grey cp-dup',S.exists);d.hidden=true;r.appendChild(d);list.appendChild(r);});
      sec.appendChild(list);body.appendChild(sec);
      ck.addEventListener('change',function(){boxes(sec).forEach(function(b){b.checked=ck.checked;});count();});
      sel.addEventListener('change',function(){mark(sec);count();});
      mark(sec);
    });
    count();
  }
  body.addEventListener('change',function(e){if(e.target.closest('.cp-item'))count();});
  all.addEventListener('change',function(){boxes().forEach(function(b){b.checked=all.checked;});count();});
  st1.addEventListener('click',function(e){
    var b=e.target.closest('.cp-ev');if(!b)return;
    document.getElementById('cpSrc').value=b.dataset.ev;document.getElementById('cpEvName').textContent=b.dataset.name;
    st1.hidden=true;form.hidden=false;body.textContent='';body.appendChild(el('p','muted',S.loading));go.disabled=true;cnt.textContent='';
    fetch(S.url+(S.url.indexOf('?')>-1?'&':'?')+'src_json='+encodeURIComponent(b.dataset.ev),{credentials:'same-origin'}).then(function(r){if(!r.ok)throw 0;return r.json();}).then(function(j){D=j;build();}).catch(function(){body.textContent='';body.appendChild(el('p','empty',S.fail));});
  });
  form.addEventListener('submit',function(e){if(go.disabled){e.preventDefault();return;}go.disabled=true;});
})();</script>

<section class="card">
  <h2><?= e($edit ? t('items.edit_title') : t('items.add_title')) ?></h2>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="cat" value="<?= e($cat) ?>">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= $edit ? (int)$edit['id'] : 0 ?>">
    <?php if (barcode_ready()): ?>
    <div class="form-row">
      <label class="field grow"><span><?= e(t('items.f_barcode')) ?></span><input name="barcode" <?= $edit ? '' : 'required autofocus' ?> maxlength="60" autocomplete="off" value="<?= e($edit['barcode'] ?? '') ?>" placeholder="RE00-1"></label>
      <?php if (is_book() && isbn_ready()): ?><label class="field grow"><span><?= e(t('items.f_isbn')) ?></span><input name="isbn" maxlength="60" autocomplete="off" value="<?= e($edit['isbn'] ?? '') ?>" placeholder="978-…"></label><?php endif; ?>
    </div>
    <?php endif; ?>
    <div class="form-row">
      <label class="field grow"><span><?= e(t('items.f_name')) ?></span><input name="name" required maxlength="150" value="<?= e($edit['name'] ?? '') ?>" placeholder="<?= e(t('items.ph_name')) ?>"></label>
      <?php if (pl_ready()): ?><label class="field"><span><?= e(t('pl.f_cost', ['cur' => cur_home()])) ?></span><input type="number" name="cost_price" min="0" step="0.01" inputmode="decimal" value="<?= e($edit['cost_price'] ?? '') ?>"></label><?php endif; ?>
      <?php if (pl_ready() && pl_actual_ready()): ?><label class="field"><span><?= e(t('pl.f_actual', ['cur' => cur_home()])) ?></span><input type="number" name="actual_price" min="0" step="0.01" inputmode="decimal" value="<?= e($edit['actual_price'] ?? '') ?>"></label><?php endif; ?>
      <?php if (!ctry_ready()): ?><label class="field"><span><?= e(t('items.f_price', ['cur' => cur_home()])) ?></span><input type="number" name="price" required min="0" step="0.01" inputmode="decimal" value="<?= e($edit['price'] ?? '') ?>"></label><?php endif; ?>
      <?php if (wt_on()): ?><label class="field"><span><?= e(t('items.f_weight')) ?></span><input type="number" name="weight" required min="0.01" step="0.01" inputmode="decimal" value="<?= (float)($edit['weight'] ?? 0) > 0 ? e($edit['weight']) : '' ?>"></label><?php endif; ?>
    </div>
    <div class="form-row">
    <?php if (is_book()): ?>
      <label class="field"><span><?= e(t('items.f_disc')) ?></span><input type="number" name="discount_pct" min="0" max="100" step="0.01" inputmode="decimal" placeholder="0" value="<?= (float)($edit['discount_pct'] ?? 0) > 0 ? e($edit['discount_pct']) : '' ?>"></label>
    <?php endif; ?>
      <label class="field"><span><?= e(t('items.f_pack')) ?></span>
        <select name="pack" id="packSel">
          <option value="0" <?= empty($edit['pack_charge']) || (float)$edit['pack_charge'] <= 0 ? 'selected' : '' ?>><?= e(t('common.no')) ?></option>
          <option value="1" <?= !empty($edit['pack_charge']) && (float)$edit['pack_charge'] > 0 ? 'selected' : '' ?>><?= e(t('common.yes')) ?></option>
        </select></label>
      <label class="field" id="packAmt" <?= !empty($edit['pack_charge']) && (float)$edit['pack_charge'] > 0 ? '' : 'hidden' ?>><span><?= e(t('items.f_pack_charge', ['cur' => cur_home()])) ?></span><input type="number" name="pack_charge" min="0" step="0.01" inputmode="decimal" value="<?= !empty($edit['pack_charge']) && (float)$edit['pack_charge'] > 0 ? e($edit['pack_charge']) : '' ?>"></label>
    </div>
    <script>(function(){var s=document.getElementById('packSel'),a=document.getElementById('packAmt');s.addEventListener('change',function(){a.hidden=s.value!=='1';var i=a.querySelector('input');i.required=s.value==='1';if(s.value!=='1')i.value='';});})();</script>
        <?php if (carry_ready()): $cf = $edit ? (int)($edit['carry_forward'] ?? 1) : 0; ?>
    <label class="field"><span><?= e(t('items.f_carry')) ?></span><select name="carry"><option value="1" <?= $cf ? 'selected' : '' ?>><?= e(t('common.yes')) ?></option><option value="0" <?= $cf ? '' : 'selected' ?>><?= e(t('common.no')) ?></option></select></label>
    <p class="muted small"><?= e(t('items.carry_note')) ?></p>
    <?php endif; ?>
    <?php if (pred_ready()): ?>
    <label class="field"><span><?= e(t('items.f_pred')) ?></span><input type="number" name="prediction" min="0" step="1" inputmode="numeric" value="<?= $edit && $edit['stock_prediction'] !== null ? (int)$edit['stock_prediction'] : '' ?>" placeholder="0"></label>
    <p class="muted small"><?= e(t('items.pred_note')) ?></p>
    <?php endif; ?>
    <?php if ($edit): ?>
    <label class="field"><span><?= e(t('items.f_godown_set')) ?></span><input type="number" name="godown" min="0" step="1" inputmode="numeric" value="<?= (int)$edit['warehouse_stock'] ?>" placeholder="0"><input type="hidden" name="godown_was" value="<?= (int)$edit['warehouse_stock'] ?>"><?php $gKey = bin2hex(random_bytes(8)); $_SESSION['gdw_keys'] = array_slice(array_merge($_SESSION['gdw_keys'] ?? [], [$gKey]), -20); ?><input type="hidden" name="godown_key" value="<?= e($gKey) ?>"></label>
    <p class="muted small"><?= e(t('items.godown_note_set')) ?></p>
    <?php else: ?>
    <label class="field"><span><?= e(t('items.f_godown')) ?></span><input type="number" name="godown" min="0" step="1" inputmode="numeric" value="" placeholder="0"></label>
    <p class="muted small"><?= e(t('items.godown_note')) ?></p>
    <?php endif; ?>
    <?php if (!$stalls): ?><p class="empty"><?= e(t('items.no_stalls')) ?></p><?php endif; ?>
    <?php if (mp_ready()): ?><label class="chk mp-chk"><input type="checkbox" name="multi_price" value="1" <?= $edit && !empty($edit['multi_price']) ? 'checked' : '' ?>> <b><?= e(t('mp.tick')) ?></b></label>
    <p class="muted small"><?= e(t('mp.tick_note')) ?></p><?php endif; ?>
    <?php if (ctry_ready()): ?><p class="muted small">🏷️ <?= e(t('cp.items_note')) ?> <a href="<?= e(url('super/sale_price.php')) ?>"><?= e(t('cp.title')) ?></a></p><?php endif; ?>
    <div class="field-actions">
      <button class="btn btn-primary"><?= e($edit ? t('items.btn_update') : t('items.btn_add')) ?></button>
      <?php if ($edit): ?><a class="btn btn-ghost" href="<?= e($self) ?>"><?= e(t('common.cancel')) ?></a><?php endif; ?>
    </div>
  </form>
  <?php if ($edit): ?><p class="muted small"><?= e(t('items.edit_note')) ?></p><?php endif; ?>
</section>

<?php endif; ?>

<section class="card" id="menuBox">
  <?php if (is_book() && !book_sale_on()): ?><div class="alert alert-error">⚠️ <?= e(t('book.sql_missing')) ?></div><?php endif; ?>
  <h2><?= e($menuEdit ? t('menu.edit_title') : t('menu.create_title')) ?></h2>
  <form method="post" id="menuForm">
    <?= csrf_field() ?><input type="hidden" name="cat" value="<?= e($cat) ?>">
    <input type="hidden" name="action" value="menu_save">
    <input type="hidden" name="menu_id" value="<?= $menuEdit ? (int)$menuEdit['id'] : 0 ?>">
    <div class="form-row">
      <?php if ($menuEdit): ?>
        <div class="field"><span><?= e(t('menu.f_date')) ?></span><b><?= isset($menuEdit['_from']) && $menuEdit['_n'] > 1 ? e($fmtRange($menuEdit['_from'], $menuEdit['_to'], (int)$menuEdit['_n'])) : e($fmtDay($menuEdit['menu_date'])) ?></b></div>
      <?php else: ?>
        <div class="field"><span><?= e(t('menu.f_mode')) ?></span>
          <span class="mode-sw"><label class="chk"><input type="radio" name="menu_mode" value="single" checked> <?= e(t('menu.mode_single')) ?></label>
          <label class="chk"><input type="radio" name="menu_mode" value="range"> <?= e(t('menu.mode_range')) ?></label></span></div>
        <label class="field"><span id="mdFromLbl" data-single="<?= e(t('menu.f_date')) ?>" data-range="<?= e(t('menu.f_from')) ?>"><?= e(t('menu.f_date')) ?></span><input type="date" name="menu_date" id="mdFrom" required min="<?= e($today) ?>" value="<?= e($today) ?>"></label>
        <label class="field" id="mdToBox" hidden><span><?= e(t('menu.f_to')) ?></span><input type="date" name="menu_date_to" id="mdTo" min="<?= e($today) ?>" value="<?= e($today) ?>"></label>
      <?php endif; ?>
    </div>
    <p class="muted small"><?= e(t($isBc ? 'bc.menu_note' : (!$catOn ? 'menu.off_hint' : 'menu.pick_hint'))) ?><?php if ($dnStalls): ?><br>🍽 <?= e(t($noSell ? 'dn.menu_note' : 'dn.menu_mix', ['stall' => implode(', ', $dnStalls)])) ?><?php endif; ?></p>
    <?php if (!$menuItems): ?><p class="empty"><?= e(t('menu.no_items')) ?></p><?php endif; ?>
    <?php if ($menus): ?>
    <label class="field"><span><?= e(t('menu.copy_from')) ?></span>
      <select id="menuCopy"><option value="">—</option>
        <?php foreach ($cards as $m): ?><option value="<?= (int)$m['id'] ?>"><?= e($m['_n'] > 1 ? $fmtRange($m['_from'], $m['_to'], $m['_n']) : $fmtDay($m['menu_date'])) ?></option><?php endforeach; ?>
      </select></label>
    <?php endif; ?>
    <div class="menu-pick" id="menuPick" data-order="<?= e(json_encode($menuOrder)) ?>">
      <?php foreach ($menuItems as $mi): $miId = (int)$mi['id'];
            $chosen = ($menuEdit && in_array($miId, $menuOrder, true)) ? ($menuSellers[(int)$menuEdit['id']][$miId] ?? ($defaultSellers[$miId] ?? [])) : []; ?>
        <div class="menu-row" data-id="<?= $miId ?>" data-def="<?= e(implode(',', $defaultSellers[$miId] ?? [])) ?>">
          <label class="menu-opt" data-id="<?= $miId ?>"><input type="checkbox" value="<?= $miId ?>"><span class="seq"></span><span class="mn"><?= e($mi['name']) ?><?php if (trim((string)($mi['barcode'] ?? '')) !== ''): ?><small class="mn-code"><?= e($mi['barcode']) ?></small><?php endif; ?></span><span class="muted small"><?= e(money($mi['price'])) ?></span><span class="menu-sc muted small"></span></label>
          <div class="menu-sellers" hidden>
            <?php if (!$noSell): ?>
            <span class="muted small"><?= e(t('menu.sellers_for_day')) ?></span>
            <?php foreach ($stalls as $s): if (empty($sellersBy[(int)$s['id']])) continue; ?>
              <div class="ms-stall"><b><?= e($s['name']) ?></b>
                <?php foreach ($sellersBy[(int)$s['id']] as $se): ?>
                  <span class="ms-pair"><label class="chk"><input type="checkbox" name="menu_sellers[<?= $miId ?>][]" value="<?= (int)$se['id'] ?>" <?= in_array((int)$se['id'], $chosen, true) ? 'checked' : '' ?>> <?= e($se['username']) ?></label>
                  <select class="ms-counter" name="menu_counters[<?= $miId ?>][<?= (int)$se['id'] ?>]" aria-label="<?= e(t('th.counter')) ?>" hidden>
                    <option value="">— <?= e(t('th.counter')) ?> —</option>
                    <?php $selC = (int)($menuCounters[$menuEdit ? (int)$menuEdit['id'] : 0][$miId][(int)$se['id']] ?? 0); for ($c = 1; $c <= MAX_COUNTER; $c++): ?><option value="<?= $c ?>" <?= $selC === $c ? 'selected' : '' ?>><?= e(t('th.counter')) ?> <?= $c ?></option><?php endfor; ?>
                  </select></span>
                <?php endforeach; ?>
              </div>
            <?php endforeach; ?>
            <?php foreach ($dnStalls as $dn0): ?><div class="ms-stall"><b><?= e($dn0) ?></b> <span class="muted small">🍽 <?= e(t('dn.no_serving')) ?></span></div><?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <?php if (is_book() && combo_ready()): ?>
    <div class="combo-box" id="comboBox">
      <h3>🎁 <?= e(t('combo.title')) ?></h3>
      <p class="muted small"><?= e(t('combo.hint')) ?></p>
      <p class="muted small">🔢 <?= e(t('combo.seq_hint')) ?></p>
      <?php if (!combo_req_ready()): ?><div class="alert alert-error">⚠️ <?= e(t('combo.err_sql')) ?></div><?php endif; ?>
      <?php if (!combo_seq_ready()): ?><div class="alert alert-error">⚠️ <?= e(t('combo.err_seq')) ?></div><?php endif; ?>
      <?php if (!combo_selall_ready()): ?><div class="alert alert-error">⚠️ <?= e(t('combo.err_selall')) ?></div><?php endif; ?>
      <div id="comboList"></div>
      <button type="button" class="btn btn-outline btn-sm" id="comboAdd">＋ <?= e(t('combo.add')) ?></button>
    </div>
    <?php endif; ?>
    <div id="menuHidden"></div>
    <div class="field-actions">
      <button class="btn btn-primary" <?= $menuItems ? '' : 'disabled' ?>><?= e($menuEdit ? t('menu.btn_update') : t('menu.btn_create')) ?></button>
      <?php if ($menuEdit): ?><a class="btn btn-ghost" href="<?= e($self) ?>#menuBox"><?= e(t('common.cancel')) ?></a><?php endif; ?>
    </div>
  </form>
  <p class="muted small"><?= e(t('menu.rule_note', ['time' => day_start_label()])) ?></p>
  <script>(function(){
    var MD=<?= json_encode((object)$menuData) ?>;
    var box=document.getElementById('menuPick'),hid=document.getElementById('menuHidden'),order=[];
    try{order=JSON.parse(box.dataset.order||'[]').map(String);}catch(e){}
    function rows(){return box.querySelectorAll('.menu-row');}
    function sellerBoxes(r){return r.querySelectorAll('.menu-sellers input[type=checkbox]');}
    function setSellers(r,ids,cn){var s=','+ids.join(',')+',';sellerBoxes(r).forEach(function(c){c.checked=s.indexOf(','+c.value+',')>-1;var sel=c.closest('label').nextElementSibling;if(sel&&sel.tagName==='SELECT'){var v=(cn&&cn[c.value])||'';if(c.checked&&v)sel.value=String(v);else if(!c.checked)sel.value='';}});}
    function syncCounters(r){r.querySelectorAll('.menu-sellers input[type=checkbox]').forEach(function(c){var sel=c.closest('label').nextElementSibling;if(sel&&sel.tagName==='SELECT'){sel.hidden=!c.checked;sel.required=c.checked;if(!c.checked)sel.value='';}});}
    function paint(){
      hid.innerHTML='';
      rows().forEach(function(r){
        var id=r.dataset.id,i=order.indexOf(id),c=r.querySelector('.menu-opt input'),l=r.querySelector('.menu-opt');
        c.checked=i>-1; l.classList.toggle('on',i>-1); l.querySelector('.seq').textContent=i>-1?(i+1):'';
        r.querySelector('.menu-sellers').hidden=i<0||!r.querySelector('.ms-stall');syncCounters(r);
        var n=0;sellerBoxes(r).forEach(function(b){if(b.checked)n++;});
        l.querySelector('.menu-sc').textContent=i>-1&&sellerBoxes(r).length?(' · '+n):'';
      });
      order.forEach(function(id){var h=document.createElement('input');h.type='hidden';h.name='menu_items[]';h.value=id;hid.appendChild(h);});
    }
    box.addEventListener('change',function(e){
      var row=e.target.closest('.menu-row');if(!row)return;
      if(e.target.closest('.menu-opt')){
        var id=e.target.value,i=order.indexOf(id);
        if(e.target.checked){
          if(i<0)order.push(id);
          var any=false;sellerBoxes(row).forEach(function(b){if(b.checked)any=true;});
          if(!any&&row.dataset.def)setSellers(row,row.dataset.def.split(','));   // start with the item's default sellers
        }else if(i>-1){order.splice(i,1);}
      }
      paint();
    });
    var cp=document.getElementById('menuCopy');
    if(cp)cp.addEventListener('change',function(){
      var d=MD[cp.value];if(!d)return;
      order=[];
      d.items.forEach(function(id){id=String(id);if(box.querySelector('.menu-row[data-id="'+id+'"]')){order.push(id);setSellers(box.querySelector('.menu-row[data-id="'+id+'"]'),(d.sellers[id]||[]).map(String),(d.counters||{})[id]);}});
      paint();
    });
    paint();
  })();</script>
<?php if (is_book() && combo_ready()): ?>
<script>(function(){
  var ITEMS=<?= json_encode(array_map(fn($i) => ['id' => (int)$i['id'], 'name' => $i['name'], 'price' => (float)$i['price']], $menuItems)) ?>;
  var INIT=<?= json_encode($menuEdit ? ($menuData[(int)$menuEdit['id']]['combos'] ?? []) : []) ?>;
  var T=<?= json_encode(['name' => t('combo.f_name'), 'disc' => t('combo.f_disc'), 'pick' => t('combo.f_pick'), 'rm' => t('combo.remove'), 'quick' => t('combo.quick'), 'notmenu' => t('combo.t_notmenu'), 'other' => t('combo.t_other'), 'cnt' => t('combo.f_count'), 'all' => t('combo.f_all'), 'req' => t('combo.f_req'), 'sel' => t('combo.f_selall'), 'selh' => t('combo.f_selall_hint'), 'yes' => t('common.yes'), 'no' => t('common.no')]) ?>;
  var list=document.getElementById('comboList'),hid=document.getElementById('menuHidden'),n=0;
  function inMenu(){var s={};hid.querySelectorAll('input[name="menu_items[]"]').forEach(function(h){s[h.value]=1;});return s;}
  function money(v){return <?= json_encode(cur_pre(cur_sym()), JSON_UNESCAPED_UNICODE) ?>+(Math.round(v*100)/100).toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2});}
  function el(t,c,x){var e=document.createElement(t);if(c)e.className=c;if(x!=null)e.textContent=x;return e;}
  function sync(){var s=inMenu();
    list.querySelectorAll('.cb-block').forEach(function(b){var all=b.querySelector('.cb-all input'),on=all&&all.checked;
      b.querySelectorAll('.cb-row').forEach(function(r){var c=r.querySelector('input'),ok=!!s[r.dataset.id];
        if(!ok)c.checked=false;
        r.hidden=false;c.disabled=!ok;r.classList.toggle('off',c.disabled);var cc2=r.querySelector('.cb-count');if(cc2){cc2.disabled=!c.checked;r.querySelector('.cb-cnt').hidden=!c.checked;}   // every item of the list stays visible; one that is not in the menu above is greyed. An item may be in several groups.
        var rq=r.querySelector('.cb-req input');if(rq){rq.parentNode.hidden=!c.checked;rq.disabled=!c.checked||on;if(on&&c.checked)rq.checked=true;else if(!c.checked)rq.checked=false;}
        var i=b._seq.indexOf(r.dataset.id);if(c.checked&&i<0)b._seq.push(r.dataset.id);else if(!c.checked&&i>-1)b._seq.splice(i,1);   // the sequence of the ticks = the sequence on the cashier page
        r.title=!ok?T.notmenu:'';});
      b.querySelectorAll('.cb-row').forEach(function(r){var i=b._seq.indexOf(r.dataset.id),s1=r.querySelector('.seq');s1.textContent=i>-1?(i+1):'';s1.hidden=i<0;});
      b.querySelector('.cb-seq').value=b._seq.join(',');});}
  function add(c){var k=n++,b=el('div','cb-block');b._seq=c?c.items.map(String):[];
    var sq=el('input','cb-seq');sq.type='hidden';sq.name='combos['+k+'][seq]';b.appendChild(sq);
    var h=el('div','cb-head');var nm=el('input');nm.name='combos['+k+'][name]';nm.maxLength=100;nm.placeholder=T.name;nm.value=c?c.name:'';h.appendChild(nm);
    var p=el('input','cb-pick');p.type='number';p.name='combos['+k+'][pick]';p.min=2;p.max=999;p.placeholder=T.pick;p.title=T.pick;p.value=c?c.pick:'';h.appendChild(p);
    var d=el('input','cb-disc');d.type='number';d.name='combos['+k+'][disc]';d.min=0;d.max=100;d.step='0.01';d.placeholder=T.disc;d.title=T.disc;d.value=c&&c.disc>0?c.disc:'';h.appendChild(d);
    var al=el('label','cb-all');var ac=el('input');ac.type='checkbox';ac.name='combos['+k+'][all]';ac.value='1';ac.checked=!!(c&&c.all);ac.addEventListener('change',sync);al.appendChild(ac);al.appendChild(el('span',null,' '+T.all));al.title=T.all;h.appendChild(al);
    var sl=el('label','cb-sel',T.sel+' ');sl.title=T.selh;var ss=el('select');ss.name='combos['+k+'][selall]';[['0',T.no],['1',T.yes]].forEach(function(o){var op=el('option',null,o[1]);op.value=o[0];ss.appendChild(op);});ss.value=c&&c.selall?'1':'0';sl.appendChild(ss);h.appendChild(sl);
    var rm=el('button','btn btn-ghost btn-sm','✕ '+T.rm);rm.type='button';rm.addEventListener('click',function(){b.remove();sync();});h.appendChild(rm);b.appendChild(h);
    var rows=el('div','cb-rows');ITEMS.forEach(function(it){var r=el('label','cb-row');r.dataset.id=it.id;
      var cb=el('input');cb.type='checkbox';cb.name='combos['+k+'][items][]';cb.value=it.id;if(c&&c.items.indexOf(it.id)>=0)cb.checked=true;
      r.appendChild(cb);r.appendChild(el('span','seq'));r.appendChild(el('span','cb-n',it.name));r.appendChild(el('span','muted small',money(it.price)));
      var rl=el('label','cb-req');rl.title=T.req;var rc=el('input');rc.type='checkbox';rc.name='combos['+k+'][req]['+it.id+']';rc.value='1';rc.checked=!!(c&&c.req&&c.req.indexOf(it.id)>=0);rc.addEventListener('click',function(e){e.stopPropagation();});rl.addEventListener('click',function(e){e.stopPropagation();});rl.appendChild(rc);rl.appendChild(el('span',null,' '+T.req));r.appendChild(rl);
      var cw=el('span','cb-cnt');cw.title=T.cnt;var mi=el('button','cb-step','−');mi.type='button';var ci=el('input','cb-count');ci.type='number';ci.min=1;ci.step=1;ci.inputMode='numeric';ci.placeholder=T.cnt;ci.name='combos['+k+'][cnt]['+it.id+']';var pl=el('button','cb-step','+');pl.type='button';
      if(c&&c.limits&&c.limits[it.id]!=null)ci.value=c.limits[it.id];
      mi.addEventListener('click',function(e){e.preventDefault();var v=parseInt(ci.value||'0',10)-1;ci.value=v>=1?v:'';});pl.addEventListener('click',function(e){e.preventDefault();ci.value=(parseInt(ci.value||'0',10)||0)+1;});
      [mi,ci,pl].forEach(function(x){x.addEventListener('click',function(e){e.stopPropagation();});cw.appendChild(x);});r.appendChild(cw);rows.appendChild(r);cb.addEventListener('change',sync);});
    b.appendChild(rows);list.appendChild(b);sync();}
  document.getElementById('comboAdd').addEventListener('click',function(){add(null);});
  new MutationObserver(sync).observe(hid,{childList:true});
  INIT.forEach(function(c){add(c);});
  var cp=document.getElementById('menuCopy');
  if(cp){var MDc=<?= json_encode((object)array_map(fn($d) => $d['combos'] ?? [], $menuData)) ?>;cp.addEventListener('change',function(){var cs=MDc[cp.value];if(!cs)return;list.innerHTML='';cs.forEach(function(c){add(c);});});}
})();</script>
<?php endif; ?>
<script>(function(){
  var rs=document.querySelectorAll('input[name="menu_mode"]');if(!rs.length)return;
  var from=document.getElementById('mdFrom'),to=document.getElementById('mdTo'),box=document.getElementById('mdToBox'),lbl=document.getElementById('mdFromLbl');
  function upd(){var r=document.querySelector('input[name="menu_mode"]:checked').value==='range';box.hidden=!r;to.required=r;lbl.textContent=lbl.dataset[r?'range':'single'];if(r&&to.value<from.value)to.value=from.value;to.min=from.value;}
  rs.forEach(function(x){x.addEventListener('change',upd);});from.addEventListener('change',function(){if(to.value<from.value)to.value=from.value;to.min=from.value;});upd();
})();</script>
</section>

<section class="card">
  <h2><?= e(t('menu.created_title')) ?> <span class="muted">(<?= count($menus) ?>)</span></h2>
  <?php if (!$menus): ?><p class="empty"><?= e(t('menu.none')) ?></p><?php endif; ?>
  <div class="menu-list">
  <?php $nPast = count(array_filter($cards, fn($x) => $x['_to'] < $today)); $pastOpen = false;
  foreach ($cards as $m): $past = $m['_to'] < $today; $isNow = $m['_from'] <= $today && $today <= $m['_to'];
    if ($past && !$pastOpen): $pastOpen = true; ?>
    <details class="past-menus"><summary><b><?= e(t('menu.past_menu')) ?></b> <span class="muted">(<?= $nPast ?>)</span></summary>
  <?php endif; ?>
    <div class="menu-card <?= $past ? 'is-past' : '' ?>">
      <div class="menu-head">
        <b><?= e($m['_n'] > 1 ? $fmtRange($m['_from'], $m['_to'], $m['_n']) : $fmtDay($m['menu_date'])) ?></b>
        <?php if ($isNow): ?><span class="badge b-green"><?= e(t('menu.active_now')) ?></span>
        <?php elseif ($past): ?><span class="badge b-grey"><?= e(t('menu.past')) ?></span>
        <?php else: ?><span class="badge b-blue"><?= e(t('menu.upcoming')) ?></span><?php endif; ?>
        <?php if (!$past): ?>
        <span class="menu-act">
          <a class="btn btn-ghost btn-sm" href="<?= e(url('stall/items.php?menu_edit=' . (int)$m['id'])) ?>#menuBox"><?= e(t('common.edit')) ?></a>
          <form method="post" class="inline" onsubmit="return confirm(<?= e(json_encode(t('menu.confirm_delete'))) ?>)">
            <?= csrf_field() ?><input type="hidden" name="cat" value="<?= e($cat) ?>"><input type="hidden" name="action" value="menu_delete"><input type="hidden" name="menu_id" value="<?= (int)$m['id'] ?>">
            <button class="btn btn-ghost btn-sm"><?= e(t('menu.delete')) ?></button>
          </form>
        </span>
        <?php endif; ?>
      </div>
      <?php $mSel = $menuData[(int)$m['id']]['sellers'] ?? null; $mStall = []; ?>
      <?php foreach ($comboBy[(int)$m['id']] ?? [] as $cb): ?>
      <div class="combo-line">🎁 <b><?= e($cb['name']) ?></b> <span class="badge b-green"><?= e(t('combo.card_pick', ['n' => $cb['pick'], 'd' => rtrim(rtrim(number_format($cb['disc'], 2, '.', ''), '0'), '.')])) ?></span><?php if (!empty($cb['selall'])): ?> <span class="badge b-blue">✓ <?= e(t('combo.f_selall')) ?></span><?php endif; ?> <span class="muted small"><?= e(implode(', ', array_map(fn($x) => ($x['req'] ? '✔ ' : '') . $x['name'] . ($x['limit'] !== null ? ' (' . (int)$x['limit'] . ')' : ''), $cb['items']))) ?></span></div>
      <?php endforeach; ?>
      <div class="table-wrap"><table class="tbl menu-tbl">
        <thead><tr><th>#</th><th><?= e(t('th.item')) ?></th>
          <?php foreach ($stalls as $st): ?><th><?= e($st['name']) ?></th><?php endforeach; ?><th><?= e(t('items.stock_col')) ?></th><?php if ($showPred): ?><th class="num"><?= e(t('items.pred')) ?></th><?php endif; ?><?php if (!$stallMode): ?><th><?= e(t('items.godown')) ?></th><?php endif; ?><?php if ($showDmg): ?><th class="num"><?= e(t('items.damage')) ?></th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($menuData[(int)$m['id']]['items'] ?? [] as $n4 => $iid4): $sel = (array)($mSel->$iid4 ?? []); ?>
          <tr><td class="mt-no"><?= $n4 + 1 ?></td><td class="mt-item"><?php if (!empty($itemCodeById[$iid4])): ?><span class="badge b-blue mono"><?= e($itemCodeById[$iid4]) ?></span> <?php endif; ?><b><?= e($itemNameById[$iid4] ?? '') ?></b></td>
          <?php foreach ($stalls as $st): $names = [];
            foreach ($sel as $x) { foreach ($sellersBy[(int)$st['id']] ?? [] as $se) if ((int)$se['id'] === (int)$x) { $cc = (int)($menuCounters[(int)$m['id']][$iid4][(int)$x] ?? 0); $names[] = '<span class="ms-chip">' . e($se['username']) . ($cc ? ' <small>(' . e(t('th.counter')) . ' ' . $cc . ')</small>' : '') . '</span>'; } } ?>
            <td data-label="<?= e($st['name']) ?>"><span class="ms-list"><?= isset($dnStalls[(int)$st['id']]) ? '<span class="ms-chip">🍽 ' . e(t('role.waiter')) . '</span>' : ($names ? implode(' ', $names) : '<span class="muted">—</span>') ?></span></td>
          <?php endforeach; ?>
          <td data-label="<?= e(t('items.stock_col')) ?>" class="mt-stock td-stack">
            <?php $ps = $per[$iid4] ?? []; if ($stallMode) $ps = array_intersect_key($ps, [$msid => 1]); foreach ($ps as $sid4 => $p4): ?>
              <div class="stall-line">
                <?php if (count($ps) > 1): ?><span class="badge b-blue"><?= e($p4['stall']) ?></span><?php endif; ?>
                <b><?= number_format($p4['stock']) ?></b> <span class="muted small"><?= e(t('items.pkts')) ?></span>
                <?php if ($p4['stock'] < 1): ?><span class="badge b-red"><?= e(t('items.out')) ?></span><?php elseif ($p4['stock'] <= LOW_STOCK): ?><span class="badge b-amber"><?= e(t('items.low')) ?></span><?php endif; ?>
              </div>
            <?php endforeach; if (!$ps): ?><span class="muted">—</span><?php endif; ?>
          </td>
          <?php if ($showPred): ?><td data-label="<?= e(t('items.pred')) ?>" class="num"><?= isset($predById[$iid4]) ? '<b>' . number_format((int)$predById[$iid4]) . '</b>' : '<span class="muted">—</span>' ?></td><?php endif; ?>
          <?php if (!$stallMode): ?><td data-label="<?= e(t('items.godown')) ?>" class="td-stack">
            <div class="stall-line"><b><?= number_format((int)($whById[$iid4] ?? 0)) ?></b> <span class="muted small"><?= e(t('items.pkts')) ?></span>
              <?php if (!$past): ?>
              <form method="post" class="inline-form restock">
                <?= csrf_field() ?><input type="hidden" name="cat" value="<?= e($cat) ?>"><input type="hidden" name="action" value="restock"><input type="hidden" name="id" value="<?= (int)$iid4 ?>">
                <input type="number" name="add" min="1" step="1" required placeholder="<?= e(t('items.ph_add')) ?>" inputmode="numeric" aria-label="<?= e(t('items.add_aria')) ?>">
                <button class="btn btn-outline btn-sm"><?= e(t('items.add_btn')) ?></button>
              </form>
              <?php endif; ?></div>
          </td><?php endif; ?>
          <?php if ($showDmg): ?><td data-label="<?= e(t('items.damage')) ?>" class="num"><b><?= number_format((int)($dmgById[$iid4] ?? 0)) ?></b></td><?php endif; ?>
        </tr>
        <?php endforeach; ?>
        </tbody></table></div>
    </div>
  <?php endforeach; ?>
  <?php if ($pastOpen): ?></details><?php endif; ?>
  </div>
</section>

<?php if ($smenus): ?>
<section class="card">
  <h2>🏪 <?= e(t('smk.stall_menus')) ?> <span class="muted">(<?= count($smenus) ?>)</span></h2>
  <p class="muted small"><?= e(t('smk.stall_menus_note')) ?></p>
  <div class="menu-list">
  <?php foreach ($smenus as $m): $sm = (int)$m['id']; ?>
    <div class="menu-card">
      <div class="menu-head"><b><?= e($fmtDay($m['menu_date'])) ?></b> <span class="badge b-blue"><?= e($m['stall_name']) ?></span>
        <?= $m['menu_date'] === $today ? '<span class="badge b-green">' . e(t('menu.active_now')) . '</span>' : '<span class="badge b-grey">' . e(t('menu.upcoming')) . '</span>' ?></div>
      <?php foreach ($smCombos[$sm] ?? [] as $cb): ?>
      <div class="combo-line">🎁 <b><?= e($cb['name']) ?></b> <span class="badge b-green"><?= e(t('combo.card_pick', ['n' => $cb['pick'], 'd' => rtrim(rtrim(number_format($cb['disc'], 2, '.', ''), '0'), '.')])) ?></span><?php if (!empty($cb['selall'])): ?> <span class="badge b-blue">✓ <?= e(t('combo.f_selall')) ?></span><?php endif; ?> <span class="muted small"><?= e(implode(', ', array_map(fn($x) => $x['name'], $cb['items']))) ?></span></div>
      <?php endforeach; ?>
      <div class="table-wrap"><table class="tbl menu-tbl"><thead><tr><th>#</th><th><?= e(t('th.item')) ?></th><?php if (!$noSell): ?><th><?= e(t('th.sellers')) ?></th><?php endif; ?></tr></thead><tbody>
      <?php foreach ($smItems[$sm] ?? [] as $n9 => $r9): ?>
        <tr><td class="mt-no"><?= $n9 + 1 ?></td><td class="mt-item"><b><?= e($r9['name']) ?></b></td>
        <?php if (!$noSell): ?><td><?php foreach ($smSell[$sm][(int)$r9['item_id']] ?? [] as $x9): ?><span class="ms-chip"><?= e($x9['username']) ?><?= $x9['counter'] ? ' <small>(' . e(t('th.counter')) . ' ' . (int)$x9['counter'] . ')</small>' : '' ?></span> <?php endforeach; ?></td><?php endif; ?></tr>
      <?php endforeach; ?></tbody></table></div>
    </div>
  <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<?php if (!$stallMode): ?>
<section class="card">
  <h2><?= e(t('items.all_title')) ?> <span class="muted">(<?= count($items) ?>)</span></h2>
  <?php if (!$items): ?>
    <p class="empty"><?= e(t('items.empty')) ?></p>
  <?php else: ?>
  <input type="search" id="itemSearch" placeholder="<?= e(t('items.search_ph')) ?>" autocomplete="off" style="max-width:340px;margin:.3rem 0">
  <?php if (dmg_ready()): $dmN = 0; $dmA = 0.0; foreach ($items as $dI) { $dmN += (int)($dI['damage_stock'] ?? 0); $dmA += (int)($dI['damage_stock'] ?? 0) * (float)$dI['price']; } if ($dmN > 0): ?><p class="muted small" style="margin:.2rem 0">💥 <?= e(t('items.damage')) ?>: <b><?= number_format($dmN) ?></b> · <?= e(t('th.amount')) ?>: <b><?= e(money($dmA)) ?></b></p><?php endif; endif; ?>
  <?php $cpAll = ctry_all(); $cpBy = []; if (count($cpAll) > 1) foreach ($pdo->query('SELECT p.item_id, p.country_id, p.price FROM item_prices p JOIN items i ON i.id = p.item_id WHERE i.event_id = ' . ev())->fetchAll() as $cpR) $cpBy[(int)$cpR['item_id']][(int)$cpR['country_id']] = $cpR['price']; ?>
  <table class="rtable" id="itemTbl">
    <thead><tr><th>#</th><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.price')) ?></th><?php if (wt_on()): ?><th class="num"><?= e(t('th.weight')) ?></th><?php endif; ?><th><?= e(t('th.stalls_stock')) ?></th><?php if (pred_ready()): ?><th class="num"><?= e(t('items.pred')) ?></th><?php endif; ?><th class="num"><?= e(t('items.godown')) ?></th><?php if (dmg_ready()): ?><th class="num"><?= e(t('items.damage')) ?></th><?php endif; ?><th><?= e(t('th.status')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($items as $n0 => $i): $iid = (int)$i['id']; ?>
      <tr class="<?= $i['is_active'] ? '' : 'row-off' ?>" data-nm="<?= e(mb_strtolower(trim((string)$i['name']))) ?>" data-bc="<?= e(mb_strtolower(trim((string)($i['barcode'] ?? '')))) ?>" data-isbn="<?= e(mb_strtolower(trim((string)($i['isbn'] ?? '')))) ?>">
        <td data-label="#"><?= $n0 + 1 ?></td>
        <td data-label="<?= e(t('th.item')) ?>"><?php if (!empty($i['barcode'])): ?><span class="badge b-blue mono"><?= e($i['barcode']) ?></span> <?php endif; ?><?php if (is_book() && !empty($i['isbn'])): ?><span class="badge b-green mono" title="ISBN">ISBN <?= e($i['isbn']) ?></span> <?php endif; ?><b><?= e($i['name']) ?></b><?php if (carry_ready()): ?> <span class="badge <?= (int)$i['carry_forward'] ? 'b-green' : 'b-grey' ?>"><?= e(t((int)$i['carry_forward'] ? 'items.carry_yes' : 'items.carry_no')) ?></span><?php endif; ?></td>
        <td data-label="<?= e(t('th.price')) ?>" class="num"><?php if (mp_ready() && !empty($i['multi_price'])): ?><span class="badge b-blue"><?= e(t('mp.tick')) ?></span><br><?php endif; ?><?= (float)$i['price'] > 0 || !ctry_ready() ? e(money($i['price']) . mp_more($iid, (float)$i['price'], 0, cur_home())) : '<span class="badge b-amber">' . e(t('cp.not_set')) . '</span>' ?><?php foreach ($cpAll as $cpC) if (!(int)$cpC['is_default']): $cpV = (float)($cpBy[$iid][(int)$cpC['id']] ?? 0); ?><div class="muted small"><?= e($cpC['name']) ?>: <?= $cpV > 0 ? e(cur_pre($cpC['currency']) . number_format($cpV, 2) . mp_more($iid, $cpV, (int)$cpC['id'], (string)$cpC['currency'])) : '–' ?></div><?php endif; ?><?php if (is_book() && (float)($i['discount_pct'] ?? 0) > 0): ?><div class="muted small">🏷 −<?= e(rtrim(rtrim(number_format((float)$i['discount_pct'], 2, '.', ''), '0'), '.')) ?>% = <?= e(money(round((float)$i['price'] * (1 - (float)$i['discount_pct'] / 100), 2))) ?></div><?php endif; ?><?php if ((float)$i['pack_charge'] > 0): ?><div class="muted small">📦 +<?= e(money($i['pack_charge'])) ?></div><?php endif; ?></td>
        <?php if (wt_on()): ?><td data-label="<?= e(t('th.weight')) ?>" class="num"><?= e(weight_fmt($i['weight'])) ?></td><?php endif; ?>
        <td data-label="<?= e(t('th.stalls_stock')) ?>" class="td-stack">
          <?php foreach ($per[$iid] ?? [] as $sid => $p): ?>
            <div class="stall-line">
              <span class="badge b-blue"><?= e($p['stall']) ?></span>
              <b><?= number_format($p['stock']) ?></b> <span class="muted small"><?= e(t('items.pkts')) ?></span>
              <?php if ($p['stock'] < 1): ?><span class="badge b-red"><?= e(t('items.out')) ?></span><?php elseif ($p['stock'] <= LOW_STOCK): ?><span class="badge b-amber"><?= e(t('items.low')) ?></span><?php endif; ?>
              <?php foreach ($p['sellers'] as $nm): ?><span class="badge b-grey"><?= e($nm) ?></span> <?php endforeach; ?>
              <?= $p['sellers'] ? '' : '<span class="badge b-grey">' . e(t('items.no_seller_today')) . '</span>' ?>
            </div>
          <?php endforeach; ?>
          <?php if (empty($per[$iid])): ?><span class="badge b-grey"><?= e(t('items.no_seller_today')) ?></span><?php endif; ?>
        </td>
        <?php if (pred_ready()): ?><td data-label="<?= e(t('items.pred')) ?>" class="num"><?= isset($predById[$iid]) ? '<b>' . number_format((int)$predById[$iid]) . '</b>' : '<span class="muted">—</span>' ?></td><?php endif; ?>
        <td data-label="<?= e(t('items.godown')) ?>" class="num"><b><?= number_format((int)$i['warehouse_stock']) ?></b></td>
        <?php if (dmg_ready()): ?><td data-label="<?= e(t('items.damage')) ?>" class="num"><b><?= number_format((int)($i['damage_stock'] ?? 0)) ?></b><?php if ((int)($i['damage_stock'] ?? 0) > 0): ?><div class="muted small"><?= e(money((int)$i['damage_stock'] * (float)$i['price'])) ?></div><?php endif; ?></td><?php endif; ?>
        <td data-label="<?= e(t('th.status')) ?>"><span class="badge <?= $i['is_active'] ? 'b-green' : 'b-grey' ?>"><?= e($i['is_active'] ? t('common.active') : t('items.hidden')) ?></span></td>
        <td class="actions">
          <a class="btn btn-ghost btn-sm" href="<?= e(url('stall/items.php?edit=' . $iid)) ?>"><?= e(t('common.edit')) ?></a>
          <form method="post" class="inline">
            <?= csrf_field() ?><input type="hidden" name="cat" value="<?= e($cat) ?>"><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= $iid ?>">
            <button class="btn btn-ghost btn-sm"><?= e($i['is_active'] ? t('items.hide') : t('items.show')) ?></button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="muted small"><?= e(t('items.hidden_note')) ?></p>
  <?php endif; ?>
</section>
<script>(function(){var q=document.getElementById('itemSearch'),t=document.getElementById('itemTbl');if(!q||!t)return;q.addEventListener('input',function(){var v=q.value.trim().toLowerCase(),rows=t.querySelectorAll('tbody tr'),exact=false;/* a complete barcode / ISBN typed: show ONLY that item, not the ones that merely contain it */if(v!=='')rows.forEach(function(r){if(r.dataset.bc===v||r.dataset.isbn===v)exact=true;});rows.forEach(function(r){var d=r.dataset;r.hidden=v!==''&&(exact?!(d.bc===v||d.isbn===v):(d.nm||'').indexOf(v)<0&&(d.bc||'').indexOf(v)<0&&(d.isbn||'').indexOf(v)<0);});});})();</script>
<?php endif; ?>
<?php render_footer(); ?>
