<?php
/** The day whose menu is sold: always the current business day, except on the Self order page (it sets the date the stall admin picked) */
function sale_day(?string $set = null): string { static $d = null; if ($set !== null) $d = $set; return $d ?? business_date(); }
/** Id of the menu of the current business day (the day starts at 2 AM), 0 = no menu => nothing is shown / sold in that category. Safe if the menus table does not exist yet. */
function today_menu_id(string $cat = 'nasta', int $stall = -1): int {
    static $cache = [];
    if ($stall < 0) $stall = menu_ctx_stall();   // the stall in question: a stall that made its OWN menu for the day uses it, every other stall the Super Admin's menu
    if (!menu_stall_ready()) $stall = 0;
    $d = sale_day(); $k = ev() . '|' . $cat . '|' . $d . '|' . $stall;   // the menu of the current event and category
    if (!isset($cache[$k])) {
        try {
            if (menu_stall_ready()) { $st = db()->prepare('SELECT id FROM menus WHERE event_id = ? AND category = ? AND menu_date = ? AND stall_id IN (0, ?) ORDER BY stall_id DESC LIMIT 1'); $st->execute([ev(), $cat, $d, $stall]); }
            else { $st = db()->prepare('SELECT id FROM menus WHERE event_id = ? AND category = ? AND menu_date = ?'); $st->execute([ev(), $cat, $d]); }
            $cache[$k] = (int)$st->fetchColumn();
        }
        catch (Throwable $e) { $cache[$k] = 0; }
    }
    return $cache[$k];
}
/** menus.stall_id there? (upgrade.sql section 64: a Stall Admin can make the menu of his own stall) */
function menu_stall_ready(): bool {
    static $ok = null;
    if ($ok === null) { try { $ok = schema_has("SHOW COLUMNS FROM menus LIKE 'stall_id'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}
/** Every item list is in BARCODE sequence: the letters, then the number (IS002 before IS0010), then the size (-1, -2); an item without a barcode comes last, by name.
 *  code_order_sql() = the ORDER BY part for a table with barcode / name / id (items, bom_items); code_cmp() = the same rule in PHP. The ticked sequence of a combo and of a menu (Coupon Cashier page) stays as it was ticked. */
function code_order_sql(string $a = 'i.', bool $has = true): string {
    if (!$has || !barcode_ready()) return $a . 'name, ' . $a . 'id';
    $b = "TRIM(COALESCE({$a}barcode, ''))";
    return "($b = ''), REGEXP_SUBSTR($b, '^[^0-9]*'), CAST(REGEXP_SUBSTR($b, '[0-9]+') AS UNSIGNED), CHAR_LENGTH($b), $b, {$a}name, {$a}id";
}
function code_key(string $b): array {
    $b = trim($b); preg_match('/^([^0-9]*)([0-9]*)/', $b, $m);
    return [$b === '' ? 1 : 0, mb_strtoupper($m[1] ?? ''), (int)($m[2] ?? 0), mb_strlen($b), mb_strtoupper($b)];
}
function code_cmp(string $x, string $y): int { return code_key($x) <=> code_key($y); }
/** Rows that carry an item id (lines of orders, returns, reports ...) in barcode sequence. $grp = a column that stays together in front of it (order_id ...). $tab = items | bom_items. Rows with the same place keep their order. */
function by_code(array $rows, string $k = 'item_id', string $grp = '', string $tab = 'items'): array {
    static $c = []; if (count($rows) < 2 || ($tab === 'items' && !barcode_ready())) return $rows;
    $c[$tab] ??= []; $ids = [];
    foreach ($rows as $r) { $i = (int)($r[$k] ?? 0); if ($i > 0 && !isset($c[$tab][$i])) $ids[$i] = $i; }
    foreach (array_chunk($ids, 500) as $p) {
        foreach ($p as $i) $c[$tab][$i] = code_key('');
        foreach (db()->query('SELECT id, barcode FROM ' . ($tab === 'bom_items' ? 'bom_items' : 'items') . ' WHERE id IN (' . implode(',', $p) . ')')->fetchAll() as $r) $c[$tab][(int)$r['id']] = code_key((string)$r['barcode']);
    }
    $no = code_key(''); $m = $c[$tab];
    $cmp = fn($x, $y) => ($grp !== '' ? (int)$x[$grp] <=> (int)$y[$grp] : 0) ?: (($m[(int)($x[$k] ?? 0)] ?? $no) <=> ($m[(int)($y[$k] ?? 0)] ?? $no));
    if (array_is_list($rows)) usort($rows, $cmp); else uasort($rows, $cmp);
    return $rows;
}
/** compares two item NAMES by the (first) barcode of the item with this name in the open event: for the reports that are grouped by name */
function code_name_cmp(string $x, string $y): int {
    static $c = []; $e = ev();
    if (!isset($c[$e])) { $c[$e] = []; if (barcode_ready()) foreach (db()->query('SELECT i.name FROM items i WHERE i.event_id = ' . (int)$e . ' ORDER BY ' . code_order_sql())->fetchAll(PDO::FETCH_COLUMN) as $n => $v) $c[$e][mb_strtolower(trim((string)$v))] ??= $n; }
    $f = fn(string $v): int => $c[$e][mb_strtolower(trim($v))] ?? $c[$e][mb_strtolower(trim((string)preg_replace('/ \([^()]*\)$/u', '', $v)))] ?? PHP_INT_MAX;   // "Khichu (₹50)" stands where Khichu stands
    return ($f($x) <=> $f($y)) ?: strnatcasecmp($x, $y);
}
/** ORDER BY for the item list of the Coupon Cashier: the sequence in which the items were TICKED in the menu (first ticked = first shown). Goes with stall_sale_items_sql (mpos). */
function sale_items_order(): string { return ' ORDER BY (mpos IS NULL), mpos, ' . code_order_sql(); }

/** Items a stall can sell. stock = the stall's real stock; it goes down only when a seller of THIS stall delivers the item (whichever stall the order came from).
 *  Params: [stallId]. Columns: id, name, price, weight, pack_charge, stock */
/** $reserve = true (Coupon Cashier ordering): the stock shown / allowed is what the stall really has LEFT = stall stock minus the packets already ordered but not yet delivered (pending orders of every cashier of the stall) */
function stall_sale_items_sql(string $extra = '', string $cat = 'nasta', bool $reserve = false): string {
    if (!cat_valid($cat)) $cat = 'nasta';
    require_once __DIR__ . '/orders.php';   // order_items_has_is_open()
    $tm = today_menu_id($cat);
    $pr = ctry_price_sql('si.stall_id'); $pk = ctry_price_sql('si.stall_id', 'i', 'pack_charge');   // the price in the country of the stall
    return 'SELECT i.id, i.name, i.category, ' . $pr . ' AS price, i.weight, ' . $pk . ' AS pack_charge, ' . (disc_ready() ? 'i.discount_pct' : '0') . ' AS discount_pct,
            (SELECT mi.sort_order FROM menu_items mi WHERE mi.menu_id = ' . $tm . ' AND mi.item_id = i.id) AS mpos,
            ' . (menu_counter_ready() ? '(SELECT GROUP_CONCAT(DISTINCT es.counter ORDER BY es.counter) FROM menus em JOIN menu_item_sellers es ON es.menu_id = em.id JOIN users cu ON cu.id = es.seller_id AND cu.stall_id = si.stall_id AND cu.is_active = 1
                WHERE em.event_id = ' . (int)ev() . ' AND em.menu_date = \'' . sale_day() . '\' AND es.item_id = i.id AND es.counter IS NOT NULL)' : 'NULL') . ' AS counters,
            ' . ($reserve ? 'GREATEST(si.stock - COALESCE((SELECT SUM(oi.qty - oi.delivered_qty) FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE oi.item_id = i.id AND o.stall_id = si.stall_id AND ' . (function_exists('order_items_has_is_open') && order_items_has_is_open() ? 'oi.is_open = 1' : 'oi.delivered_qty < oi.qty') . held_sql('o') . '), 0), 0)' : 'si.stock') . ' AS stock, ' . ($reserve ? 'si.stock AS stall_stock, COALESCE((SELECT SUM(oi.qty - oi.delivered_qty) FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE oi.item_id = i.id AND o.stall_id = si.stall_id AND ' . (function_exists('order_items_has_is_open') && order_items_has_is_open() ? 'oi.is_open = 1' : 'oi.delivered_qty < oi.qty') . held_sql('o') . '), 0) AS unsold, ' : '') . ctry_stop_sql($pr, stopped_sql()) . ' AS stopped
            FROM items i JOIN stall_items si ON si.item_id = i.id AND si.stall_id = ?
            WHERE i.event_id = ' . (int)ev() . ' AND i.category = \'' . $cat . '\' AND i.is_active = 1 AND i.stock_only = 0 AND EXISTS (SELECT 1 FROM users u WHERE u.role = \'seller\' AND u.category = i.category AND u.stall_id = si.stall_id AND u.is_active = 1 AND ' . eff_seller_sql('i.id', "'" . sale_day() . "'", 'u.id') . ')
            AND (' . $tm . ' > 0 AND EXISTS (SELECT 1 FROM menu_items mi2 WHERE mi2.menu_id = ' . $tm . ' AND mi2.item_id = i.id))' . $extra;   // no menu today = nothing is sold
}

/** The Coupon Cashier sees no item although a menu exists: find out why (shown on his page). Returns '' when there is nothing to explain, else a lang key (+ params).
 *  Items are shown only when: a menu exists for today AND an active seller of THE CASHIER'S STALL (same category) is chosen for the item in that menu AND the stall has the stock row. */
function cashier_empty_why(int $stallId, string $cat): array {
    $pdo = db(); $tm = today_menu_id($cat);
    if ($tm < 1) return ['key' => 'shop.why_nomenu', 'p' => ['date' => business_date()]];
    if (dn_on($stallId) && !dn_active($stallId)) return ['key' => 'dn.why_noperson', 'p' => []];   // Order person Yes, but nobody is created yet
    $q = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'seller' AND category = ? AND stall_id = ? AND is_active = 1"); $q->execute([$cat, $stallId]);
    if ((int)$q->fetchColumn() < 1) return ['key' => 'shop.why_noseller', 'p' => []];
    $q = $pdo->prepare('SELECT COUNT(*) FROM menu_items mi WHERE mi.menu_id = ?'); $q->execute([$tm]);
    if ((int)$q->fetchColumn() < 1) return ['key' => 'shop.why_noitems', 'p' => []];
    if (menu_alloc_ready()) {
        $q = $pdo->prepare("SELECT COUNT(DISTINCT es.item_id) FROM menu_item_sellers es JOIN users u ON u.id = es.seller_id AND u.role = 'seller' AND u.is_active = 1 AND u.stall_id = ? WHERE es.menu_id = ?"); $q->execute([$stallId, $tm]);
        if ((int)$q->fetchColumn() < 1) return ['key' => 'shop.why_menu_seller', 'p' => []];
    }
    return [];
}

const MAX_COUNTER = 20;

/** Is stall_items.stop_day there? (safe to deploy the code before the SQL is run) */
function stop_ready(): bool {
    static $ok = null;
    if ($ok === null) { try { $ok = schema_has("SHOW COLUMNS FROM stall_items LIKE 'stop_day'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}
/** SQL expression (1/0): the stall admin stopped this item today (si = alias of stall_items). The stop ends by itself with the business day. */
function stopped_sql(string $si = 'si'): string { return stop_ready() ? "($si.stop_day = '" . business_date() . "')" : '0'; }

/** Is menu_item_sellers.counter there? (safe to deploy the code before the SQL is run) */
function menu_counter_ready(): bool {
    static $ok = null;
    if ($ok === null) { try { $ok = menu_alloc_ready() && schema_has("SHOW COLUMNS FROM menu_item_sellers LIKE 'counter'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

/** Is the per-menu seller table there? (safe to deploy the code before the SQL is run) */
function menu_alloc_ready(): bool {
    static $ok = null;
    if ($ok === null) { try { $ok = schema_has("SHOW TABLES LIKE 'menu_item_sellers'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}
/** SQL condition: seller $seller (column or int) is the seller of item $item on business day $day (column/expression/quoted date).
 *  If the menu of that day gives the item its own sellers, ONLY those are the sellers that day. Otherwise the default sellers of the item are used.
 *  So an order is always seen by the sellers of the day it was taken - a later change of sellers never moves old orders. */
function eff_seller_sql(string $item, string $day, string $seller): string {
    $ev = (int)ev();
    $def = "EXISTS (SELECT 1 FROM item_sellers ds WHERE ds.item_id = $item AND ds.seller_id = $seller)";
    if (!menu_alloc_ready()) return "($def)";
    return "(EXISTS (SELECT 1 FROM menus em JOIN menu_item_sellers es ON es.menu_id = em.id WHERE em.event_id = $ev AND em.menu_date = $day AND es.item_id = $item AND es.seller_id = $seller)
        OR ($def AND NOT EXISTS (SELECT 1 FROM menus em2 JOIN menu_item_sellers es2 ON es2.menu_id = em2.id WHERE em2.event_id = $ev AND em2.menu_date = $day AND es2.item_id = $item)))";
}
/** Order interference between stalls (Settings > Menu time). ON (default, as always): the sellers of an item in ANY stall see and deliver an order that has the item.
 *  OFF: only the sellers of the stall whose Coupon Cashier took the order. */
function order_cross_on(): bool { return setting_get('order_cross_stall', '1') !== '0'; }
/** Menu permission (Settings > Menu time): ON = the Stall Admin of a ticked stall can make the menu of his own stall on the Menu page. OFF (default) = the card is hidden. */
function smk_perm_on(): bool { return setting_get('stall_menu_perm', '0') === '1' && menu_stall_ready(); }
/** the ticked stalls (null = the list was never saved: every stall, as before) */
function smk_stall_ok(int $stallId): bool { $l = setting_ids_get('stall_menu_stalls'); return $stallId > 0 && smk_perm_on() && ($l === null || in_array($stallId, $l, true)); }
/** extra SQL condition (starts with ' AND '): while interference is OFF the seller must belong to the stall of the order. $orderStall = column of the order's stall, $seller = seller id column */
function seller_stall_sql(string $orderStall, string $seller): string {
    return order_cross_on() ? '' : " AND (SELECT us.stall_id FROM users us WHERE us.id = $seller) = $orderStall";
}
/** SQL expression: business day of an order timestamp column */
function biz_day_sql(string $col): string { return "DATE(DATE_SUB($col, INTERVAL " . (int)DAY_ROLLOVER_HOUR . ' HOUR))'; }

/** extra OR-part: an upcoming/today menu gives the item to a seller of the stall (placeholder = stall id). */
function stock_menu_sellers_sql(string $item, string $alias, string $stallPh): string {
    if (!menu_alloc_ready()) return '';
    return " OR EXISTS (SELECT 1 FROM menu_item_sellers mis JOIN menus mm ON mm.id = mis.menu_id JOIN users $alias ON $alias.id = mis.seller_id AND $alias.stall_id = $stallPh AND $alias.is_active = 1 WHERE mis.item_id = $item AND mm.event_id = " . (int)ev() . " AND mm.menu_date >= '" . business_date() . "')";
}

/** Items that can be ordered as stock. Params: [stallId, stallId, stallId, stallId]. Columns: id, name, stock (stall), stock_only, warehouse_stock.
 *  Stock-only items (made by the super admin) are for every stall; normal items only where a seller of that stall has them. */
/** (a category that is OFF has no sellers or menus: every item of it can still be ordered as stock)
 *  SQL condition: the category column is one of the OFF categories (Settings > Categories). Without any OFF category it is false. */
/** categories without sellers / menus: OFF ones, and the ones that use the Barcode system (their items are handed over by the user himself) */
function sellerless_cats(): array {
    $off = cash_cats_off(); $out = [];
    foreach (cat_all() as $c) if (in_array($c, $off, true) || cat_mode($c) === 'barcode') $out[] = $c;
    return $out;
}
function off_not_sql(string $col): string { $l = sellerless_cats(); return $l ? "$col NOT IN ('" . implode("','", $l) . "')" : '1 = 1'; }
function off_cats_sql(string $col): string {
    $l = sellerless_cats();
    return $l ? "$col IN ('" . implode("','", $l) . "')" : '1 = 0';
}
/** the same for ONE stall: with an Order person (Yes) no category of it needs a Serving */
function noserv_sql(int $sid, string $col): string { return dn_on($sid) ? '1 = 1' : off_cats_sql($col); }
/** SQL condition: the item is on a menu of today or of a later day (a stall admin may order / return stock only for menu items) */
function in_menu_from_today_sql(string $item = 'i.id'): string {
    return 'EXISTS (SELECT 1 FROM menu_items mx JOIN menus mxm ON mxm.id = mx.menu_id WHERE mx.item_id = ' . $item . ' AND mxm.event_id = ' . (int)ev() . " AND mxm.menu_date >= '" . business_date() . "')";
}
/** SQL part: the item (alias $item) is on TODAY's menu of its category - the menu this stall uses (its own, else the Super Admin's) - and a seller of the stall has it today. Params: [stallId]. */
function stall_today_menu_sql(int $stallId, string $item = 'i'): string {
    $or = [];
    foreach (array_keys(cat_rows()) as $c) { $m = today_menu_id((string)$c, $stallId); if ($m > 0) $or[] = "($item.category = '" . str_replace("'", '', (string)$c) . "' AND EXISTS (SELECT 1 FROM menu_items tmi WHERE tmi.menu_id = $m AND tmi.item_id = $item.id))"; }
    return $or ? '(' . implode(' OR ', $or) . ')' : '0=1';
}
/** $todayMenu (Stall Admin's stock ORDER page): only the items of today's menu of this stall can be ordered, plus the stock-only items. Params then: [stallId, stallId, stallId]. */
function stock_order_items_sql(bool $todayMenu = false, int $stallId = 0): string {
    $pr = ctry_price_sql($stallId) . ' AS price';
    if ($todayMenu) {
        return 'SELECT i.id, i.name, ' . item_code_sel() . 'i.category, ' . $pr . ', COALESCE(si.stock, 0) AS stock, i.stock_only, i.warehouse_stock
            FROM items i LEFT JOIN stall_items si ON si.item_id = i.id AND si.stall_id = ?
            WHERE i.event_id = ' . (int)ev() . ' AND i.is_active = 1 AND ((i.stock_only = 0 AND si.item_id IS NOT NULL AND ' . stall_today_menu_sql($stallId) . ' AND (EXISTS (SELECT 1 FROM users u WHERE u.role = \'seller\' AND u.stall_id = ? AND u.is_active = 1 AND ' . eff_seller_sql('i.id', "'" . business_date() . "'", 'u.id') . ') OR ' . noserv_sql($stallId, 'i.category') . '))
                                       OR (i.stock_only = 1 AND (i.stall_id IS NULL OR i.stall_id = ?)))
            ORDER BY ' . code_order_sql();
    }
    return 'SELECT i.id, i.name, ' . item_code_sel() . 'i.category, ' . $pr . ', COALESCE(si.stock, 0) AS stock, i.stock_only, i.warehouse_stock
            FROM items i LEFT JOIN stall_items si ON si.item_id = i.id AND si.stall_id = ?
            WHERE i.event_id = ' . (int)ev() . ' AND i.is_active = 1 AND ((i.stock_only = 0 AND si.item_id IS NOT NULL AND (EXISTS (SELECT 1 FROM item_sellers x JOIN users u ON u.id = x.seller_id AND u.stall_id = ? AND u.is_active = 1 WHERE x.item_id = i.id)' . stock_menu_sellers_sql('i.id', 'u2', '?') . ') AND ' . in_menu_from_today_sql() . ')
                                       OR (i.stock_only = 0 AND ' . noserv_sql($stallId, 'i.category') . ' AND ' . in_menu_from_today_sql() . ')
                                       OR (i.stock_only = 1 AND (i.stall_id IS NULL OR i.stall_id = ?)))
            ORDER BY ' . code_order_sql();
}

/** Category (garam / namkeen / ice) of a user or seller. Falls back to garam (nasta) for an old row. */
function user_category(int $uid): string {
    static $c = [];
    if (!isset($c[$uid])) { try { $q = db()->prepare('SELECT category FROM users WHERE id = ?'); $q->execute([$uid]); $v = (string)$q->fetchColumn(); } catch (Throwable $e) { $v = ''; } $c[$uid] = cat_valid($v) ? $v : 'nasta'; }
    return $c[$uid];
}

/** Table user_extra_cats (upgrade.sql section 60) there? (safe to deploy the code before the SQL is run) */
function uec_ready(): bool {
    static $ok = null;
    if ($ok === null) { try { $ok = schema_has("SHOW TABLES LIKE 'user_extra_cats'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}
/** The categories a Coupon Cashier works with: his own first, then the extra ones the stall still has ON. All of them are of ONE order system: Scan & Delivery with Scan & Delivery, Barcode with Barcode (the two have different order pages). */
function user_cats(int $uid): array {
    static $c = [];
    if (isset($c[$uid])) return $c[$uid];
    $prim = user_category($uid); $out = [$prim];
    if (uec_ready()) {   // (the extras of the primary's own order system only)
        try {
            $q = db()->prepare('SELECT x.cat_key, u.stall_id FROM user_extra_cats x JOIN users u ON u.id = x.user_id WHERE x.user_id = ?'); $q->execute([$uid]);
            foreach ($q->fetchAll() as $r) { $k = (string)$r['cat_key']; if (cat_valid($k) && cat_mode($k) === cat_mode($prim) && stall_cat_ok((int)$r['stall_id'], $k) && !in_array($k, $out, true)) $out[] = $k; }
        } catch (Throwable $e) { /* only his own category */ }
    }
    $o = array_flip(cat_all()); usort($out, fn($a, $b) => ($a === $prim ? -1 : ($b === $prim ? 1 : ($o[$a] ?? 99) <=> ($o[$b] ?? 99))));
    return $c[$uid] = $out;
}
/** the categories of a cashier that can really be used now (ON for his stall) */
function user_cats_usable(int $uid, int $stallId): array { return array_values(array_filter(user_cats($uid), fn($c) => stall_cat_ok($stallId, $c) && cat_is_on($c, $stallId) && !stall_cat_pending($stallId, $c))); }

/** Barcode system: the items of EVERY category of a cashier (one cart, items of all of them). $par = the params after the stall id. */
function stall_barcode_items_multi(PDO $pdo, int $stallId, array $cats, string $extra = '', array $par = []): array {
    $o = [];
    foreach ($cats as $c) { $q = $pdo->prepare(stall_barcode_items_sql($extra, (string)$c)); $q->execute(array_merge([$stallId], $par)); foreach ($q->fetchAll() as $r) $o[] = $r; }
    return mp_rows($o, $stallId);
}
/** Does this Coupon Cashier work on the Barcode page? Yes when his first usable category is a Barcode one (when none is usable: when his own category is a Barcode one of the stall). */
function user_is_barcode(int $uid, int $stallId): bool {
    $c = user_cats_usable($uid, $stallId);
    if ($c) return cat_is_barcode((string)$c[0], $stallId);
    $p = user_category($uid); return cat_is_barcode($p, $stallId) && stall_cat_ok($stallId, $p);
}

/** A stall made AFTER the items (or one that got a new category) has no stock rows yet, so its menu / cashier page would be empty: it gets the missing rows (stock 0) like every other stall.
 *  Looks first (one fast read), writes only when a row is really missing. */
function stall_rows_ensure(int $stallId): void {
    $x = "FROM stalls s JOIN items i ON i.event_id = s.event_id AND i.stock_only = 0 AND i.is_active = 1" . (catdyn_ready() ? ' JOIN stall_categories sc ON sc.stall_id = s.id AND sc.cat_key = i.category' : '')
       . " LEFT JOIN stall_items si ON si.item_id = i.id AND si.stall_id = s.id WHERE s.id = ? AND s.type = 'food' AND si.item_id IS NULL";
    try {
        $q = db()->prepare("SELECT i.id $x"); $q->execute([$stallId]); $ids = $q->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_chunk($ids, 200) as $c) db()->exec('INSERT IGNORE INTO stall_items (item_id, stall_id, stock) VALUES ' . implode(',', array_map(fn($i) => '(' . (int)$i . ',' . $stallId . ',0)', $c)));
    } catch (Throwable $e) { error_log('[OMS stall rows] ' . $e->getMessage()); }
}

/** Barcode system: the items a user can scan and sell in his stall - every active item of his category that has a stall stock row (no sellers / menu needed). Params: [stallId]. */
function stall_barcode_items_sql(string $extra = '', string $cat = 'nasta', ?string $order = null): string {
    if (!cat_valid($cat)) $cat = 'nasta';
    $order ??= ' ORDER BY (SELECT MIN(mo.sort_order) FROM menu_items mo WHERE mo.menu_id = ' . today_menu_id($cat) . ' AND mo.item_id = i.id), ' . code_order_sql();   // the sequence of the ticks in the menu
    $pr = ctry_price_sql('si.stall_id'); $pk = ctry_price_sql('si.stall_id', 'i', 'pack_charge');
    return 'SELECT i.id, i.name, i.category, ' . $pr . ' AS price, i.weight, ' . $pk . ' AS pack_charge, ' . (barcode_ready() ? 'i.barcode' : 'NULL') . ' AS barcode, ' . (is_book() && isbn_ready() ? 'i.isbn' : 'NULL') . ' AS isbn, ' . (disc_ready() ? 'i.discount_pct' : '0') . ' AS discount_pct, si.stock, ' . ctry_stop_sql($pr, stopped_sql()) . ' AS stopped
            FROM items i JOIN stall_items si ON si.item_id = i.id AND si.stall_id = ?
            WHERE i.event_id = ' . (int)ev() . ' AND i.category = \'' . $cat . '\' AND i.is_active = 1 AND i.stock_only = 0
            AND (' . today_menu_id($cat) . ' > 0 AND EXISTS (SELECT 1 FROM menu_items mi2 WHERE mi2.menu_id = ' . today_menu_id($cat) . ' AND mi2.item_id = i.id))' . $extra . $order;
}


/* ===== Godown ON / OFF (Stock Items page of the godown admin) =====
 * Category ON  = the items are managed by the godown: a stall admin must ORDER their stock (item switches are shown, all ON by default).
 * Category OFF (or one item OFF) = the stall admin adds the stock to his own stall directly. Stored per event in event_settings. */
function gd_list(string $k): array { $v = (string)setting_get($k, ''); return $v === '' ? [] : array_values(array_filter(explode(',', $v), fn($x) => $x !== '')); }
/** Settings > Godown reset: ON (default, as always) = the Godown admin can NOT add stock to the godown (only the super admin does); OFF = he can add it on his Stock page */
function gd_add_locked(): bool { return setting_get('gd_add_lock', '1') !== '0'; }
function gd_cat_on(string $c): bool { return !in_array($c, gd_list('gd_cat_off'), true); }
function gd_item_on(int $id, string $c): bool { return gd_cat_on($c) && !in_array((string)$id, gd_list('gd_item_off'), true); }
function gd_set_cat(string $c, bool $on, array $itemIds = []): void {
    $l = array_diff(gd_list('gd_cat_off'), [$c]); if (!$on) $l[] = $c; setting_set('gd_cat_off', implode(',', array_unique($l)));
    if ($on && $itemIds) setting_set('gd_item_off', implode(',', array_diff(gd_list('gd_item_off'), array_map('strval', $itemIds))));   // category ON = every item ON again
}
function gd_set_item(int $id, bool $on): void {
    $l = array_diff(gd_list('gd_item_off'), [(string)$id]); if (!$on) $l[] = (string)$id; setting_set('gd_item_off', implode(',', array_unique($l)));
}
function dst_ready(): bool {
    static $ok = null;
    if ($ok === null) { try { $ok = schema_has("SHOW TABLES LIKE 'stall_direct_stock'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

/** Godown pages: SELECT part that brings an item's barcode (and book ISBN) along, e.g. item_code_sel('i.') -> "i.barcode AS barcode, i.isbn AS isbn, " */
function item_code_sel(string $a = 'i.'): string {
    return (barcode_ready() ? $a . 'barcode AS barcode, ' : 'NULL AS barcode, ') . (is_book() && isbn_ready() ? $a . 'isbn AS isbn, ' : 'NULL AS isbn, ');
}
/** Small barcode number shown next to an item name (nothing when the item has no barcode) */
function item_code_tag(array $i): string {
    $c = trim((string)($i['barcode'] ?? '')); if ($c === '') $c = trim((string)($i['isbn'] ?? ''));
    return $c === '' ? '' : ' <span class="muted small mono bc-tag">▥ ' . e($c) . '</span>';
}

/** Stock of an item in a stall that is NOT held by coupons already taken (taken but not yet given, suspected ones excluded). A return / damage / gift may only take this much,
 *  otherwise the seller later finds "not enough stock in your stall" for a coupon that was already sold. Call inside the transaction (it locks the stock row). */
function stall_free_stock(PDO $pdo, int $stallId, int $itemId): int {
    $l = $pdo->prepare('SELECT stock FROM stall_items WHERE stall_id = ? AND item_id = ? FOR UPDATE'); $l->execute([$stallId, $itemId]); $stock = (int)$l->fetchColumn();
    $h = $pdo->prepare('SELECT COALESCE(SUM(oi.qty - oi.delivered_qty), 0) FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE oi.item_id = ? AND o.stall_id = ? AND oi.delivered_qty < oi.qty' . held_sql('o'));
    $h->execute([$itemId, $stallId]);
    return max(0, $stock - (int)$h->fetchColumn());
}
/** throws when more than the free stock is asked for */
function stall_free_guard(PDO $pdo, int $stallId, int $itemId, int $qty, string $name): void {
    $free = stall_free_stock($pdo, $stallId, $itemId);
    if ($qty > $free) throw new RuntimeException(t('sr.err_held', ['name' => $name, 'n' => $free]));
}
