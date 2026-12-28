<?php
/**
 * SUSPECTED COUPONS. A coupon (order) that nobody came to take for N hours is moved to the "Suspected coupons" page of the Coupon Cashier
 * and the packets it was holding are released for new orders. Nothing is stored when the time passes: an order is "suspected" when
 *   the switch is ON  AND  it is older than the set time  AND  it still has an undelivered line  AND  it was not reverted (orders.suspect_off = 0).
 * Revert = suspect_off = 1: the order is a normal order again (it holds its packets again and can never become suspected again).
 * Refund works as always: a refunded line is gone, so an order without any open line is not suspected any more.
 * Settings (per event, Settings > Menu time): suspect_on (0/1), suspect_min (minutes), suspect_all (1: the Coupon Cashiers of the ticked stalls (suspect_stalls) see the coupons of all stalls, the others only their own; 0: every cashier sees only the coupons of his own orders).
 */
function suspect_ready(): bool {
    static $r = null;
    if ($r === null) {
        try { $r = app_settings_ready() && schema_has("SHOW COLUMNS FROM orders LIKE 'suspect_off'"); } catch (Throwable $e) { $r = false; }
    }
    return $r;
}
function suspect_on(): bool { return suspect_ready() && setting_get('suspect_on', '0') === '1' && suspect_minutes() > 0; }
function suspect_minutes(): int { return max(0, min(14 * 24 * 60, (int)setting_get('suspect_min', '180'))); }
/** Flow of every item of the orders taken in the given stalls: sold (delivered), unsold (coupon given, not delivered yet) and suspected (the same, but the coupon is suspected) packets with amounts.
 *  $from/$to (business dates) limit it to the orders of those days; '' = the whole event. Returns item id => [sold, unsold, uns_amt, uns_pack, susp, susp_amt]. */
