<?php
/** Collecting cash / online money from order takers (users) + the tally against the orders they took */
const UC_NOTES = [500, 200, 100, 50, 20, 10];

/** SQL part: orders of a business-date range [from, to] (the day starts at DAY_ROLLOVER_HOUR) */
function uc_order_range_sql(): string {
    return 'o.created_at >= DATE_ADD(?, INTERVAL ' . (int)DAY_ROLLOVER_HOUR . ' HOUR) AND o.created_at < DATE_ADD(?, INTERVAL ' . (24 + (int)DAY_ROLLOVER_HOUR) . ' HOUR)';
}

/** Per user: money collected. Returns user_id => [n, cash, online]. $stallId 0 = every stall. */
function uc_collected(PDO $pdo, int $stallId, string $from, string $to, string $cat = ''): array {   // $cat: one category, '' = every category that is ON
    $st = $pdo->prepare('SELECT user_id, COUNT(*) n, SUM(cash_total) cash, SUM(online_amount) online FROM user_collections WHERE entry_date BETWEEN ? AND ?'
        . ' AND user_id IN (SELECT id FROM users WHERE 1 = 1' . cat_pick_sql('category', $cat) . ')'
        . ($stallId ? ' AND stall_id = ?' : ' AND stall_id IN (SELECT id FROM stalls WHERE event_id = ' . (int)ev() . ')') . ' GROUP BY user_id');
    $st->execute($stallId ? [$from, $to, $stallId] : [$from, $to]);
    $out = [];
    foreach ($st->fetchAll() as $r) $out[(int)$r['user_id']] = ['n' => (int)$r['n'], 'cash' => (float)$r['cash'], 'online' => (float)$r['online']];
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
