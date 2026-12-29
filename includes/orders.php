<?php
/**
 * Fetches orders + items + delivery log together.
 * In $where use only the aliases `o` (orders) and `u` (users); values always go through $params.
 */
/** SQL condition (alias o) for orders that contain at least one item assigned to the seller; $pendingOnly: only items not fully delivered. Params: [sellerId] */
function seller_scope_sql(bool $pendingOnly = false, bool $suspected = false): string {   // $suspected: only the suspected orders instead of leaving them out
    // order_items.is_open (generated: delivered_qty < qty, indexed) makes the "pending" list fast however many old orders exist; falls back if the column is not there yet
    // the sellers of an item are the ones chosen for the day the order was taken (see eff_seller_sql)
    // pending list: start from the few open lines (indexed), not from every order of the event
    $open = $pendingOnly && order_items_has_is_open() ? ' AND o.id IN (SELECT ox.order_id FROM order_items ox WHERE ox.is_open = 1)' : '';
    return order_event_sql('o') . $open . ($suspected ? ' AND ' . suspect_is_sql('o') : suspect_not_order_sql('o')) . ' AND EXISTS (SELECT 1 FROM (SELECT ? AS sid) p JOIN order_items sx ON sx.order_id = o.id WHERE ' . eff_seller_sql('sx.item_id', biz_day_sql('o.created_at'), 'p.sid') . seller_stall_sql('o.stall_id', 'p.sid')
         . ($pendingOnly ? (order_items_has_is_open() ? ' AND sx.is_open = 1' : ' AND sx.delivered_qty < sx.qty') : '') . ')';
}
/** The same rule as seller_scope_sql() for the orders of ONE business day (the counter's lists): the items this seller has on that day are looked up once,
 *  so the database does not have to work them out again for every order (with 20000 orders a day that took seconds). No placeholders. */
/** the delivery record (how it was delivered + from which phone) needs upgrade.sql section 85 */
function dlv_record_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM deliveries LIKE 'device'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** the phone / computer of the serving person: its kind + the short name the page keeps on it ("Android K7F2"). The same phone always has the same name. */
function dlv_device($id): string {
    $id = is_string($id) && preg_match('/^[A-Z0-9]{4}$/', $id) ? $id : ''; $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? ''); $k = '';
    foreach (['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows', 'Macintosh' => 'Mac', 'Linux' => 'Linux'] as $w => $n) if (stripos($ua, $w) !== false) { $k = $n; break; }
    return trim($k . ' ' . $id);
}
function serving_scan_only(): bool { return setting_get('serving_scan_only', '0') === '1'; }   // Settings > Other setting. ON = the Serving gives items only from an opened coupon (scan / code); Pending and All orders show only the counts
/** the items this seller gives on that day, as "1,2,3" ("0" = none) */
function seller_day_items(PDO $pdo, int $sellerId, string $day): string {
    $q = $pdo->prepare('SELECT i.id FROM (SELECT ? AS sid) p JOIN items i ON i.event_id = ' . (int)ev() . ' WHERE ' . eff_seller_sql('i.id', '?', 'p.sid'));
    $q->execute(array_merge([$sellerId], array_fill(0, substr_count(eff_seller_sql('i.id', '?', 'p.sid'), '?'), $day)));
    return implode(',', array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN))) ?: '0';
}
/** Serving > Pending: what still has to be given of today's coupons, per item (the same coupons as the Pending list), grouped by category: [['cat','qty','items' => [['name','code','qty']]]] */
function seller_pending_items(PDO $pdo, int $sellerId): array {
    $ids = seller_day_items($pdo, $sellerId, business_date());
    $own = order_cross_on() ? '' : ' AND o.stall_id = (SELECT us.stall_id FROM users us WHERE us.id = ' . $sellerId . ')';
    $q = $pdo->prepare('SELECT i.id, i.name, i.category, ' . (barcode_ready() ? 'i.barcode' : 'NULL') . ' AS code, x.qty FROM (SELECT oi.item_id, SUM(oi.qty - oi.delivered_qty) AS qty FROM order_items oi JOIN orders o ON o.id = oi.order_id
        WHERE ' . order_event_sql('o') . suspect_not_order_sql('o') . $own . " AND o.created_at >= ? AND oi.item_id IN ($ids) AND " . (order_items_has_is_open() ? 'oi.is_open = 1' : 'oi.delivered_qty < oi.qty') . ' GROUP BY oi.item_id) x JOIN items i ON i.id = x.item_id ORDER BY ' . code_order_sql());
    $q->execute([today_start()]); $out = [];
    foreach ($q->fetchAll() as $r) { $c = (string)$r['category']; $out[$c] = $out[$c] ?? ['cat' => cat_name($c), 'qty' => 0, 'items' => []]; $out[$c]['qty'] += (int)$r['qty']; $out[$c]['items'][] = ['name' => $r['name'], 'code' => (string)$r['code'], 'qty' => (int)$r['qty']]; }
    $s = []; foreach (cat_all() as $c) if (isset($out[$c])) { $s[] = $out[$c]; unset($out[$c]); }
    return array_merge($s, array_values($out));
}
function seller_day_scope_sql(PDO $pdo, int $sellerId, string $day, bool $pendingOnly = false): string {
    $ids = seller_day_items($pdo, $sellerId, $day);
    $own = order_cross_on() ? '' : ' AND o.stall_id = (SELECT us.stall_id FROM users us WHERE us.id = ' . $sellerId . ')';
    $open = !$pendingOnly ? '' : (order_items_has_is_open() ? ' AND sx.is_open = 1' : ' AND sx.delivered_qty < sx.qty');
    return order_event_sql('o') . suspect_not_order_sql('o') . $own . ($pendingOnly
        ? " AND o.id IN (SELECT sx.order_id FROM order_items sx WHERE sx.item_id IN ($ids)$open)"
        : " AND EXISTS (SELECT 1 FROM order_items sx WHERE sx.order_id = o.id AND sx.item_id IN ($ids))");
}
function order_items_has_is_open(): bool {
    static $has = null;
    if ($has === null) { try { $has = schema_has("SHOW COLUMNS FROM order_items LIKE 'is_open'"); } catch (Throwable $e) { $has = false; } }
    return $has;
}