function stall_item_flow(PDO $pdo, array $stallIds, string $from = '', string $to = '', int $itemId = 0, string $oCat = '', bool $openOnly = false): array {
    $stallIds = array_values(array_unique(array_map('intval', $stallIds)));
    if (!$stallIds) return [];
    require_once __DIR__ . '/orders.php'; if ($openOnly && order_items_has_is_open()) $oCat .= ' AND oi.is_open = 1';   // only unsold / suspected are wanted: the delivered lines are not read
    $in = implode(',', $stallIds); $H = (int)DAY_ROLLOVER_HOUR; $sus = suspect_is_sql('o'); $par = [];
    $w = "o.stall_id IN ($in)" . $oCat . ($itemId ? ' AND oi.item_id = ' . (int)$itemId : '');
    if ($from !== '') { $w .= " AND o.created_at >= DATE_ADD(?, INTERVAL $H HOUR) AND o.created_at < DATE_ADD(?, INTERVAL " . (24 + $H) . ' HOUR)'; $par = [$from, $to]; }
    $q = $pdo->prepare("SELECT oi.item_id, SUM(oi.delivered_qty) sold,
            SUM(CASE WHEN $sus THEN 0 ELSE oi.qty - oi.delivered_qty END) unsold,
            SUM(CASE WHEN $sus THEN 0 ELSE (oi.qty - oi.delivered_qty) * (oi.price - oi.pack_charge) END) uns_amt,
            SUM(CASE WHEN $sus THEN 0 ELSE (oi.qty - oi.delivered_qty) * oi.pack_charge END) uns_pack,
            SUM(CASE WHEN $sus THEN oi.qty - oi.delivered_qty ELSE 0 END) susp,
            SUM(CASE WHEN $sus THEN (oi.qty - oi.delivered_qty) * oi.price ELSE 0 END) susp_amt
        FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE $w GROUP BY oi.item_id");
    $q->execute($par); $out = [];
    foreach ($q->fetchAll() as $r) $out[(int)$r['item_id']] = ['sold' => (int)$r['sold'], 'unsold' => (int)$r['unsold'], 'uns_amt' => round((float)$r['uns_amt'], 2), 'uns_pack' => round((float)$r['uns_pack'], 2), 'susp' => (int)$r['susp'], 'susp_amt' => round((float)$r['susp_amt'], 2)];
    return $out;
}
/** the time limit as words: "2 hours", "90 minutes" */
function suspect_limit_label(): string { $m = suspect_minutes(); return $m % 60 === 0 ? (($h = intdiv($m, 60)) . ' ' . t($h === 1 ? 'susp.u_hour' : 'susp.u_hours')) : ($m . ' ' . t('susp.u_min')); }
function suspect_all(): bool { return setting_get('suspect_all', '0') === '1'; }
/** does this Coupon Cashier see the suspected coupons of ALL stalls? Only when his stall is ticked (null = the list was never saved: every stall, as before); the others see their own coupons */
function suspect_sees_all(array $me): bool { if (!suspect_all()) return false; $l = setting_ids_get('suspect_stalls'); return $l === null || in_array((int)($me['stall_id'] ?? 0), $l, true); }
/** EARLY SUSPECT (Settings > Menu time): N minutes BEFORE the godown return time (gdr_t2, "stall stock goes back to the godown") every coupon that is still open - even one whose own time is not over - becomes suspected, so that its packets are released and the unsold figure is 0 at the end. 0 = off.
 *  Returns the moment (timestamp) from which it works today, or 0 when it is off / not yet reached. Coupons taken AFTER this moment follow their normal time. */
function suspect_early_min(): int { return max(0, min(720, (int)setting_get('suspect_early', '0'))); }
function suspect_early_ts(): int {
    static $c = []; $n = now_ts(); $k = ev() . '|' . $n;
    $m = suspect_early_min(); $t2 = (string)setting_get('gdr_t2', '');
    if ($m <= 0 || !preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $t2, $x)) return 0;
    $H = (int)DAY_ROLLOVER_HOUR;
    $start = strtotime(date('Y-m-d', $n - $H * 3600)) + $H * 3600;   // start of the business day
    $off = ((((int)$x[1] - $H) * 60 + (int)$x[2]) + 1440) % 1440;     // minutes after the day started
    $ts = $start + $off * 60 - $m * 60;
    return $n >= $ts ? $ts : 0;
}
/** orders older than this moment (Y-m-d H:i:s) are suspected (when they still have an open line) */
function suspect_cutoff(): string { return date('Y-m-d H:i:s', max(now_ts() - suspect_minutes() * 60, suspect_early_ts())); }
/** SQL part: the order (alias $a) is NOT suspected - used wherever the packets of pending orders are counted. '' when the switch is OFF. */
function suspect_not_sql(string $a = 'o'): string {
    return suspect_on() ? " AND ($a.suspect_off = 1 OR $a.created_at > '" . suspect_cutoff() . "')" : '';
}
/** Every business day starts new (another menu, new stock): only the coupons taken TODAY hold packets. An older coupon that nobody came for holds nothing any more. */
function today_start(): string { return day_window(business_date())[0]; }
/** SQL part: the order (alias $a) holds its undelivered packets = taken today and not suspected. Used wherever the free stock is counted. */
function held_sql(string $a = 'o'): string { return " AND $a.created_at >= '" . today_start() . "'" . suspect_not_sql($a); }
/** an ORDER that is not suspected (a fully delivered old order is never suspected, so a seller still finds it in "All orders" / by scan). For queries on whole orders; the line queries above only look at open lines */
function suspect_not_order_sql(string $a = 'o'): string { return suspect_on() ? ' AND NOT ' . suspect_is_sql($a) : ''; }
function suspect_open_sql(string $a = 'o'): string {
    return 'EXISTS (SELECT 1 FROM order_items sx WHERE sx.order_id = ' . $a . '.id AND sx.delivered_qty < sx.qty)';
}
/** SQL condition: the order (alias $a) IS suspected right now ('0' when the switch is OFF) */
function suspect_is_sql(string $a = 'o'): string {
    return suspect_on() ? "($a.suspect_off = 0 AND $a.created_at <= '" . suspect_cutoff() . "' AND " . suspect_open_sql($a) . ')' : '0';
}
/** WHERE part (+ params, appended to $par) for the orders a Coupon Cashier may see: ON = every stall's orders of the event (for the Coupon Cashiers of the ticked stalls, suspect_sees_all), else = only his own orders */
function suspect_scope_sql(array $me, ?array &$par): string {
    $par = [];
    if (suspect_sees_all($me)) { $par[] = (int)ev(); return 'o.event_id = ?'; }
    $par[] = (int)$me['id']; return 'o.user_id = ?';
}
/** SQL: the coupon an order (alias $a) belongs to. A cart of several categories is saved as one order per category, but the customer holds ONE coupon (the code of the first part) */
function suspect_key_sql(string $a = 'o'): string { require_once __DIR__ . '/orders.php'; return ogrp_ready() ? "COALESCE($a.group_id, $a.id)" : "$a.id"; }
/** the suspected COUPONS a Coupon Cashier sees, one row per coupon with the printed code: [order rows + 'lines']  (only his own, or the orders of every stall when suspect_all is ON) */
function suspect_list(PDO $pdo, array $me, ?array $day = null): array {
    if (!suspect_on()) return [];
    require_once __DIR__ . '/orders.php';   // ogrp_ready()
    $sql = 'SELECT o.id, ' . (ogrp_ready() ? 'o.group_id' : 'NULL AS group_id') . ', o.user_id AS uid0, o.order_code, o.created_at, o.total_amount, o.payment_method, o.user_id, u.name AS taker, u.username AS taker_un, st.name AS stall_name FROM orders o JOIN users u ON u.id = o.user_id JOIN stalls st ON st.id = o.stall_id WHERE ' . suspect_scope_sql($me, $par) . ' AND ' . suspect_is_sql('o') . ($day ? day_sql('o.created_at', $day, $par) : '');
    $q = $pdo->prepare($sql . ' ORDER BY o.created_at DESC LIMIT 300'); $q->execute($par); $rows = $q->fetchAll();
    if (!$rows) return [];
    $in = implode(',', array_map(fn($r) => (int)$r['id'], $rows));
    $lq = by_code($pdo->query("SELECT order_id, item_id, item_name, qty, delivered_qty FROM order_items WHERE order_id IN ($in) ORDER BY id")->fetchAll());
    $by = []; foreach ($lq as $l) $by[(int)$l['order_id']][] = $l;
    foreach ($rows as &$r) $r['lines'] = $by[(int)$r['id']] ?? []; unset($r);
    // a combined coupon is saved as one order per category: show the WHOLE coupon ONCE (the items and the total of all its parts, the printed code), like the Refund page does
    $gids = array_values(array_unique(array_filter(array_map(fn($r) => (int)($r['group_id'] ?? 0), $rows))));
    if ($gids) {
        $gq = by_code($pdo->query('SELECT o.group_id, o.user_id, o.id AS oid, oi.item_id, oi.item_name, oi.qty, oi.delivered_qty FROM orders o JOIN order_items oi ON oi.order_id = o.id WHERE o.group_id IN (' . implode(',', $gids) . ') ORDER BY o.id, oi.id')->fetchAll(), 'item_id', 'oid');
        $gl = []; foreach ($gq as $l) $gl[(int)$l['group_id'] . '-' . (int)$l['user_id']][] = $l;
        $code = []; $sum = []; $one = [];
        foreach ($pdo->query('SELECT id, group_id, order_code, total_amount FROM orders WHERE group_id IN (' . implode(',', $gids) . ')')->fetchAll() as $x) { $g = (int)$x['group_id']; if ((int)$x['id'] === $g) $code[$g] = $x['order_code']; $sum[$g] = ($sum[$g] ?? 0) + (float)$x['total_amount']; }
        foreach ($rows as $r) {
            $g = (int)($r['group_id'] ?? 0); $k = $g ?: (int)$r['id'];
            if (isset($one[$k])) continue;   // another part of the same coupon
            if ($g) { $r['lines'] = $gl[$g . '-' . (int)$r['uid0']] ?? $r['lines']; $r['order_code'] = $code[$g] ?? $r['order_code']; $r['total_amount'] = $sum[$g] ?? $r['total_amount']; }
            $one[$k] = $r;
        }
        $rows = array_values($one);
    }
    return $rows;
}
function suspect_count(PDO $pdo, array $me): int {
    if (!suspect_on()) return 0;
    $sql = 'SELECT COUNT(DISTINCT ' . suspect_key_sql('o') . ') FROM orders o WHERE ' . suspect_scope_sql($me, $par) . ' AND ' . suspect_is_sql('o');
    $q = $pdo->prepare($sql); $q->execute($par); return (int)$q->fetchColumn();
}
/** the order is suspected and the cashier may see it */
function suspect_find(PDO $pdo, array $me, int $orderId): ?array {
    $sql = 'SELECT o.* FROM orders o WHERE o.id = ? AND ' . suspect_scope_sql($me, $par) . ' AND ' . suspect_is_sql('o'); array_unshift($par, $orderId);
    $q = $pdo->prepare($sql); $q->execute($par); $r = $q->fetch();
    return $r ?: null;
}
/** Revert: the whole coupon (every suspected part of it) becomes a normal order again and holds its packets again - only when the stall still has them. Throws RuntimeException. */
function suspect_revert(PDO $pdo, array $me, int $orderId): void {
    $pdo->beginTransaction();
    try {
        $o = suspect_find($pdo, $me, $orderId);
        if (!$o) throw new RuntimeException(t('susp.err_nf'));
        $oids = [$orderId];
        if (!empty($o['group_id'])) {   // the other parts of the same coupon that are suspected too
            $q = $pdo->prepare('SELECT o.id FROM orders o WHERE o.group_id = ? AND o.user_id = ? AND o.stall_id = ? AND ' . suspect_is_sql('o')); $q->execute([(int)$o['group_id'], (int)$o['user_id'], (int)$o['stall_id']]);
            $oids = array_values(array_unique(array_merge($oids, array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)))));
        }
        $oin = implode(',', $oids);
        $lines = $pdo->query("SELECT item_id, MAX(item_name) item_name, SUM(qty - delivered_qty) rest FROM order_items WHERE order_id IN ($oin) AND delivered_qty < qty GROUP BY item_id")->fetchAll();
        $ids = array_map(fn($l) => (int)$l['item_id'], $lines);
        if ($ids) {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $pdo->prepare("SELECT item_id FROM stall_items WHERE stall_id = ? AND item_id IN ($ph) ORDER BY item_id FOR UPDATE")->execute(array_merge([(int)$o['stall_id']], $ids));   // lock the stock rows (same order as the order taking)
        }
        foreach ($lines as $l) {
            $s = $pdo->prepare('SELECT stock FROM stall_items WHERE stall_id = ? AND item_id = ?'); $s->execute([(int)$o['stall_id'], (int)$l['item_id']]); $stock = (int)$s->fetchColumn();
            $h = $pdo->prepare('SELECT COALESCE(SUM(oi.qty - oi.delivered_qty), 0) FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE oi.item_id = ? AND o.stall_id = ? AND oi.delivered_qty < oi.qty' . held_sql('o'));
            $h->execute([(int)$l['item_id'], (int)$o['stall_id']]); $held = (int)$h->fetchColumn();
            $left = max(0, $stock - $held);
            if ((int)$l['rest'] > $left) throw new RuntimeException(t('susp.err_stock', ['name' => $l['item_name'], 'need' => (int)$l['rest'], 'n' => $left]));
        }
        $pdo->prepare('UPDATE orders SET suspect_off = 1, suspect_off_at = NOW(), suspect_off_by = ? WHERE id IN (' . $oin . ')')->execute([(int)$me['id']]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
/** Stall report: number + amount of the suspected orders of the stalls in the period (business dates). $oCat = cat_pick_sql('o.category', ...) */
/** count of suspected coupons (a coupon split by category is ONE coupon, as on the Suspected refund page) + the amount of their packets that are still NOT given (the delivered part of a coupon is not counted): amt = without packaging, pack = the packaging charge of the same packets */
function suspect_summary(PDO $pdo, array $stallIds, string $from, string $to, string $oCat = ''): array {
    if (!suspect_on() || !$stallIds) return ['n' => 0, 'amt' => 0.0, 'pack' => 0.0];
    $in = implode(',', array_map('intval', $stallIds)); $H = (int)DAY_ROLLOVER_HOUR;
    require_once __DIR__ . '/orders.php'; $one = ogrp_ready() ? 'COALESCE(o.group_id, o.id)' : 'o.id';
    $q = $pdo->prepare("SELECT COUNT(DISTINCT $one) n, COALESCE(SUM((SELECT SUM((oi.qty - oi.delivered_qty) * (oi.price - oi.pack_charge)) FROM order_items oi WHERE oi.order_id = o.id)), 0) amt, COALESCE(SUM((SELECT SUM((oi.qty - oi.delivered_qty) * oi.pack_charge) FROM order_items oi WHERE oi.order_id = o.id)), 0) pack FROM orders o WHERE o.stall_id IN ($in) AND o.created_at >= DATE_ADD(?, INTERVAL $H HOUR) AND o.created_at < DATE_ADD(?, INTERVAL " . (24 + $H) . " HOUR) AND " . suspect_is_sql('o') . $oCat);
    $q->execute([$from, $to]); $r = $q->fetch();
    return ['n' => (int)$r['n'], 'amt' => round((float)$r['amt'], 2), 'pack' => round((float)$r['pack'], 2)];
}
