<?php
/** Collecting cash / online money from order takers (users) + the tally against the orders they took */
const UC_NOTES = [500, 200, 100, 50, 20, 10];

/** SQL part: orders of a business-date range [from, to] (the day starts at DAY_ROLLOVER_HOUR) */
function uc_order_range_sql(): string {
    return 'o.created_at >= DATE_ADD(?, INTERVAL ' . (int)DAY_ROLLOVER_HOUR . ' HOUR) AND o.created_at < DATE_ADD(?, INTERVAL ' . (24 + (int)DAY_ROLLOVER_HOUR) . ' HOUR)';
}

function stall_admin_ids(PDO $pdo): array {
    static $adm = []; $e = (int)ev();
    return $adm[$e] ??= array_map('intval', $pdo->query("SELECT u.id FROM users u JOIN stalls s ON s.id = u.stall_id WHERE u.role = 'stall_admin' AND s.event_id = $e")->fetchAll(PDO::FETCH_COLUMN));
}
/** Self orders (sold by a stall admin himself, Settings > Other setting): the money is already with him, so it counts as collected. Rows [stall_id, user_id, category, pm (cash|online), s]; [] when there are none. $catSql = " AND o.category ..." */
function self_sales(PDO $pdo, string $from, string $to, array $stallIds = [], string $catSql = ''): array {
    $adm = stall_admin_ids($pdo); $e = (int)ev(); if (!$adm) return [];
    $st = $pdo->prepare("SELECT o.stall_id, o.user_id, o.category, IF(o.payment_method = 'online', 'online', 'cash') pm, SUM(o.total_amount) s FROM orders o WHERE o.user_id IN (" . implode(',', $adm) . ') AND ' . uc_order_range_sql() . $catSql
        . ' AND o.stall_id IN (' . ($stallIds ? implode(',', array_map('intval', $stallIds)) : "SELECT id FROM stalls WHERE event_id = $e") . ') GROUP BY o.stall_id, o.user_id, o.category, pm');
    $st->execute([$from, $to]); return $st->fetchAll();
}

/** Refunds of suspected coupons that a stall admin paid himself (includes/suspect_refund.php), on the date of the COUPON: the order became smaller, so the same money leaves "collected" of the cashier who took it.
 *  A refund of his own self order is not in it: self_sales() is already smaller. Same rows as self_sales() (user_id = that cashier), s is NEGATIVE; [] when there are none. */
function admin_refunds(PDO $pdo, string $from, string $to, array $stallIds = [], string $catSql = ''): array {
    static $rdy = null; $rdy ??= schema_has("SHOW TABLES LIKE 'refunds'");
    $adm = $rdy ? stall_admin_ids($pdo) : []; if (!$adm) return [];
    $st = $pdo->prepare("SELECT o.stall_id, o.user_id, o.category, IF(o.payment_method = 'online', 'online', 'cash') pm, -SUM(r.amount) s FROM refunds r JOIN orders o ON o.id = r.order_id WHERE r.user_id IN (" . implode(',', $adm) . ') AND o.user_id NOT IN (' . implode(',', $adm) . ') AND ' . uc_order_range_sql() . $catSql
        . ' AND o.stall_id IN (' . ($stallIds ? implode(',', array_map('intval', $stallIds)) : 'SELECT id FROM stalls WHERE event_id = ' . (int)ev()) . ') GROUP BY o.stall_id, o.user_id, o.category, pm');
    $st->execute([$from, $to]); return $st->fetchAll();
}
/** money that went through the stall admin's own hands: his self orders (+) and the suspected coupons he refunded (-) */
function admin_money(PDO $pdo, string $from, string $to, array $stallIds = [], string $catSql = ''): array { return array_merge(self_sales($pdo, $from, $to, $stallIds, $catSql), admin_refunds($pdo, $from, $to, $stallIds, $catSql)); }

/** Per user: money collected. Returns user_id => [n, cash, online]. $stallId 0 = every stall. */
function uc_collected(PDO $pdo, int $stallId, string $from, string $to, string $cat = ''): array {   // $cat: one category, '' = every category that is ON
    $st = $pdo->prepare('SELECT user_id, COUNT(*) n, SUM(cash_total) cash, SUM(online_amount) online FROM user_collections WHERE entry_date BETWEEN ? AND ?'
        . ' AND user_id IN (SELECT id FROM users WHERE 1 = 1' . cat_pick_sql('category', $cat) . ')'
        . ($stallId ? ' AND stall_id = ?' : ' AND stall_id IN (SELECT id FROM stalls WHERE event_id = ' . (int)ev() . ')') . ' GROUP BY user_id');
    $st->execute($stallId ? [$from, $to, $stallId] : [$from, $to]);
    $out = [];
    foreach ($st->fetchAll() as $r) $out[(int)$r['user_id']] = ['n' => (int)$r['n'], 'cash' => (float)$r['cash'], 'online' => (float)$r['online']];
    foreach (admin_money($pdo, $from, $to, $stallId ? [$stallId] : [], cat_pick_sql('o.category', $cat)) as $r) { $i = (int)$r['user_id']; $out[$i] ??= ['n' => 0, 'cash' => 0.0, 'online' => 0.0]; $out[$i][$r['pm']] += (float)$r['s']; }
    return $out;
}

/** Per user: value of the orders he took, by payment method. Returns user_id => [cash, online]. */
function uc_orders(PDO $pdo, int $stallId, string $from, string $to, string $cat = ''): array {
    $st = $pdo->prepare('SELECT o.user_id, o.payment_method pm, SUM(o.total_amount) s FROM orders o WHERE ' . uc_order_range_sql() . cat_pick_sql('o.category', $cat) . ($stallId ? ' AND o.stall_id = ?' : ' AND o.stall_id IN (SELECT id FROM stalls WHERE event_id = ' . (int)ev() . ')') . ' GROUP BY o.user_id, o.payment_method');
    $st->execute($stallId ? [$from, $to, $stallId] : [$from, $to]);
    $out = [];
    foreach ($st->fetchAll() as $r) $out[(int)$r['user_id']][$r['pm'] === 'online' ? 'online' : 'cash'] = (float)$r['s'];
    return $out;
}

/** CSS class + label for a difference (collected - orders) */
function uc_diff_badge(float $d): string {
    if (abs($d) < 0.005) return '<span class="badge b-green">✔ ' . e(t('uc.tally_ok')) . '</span>';
    return '<span class="badge ' . ($d < 0 ? 'b-red' : 'b-amber') . '">' . ($d < 0 ? '−' : '+') . e(money(abs($d))) . '</span>';
}
