<?php
/* ===== SUSPECTED REFUND (Settings > Other setting) =====
 * OFF (default) = nothing changes. ON = the stall admin of a ticked stall has a page with the suspected coupons of HIS stall (of any date) and refunds them directly: no request, no approval.
 * Only the packets that were never given are refunded, only of cash coupons (as everywhere). The refund is booked on the stall admin (refunds.user_id): he paid it, so it leaves the collected money (admin_refunds() in includes/user_collect.php).
 * No new tables: event_settings susp_refund_on / susp_refund_stalls. */
require_once __DIR__ . '/orders.php';
require_once __DIR__ . '/suspect.php';
require_once __DIR__ . '/refund.php';

function spr_on(): bool { return app_settings_ready() && setting_get('susp_refund_on', '0') === '1'; }
function spr_stalls(): array { return array_values(array_filter(array_map('intval', explode(',', (string)setting_get('susp_refund_stalls', ''))))); }
function spr_ok(int $stallId): bool { return $stallId > 0 && spr_on() && in_array($stallId, spr_stalls(), true); }

/** a stall admin with some categories: only the parts of his categories */
function spr_scope_sql(): string { $sc = cat_scope(); return $sc === null ? '' : " AND o.category IN ('" . implode("','", array_map(fn($c) => str_replace("'", '', $c), $sc)) . "')"; }
/** The suspected coupons of a stall (coupon date $day = day_pick()), newest first: [coupon key => cash to refund (null = online)]. $cats: only the coupons with one of these categories, [] = all.
 *  Counted exactly like "Suspected coupons (n)" of the stall report (suspect_summary()): the same categories, a coupon split by category is ONE coupon. */
function spr_keys(PDO $pdo, int $sid, array $day, array $cats = []): array {
    if (!suspect_on()) return [];
    $gk = ogrp_ready() ? 'COALESCE(o.group_id, o.id)' : 'o.id'; $par = [$sid];
    $sql = "SELECT $gk k, MAX(o.created_at) c, MAX(o.payment_method = 'cash') cash, SUM((SELECT SUM((oi.qty - oi.delivered_qty) * oi.price) FROM order_items oi WHERE oi.order_id = o.id)) amt, MAX(" . ($cats ? '1 = 1' . cat_exact_sql('o.category', implode(',', $cats)) : '1') . ') hit
            FROM orders o WHERE o.stall_id = ? AND ' . suspect_is_sql('o') . day_sql('o.created_at', $day, $par) . spr_scope_sql() . cat_pick_sql('o.category', '') . " GROUP BY $gk HAVING hit = 1 ORDER BY c DESC, k DESC";
    $q = $pdo->prepare($sql); $q->execute($par); $out = [];
    foreach ($q->fetchAll() as $r) $out[(int)$r['k']] = (int)$r['cash'] ? round((float)$r['amt'], 2) : null;
    return $out;
}
/** The details of these coupons, newest first. A coupon split by category is ONE coupon.
 *  [key, ids (its suspected orders), code (printed), user_id, created_at, taker, taker_un, pay, amt (to refund), pack, qtys (order line => packets), lines]. A stall admin with some categories sees only the parts of his categories. $keys = the coupons to load (spr_keys()). */
function spr_list(PDO $pdo, int $sid, array $keys): array {
    $keys = array_filter(array_map('intval', $keys)); if (!suspect_on() || !$keys) return [];
    $gk = ogrp_ready() ? 'COALESCE(o.group_id, o.id)' : 'o.id'; $par = [$sid];
    $sql = "SELECT o.id, $gk AS k, o.order_code, o.category, o.user_id, o.created_at, o.payment_method, u.name AS taker, u.username AS taker_un FROM orders o JOIN users u ON u.id = o.user_id
            WHERE o.stall_id = ? AND " . suspect_is_sql('o');
    $in = implode(',', $keys); $sql .= ' AND ' . (ogrp_ready() ? "(o.id IN ($in) OR o.group_id IN ($in)) AND " : '') . "$gk IN ($in)" . spr_scope_sql();
    $q = $pdo->prepare($sql . ' ORDER BY o.created_at DESC, o.id'); $q->execute($par);
    $out = []; $of = [];
    foreach ($q->fetchAll() as $r) {
        $k = (int)$r['k']; $of[(int)$r['id']] = $k;
        $out[$k] ??= ['key' => $k, 'ids' => [], 'cats' => [], 'code' => $r['order_code'], 'user_id' => (int)$r['user_id'], 'created_at' => $r['created_at'], 'taker' => $r['taker'], 'taker_un' => $r['taker_un'], 'pay' => $r['payment_method'], 'amt' => 0.0, 'pack' => 0.0, 'qtys' => [], 'lines' => []];
        $out[$k]['ids'][] = (int)$r['id']; $out[$k]['cats'][(string)$r['category']] = 1;
    }
    if (!$out) return [];
    foreach ($pdo->query('SELECT id, order_code FROM orders WHERE id IN (' . implode(',', array_keys($out)) . ')')->fetchAll() as $r) $out[(int)$r['id']]['code'] = $r['order_code'];   // the printed code = the one of the first part
    foreach (by_code($pdo->query('SELECT id, order_id, item_id, item_name, qty, delivered_qty, price, pack_charge FROM order_items WHERE order_id IN (' . implode(',', array_keys($of)) . ') ORDER BY order_id, id')->fetchAll(), 'item_id', 'order_id') as $l) {
        $c = &$out[$of[(int)$l['order_id']]]; $rest = (int)$l['qty'] - (int)$l['delivered_qty'];
        $c['lines'][] = ['name' => $l['item_name'], 'qty' => (int)$l['qty'], 'rest' => $rest, 'amt' => round($rest * (float)$l['price'], 2)];
        if ($rest > 0) { $c['qtys'][(int)$l['id']] = $rest; $c['amt'] += round($rest * (float)$l['price'], 2); $c['pack'] += round($rest * (float)$l['pack_charge'], 2); }
        unset($c);
    }
    return array_values($out);
}
/** Refunds everything of the coupon that was not given. $shown = the amount that was on the screen. Returns the result of do_refund(). Throws RuntimeException with a message. */
function spr_refund(PDO $pdo, array $me, int $sid, int $key, string $shown): array {
    $c = $key > 0 ? (spr_list($pdo, $sid, [$key])[0] ?? null) : null;
    if (!$c) throw new RuntimeException(t('susp.err_nf'));   // already refunded, reverted or given
    if ($c['pay'] !== 'cash') throw new RuntimeException(t('rf.err_online'));
    if (abs($c['amt'] - (float)$shown) > 0.004) throw new RuntimeException(t('spr.err_changed'));
    try {
        $q = $pdo->query("SELECT 1 FROM refund_requests r WHERE r.status = 'pending' AND " . (ogrp_ready() ? "r.order_id IN (SELECT g.id FROM orders g WHERE COALESCE(g.group_id, g.id) = $key)" : "r.order_id = $key") . ' LIMIT 1');
        $wait = (bool)$q->fetchColumn();
    } catch (PDOException $e) { $wait = false; }   // no request tables
    if ($wait) throw new RuntimeException(t('spr.err_request'));   // else the same packets could be decided twice
    return do_refund($pdo, ['id' => $c['user_id']], $c['code'], $c['qtys'], false, $me);
}