/**
 * $sellerId: show only the items assigned to that seller (totals and status are then calculated from those items only).
 */
/** orders.group_id (upgrade.sql section 61): the parts of ONE cart that was split by category share it. Without the column every cart stays one order. */
function ogrp_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM orders LIKE 'group_id'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** WHERE part for "the order with this code, or any order of the same group" (placeholders: code, code) */
function order_code_group_sql(): string {
    return ogrp_ready() ? '(o.order_code = ? OR (o.group_id IS NOT NULL AND o.group_id IN (SELECT g.group_id FROM orders g WHERE g.order_code = ?)))' : '(o.order_code = ? AND ? = ?)';
}
function fetch_orders(PDO $pdo, string $where = '1=1', array $params = [], string $order = 'o.created_at DESC', int $limit = 100, ?int $sellerId = null): array {
    $st = $pdo->prepare("SELECT o.*, u.name AS customer, u.username AS username FROM orders o JOIN users u ON u.id = o.user_id
                         WHERE $where ORDER BY $order LIMIT " . (int)$limit);
    $st->execute($params);
    $rows = $st->fetchAll();
    if (!$rows) return [];

    $ids = array_column($rows, 'id');
    $stN = []; $sids = array_values(array_unique(array_map('intval', array_column($rows, 'stall_id'))));
    if ($sids) { $sq = $pdo->prepare('SELECT id, name FROM stalls WHERE id IN (' . implode(',', array_fill(0, count($sids), '?')) . ')'); $sq->execute($sids); $stN = array_column($sq->fetchAll(), 'name', 'id'); }   // stall name for the printed receipt
    $ph  = implode(',', array_fill(0, count($ids), '?'));

    if ($sellerId !== null) {
        $st = $pdo->prepare('SELECT oi.* FROM (SELECT ? AS sid) p JOIN order_items oi JOIN orders oo ON oo.id = oi.order_id WHERE oi.order_id IN (' . $ph . ') AND '
            . eff_seller_sql('oi.item_id', biz_day_sql('oo.created_at'), 'p.sid') . seller_stall_sql('oo.stall_id', 'p.sid') . ' ORDER BY oi.id');
        $st->execute(array_merge([$sellerId], $ids));
    } else {
        $st = $pdo->prepare("SELECT * FROM order_items WHERE order_id IN ($ph) ORDER BY id");
        $st->execute($ids);
    }
    $itemsByOrder = []; $itemIds = [];
    foreach (by_code($st->fetchAll()) as $it) { $itemsByOrder[$it['order_id']][] = $it; $itemIds[] = $it['id']; }

    $dels = [];
    if ($itemIds) {
        $ph2 = implode(',', array_fill(0, count($itemIds), '?'));
        $st = $pdo->prepare("SELECT d.order_item_id, d.qty, d.delivered_at, u.name AS by_name" . (dlv_record_ready() ? ', d.via, d.device' : ', NULL AS via, NULL AS device') . "
                             FROM deliveries d JOIN users u ON u.id = d.delivered_by
                             WHERE d.order_item_id IN ($ph2) ORDER BY d.delivered_at, d.id");
        $st->execute($itemIds);
        foreach ($st->fetchAll() as $d) {
            $dels[$d['order_item_id']][] = ['qty' => (int)$d['qty'], 'by' => $d['by_name'], 'at' => fmt_dt(strtotime($d['delivered_at']), false), 'via' => (string)$d['via'], 'dev' => (string)$d['device']];
        }
    }

    // counters of the sellers who hold each item (on the day the order was taken) in the stall that took it - shown on the printed receipt
    $cnt = [];   // day => item => stall => [counters]
    $catIds = [];
    foreach ($itemsByOrder as $lines) foreach ($lines as $l) $catIds[(int)$l['item_id']] = (int)$l['item_id'];
    $catIds = array_values($catIds);
    $dayOf = fn(array $o) => date('Y-m-d', strtotime($o['created_at']) - (int)DAY_ROLLOVER_HOUR * 3600);
    if ($catIds && menu_counter_ready()) {
        try {
            $inIt = implode(',', array_fill(0, count($catIds), '?'));
            $q = $pdo->prepare("SELECT es.item_id, u.stall_id, es.counter FROM menus em JOIN menu_item_sellers es ON es.menu_id = em.id JOIN users u ON u.id = es.seller_id AND u.is_active = 1 AND u.stall_id IS NOT NULL
                                WHERE em.event_id = " . (int)ev() . " AND em.menu_date = ? AND es.counter IS NOT NULL AND es.item_id IN ($inIt) ORDER BY es.counter");
            foreach (array_values(array_unique(array_map($dayOf, $rows))) as $day) {
                $q->execute(array_merge([$day], $catIds));
                foreach ($q->fetchAll() as $r) $cnt[$day][(int)$r['item_id']][(int)$r['stall_id']][(int)$r['counter']] = (int)$r['counter'];
            }
        } catch (Throwable $e) { error_log('[OMS counters] ' . $e->getMessage()); }
    }
    $cps = [];   // free coupons given on each order (Book stall)
    if (fcoupon_ready()) { $q = $pdo->prepare("SELECT order_id, coupon_name, combo_name FROM order_coupons WHERE order_id IN ($ph) ORDER BY id"); $q->execute($ids); foreach ($q->fetchAll() as $c) $cps[(int)$c['order_id']][] = ['name' => $c['coupon_name'], 'combo' => $c['combo_name']]; }
    // a seller's part of a combined cart carries the code that is PRINTED on the coupon (the one of the first part), not its own hidden code
    $vis = [];
    if ($sellerId !== null) {
        $gids = array_values(array_unique(array_filter(array_map(fn($r) => (int)($r['group_id'] ?? 0), $rows))));
        if ($gids) { $q = $pdo->prepare('SELECT id, order_code FROM orders WHERE id IN (' . implode(',', array_fill(0, count($gids), '?')) . ')'); $q->execute($gids); $vis = array_column($q->fetchAll(), 'order_code', 'id'); }
    }
    $out = [];
    foreach ($rows as $o) {
        $items = []; $tq = 0; $td = 0; $tw = 0.0; $ta = 0.0; $kst = kt_state($o); $kHas = false;   // $kHas: a line of it belongs to the kitchen (the others can be given at once)
        foreach ($itemsByOrder[$o['id']] ?? [] as $it) {
            $q = (int)$it['qty']; $dq = (int)$it['delivered_qty'];
            if (empty($it['kt_off'])) $kHas = true;
            $tq += $q; $td += $dq; $tw += $q * (float)$it['weight']; $ta += $q * (float)$it['price'];
            $items[] = [
                'id' => (int)$it['id'], 'name' => $it['item_name'], 'price' => (float)$it['price'], 'pack' => (float)$it['pack_charge'], 'weight' => (float)$it['weight'],
                'list' => isset($it['list_price']) && $it['list_price'] !== null ? (float)$it['list_price'] : null, 'disc' => (float)($it['discount_pct'] ?? 0), 'combo' => (string)($it['combo_name'] ?? ''),
                'qty' => $q, 'delivered' => $dq, 'pending' => $q - $dq, 'prep' => $kst === 'prep' && empty($it['kt_off']), 'no' => (int)($it['kt_no'] ?? 0), 'deliveries' => $dels[$it['id']] ?? [],
                'counters' => array_values($cnt[$dayOf($o)][(int)$it['item_id']][(int)$o['stall_id']] ?? (order_cross_on() ? array_replace(...($cnt[$dayOf($o)][(int)$it['item_id']] ?? [[]])) : [])),   // sellers of the order's stall; if the day's sellers are all in other stalls, theirs
            ];
        }
        $out[] = [
            'id' => (int)$o['id'], 'stall_name' => (string)($stN[(int)$o['stall_id']] ?? ''), 'barcode' => (cat_mode((string)($o['category'] ?? '')) === 'barcode'), 'code' => $vis[(int)($o['group_id'] ?? 0)] ?? $o['order_code'], 'customer' => $o['customer'], 'username' => $o['username'], 'payment' => $o['payment_method'],
            'total_qty' => $sellerId !== null ? $tq : (int)$o['total_qty'], 'total_weight' => $sellerId !== null ? $tw : (float)$o['total_weight'], 'total_amount' => $sellerId !== null ? $ta : (float)$o['total_amount'],
            'group' => (int)($o['group_id'] ?? 0), 'created_at' => $o['created_at'], 'created_label' => fmt_dt(strtotime($o['created_at'])),
            'refunded' => (float)($o['refund_total'] ?? 0), 'table' => (string)($o['table_no'] ?? ''), 'kitchen' => $kHas ? $kst : '', 'dine' => !empty($o['bill_id']),
            'status' => !$items ? 'refunded' : ($td === 0 ? 'pending' : ($td >= $tq ? 'delivered' : 'partial')),
            'items' => $items, 'coupons' => $cps[(int)$o['id']] ?? [], 'book' => function_exists('is_book') && is_book(),
        ];
    }
    return $out;
}
