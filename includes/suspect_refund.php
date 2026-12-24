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

/** The suspected coupons of a stall (coupon date $day = day_pick()), newest first. A coupon split by category is ONE coupon.
 *  [key, ids (its suspected orders), code (printed), user_id, created_at, taker, taker_un, pay, amt (to refund), pack, qtys (order line => packets), lines]. A stall admin with some categories sees only the parts of his categories. */
function spr_list(PDO $pdo, int $sid, ?array $day = null, int $key = 0, int $limit = 300): array {
    if (!suspect_on()) return [];
    $gk = ogrp_ready() ? 'COALESCE(o.group_id, o.id)' : 'o.id'; $par = [$sid];
    $sql = "SELECT o.id, $gk AS k, o.order_code, o.user_id, o.created_at, o.payment_method, u.name AS taker, u.username AS taker_un FROM orders o JOIN users u ON u.id = o.user_id
            WHERE o.stall_id = ? AND " . suspect_is_sql('o');
    if ($day) $sql .= day_sql('o.created_at', $day, $par);
    if ($key) { $sql .= " AND $gk = ?"; $par[] = $key; }
    $sc = cat_scope(); if ($sc !== null) $sql .= " AND o.category IN ('" . implode("','", array_map(fn($c) => str_replace("'", '', $c), $sc)) . "')";
    $q = $pdo->prepare($sql . ' ORDER BY o.created_at DESC, o.id LIMIT ' . $limit); $q->execute($par);
    $out = []; $of = [];
    foreach ($q->fetchAll() as $r) {
        $k = (int)$r['k']; $of[(int)$r['id']] = $k;
        $out[$k] ??= ['key' => $k, 'ids' => [], 'code' => $r['order_code'], 'user_id' => (int)$r['user_id'], 'created_at' => $r['created_at'], 'taker' => $r['taker'], 'taker_un' => $r['taker_un'], 'pay' => $r['payment_method'], 'amt' => 0.0, 'pack' => 0.0, 'qtys' => [], 'lines' => []];
        $out[$k]['ids'][] = (int)$r['id'];
    }
    if (!$out) return [];
    foreach ($pdo->query('SELECT id, order_code FROM orders WHERE id IN (' . implode(',', array_keys($out)) . ')')->fetchAll() as $r) $out[(int)$r['id']]['code'] = $r['order_code'];   // the printed code = the one of the first part
    foreach ($pdo->query('SELECT id, order_id, item_name, qty, delivered_qty, price, pack_charge FROM order_items WHERE order_id IN (' . implode(',', array_keys($of)) . ') ORDER BY order_id, id')->fetchAll() as $l) {
        $c = &$out[$of[(int)$l['order_id']]]; $rest = (int)$l['qty'] - (int)$l['delivered_qty'];
        $c['lines'][] = ['name' => $l['item_name'], 'qty' => (int)$l['qty'], 'rest' => $rest, 'amt' => round($rest * (float)$l['price'], 2)];
        if ($rest > 0) { $c['qtys'][(int)$l['id']] = $rest; $c['amt'] += round($rest * (float)$l['price'], 2); $c['pack'] += round($rest * (float)$l['pack_charge'], 2); }
        unset($c);
    }
    return array_values($out);
}
/** Refunds everything of the coupon that was not given. $shown = the amount that was on the screen. Returns the result of do_refund(). Throws RuntimeException with a message. */
function spr_refund(PDO $pdo, array $me, int $sid, int $key, string $shown): array {
    $c = $key > 0 ? (spr_list($pdo, $sid, null, $key)[0] ?? null) : null;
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
