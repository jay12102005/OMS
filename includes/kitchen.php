<?php
/** Kitchen person (upgrade.sql section 100). stalls.kitchen_on: chosen in the form of the Stall Admin (Yes / No). When it is Yes AND the stall has an active Kitchen person, a new coupon goes to the kitchen first:
 *  orders.kitchen: NULL = no kitchen, 1 = in preparation (Serving sees it but can not deliver), 2 = ready. stalls.kitchen_tick goes up with every change, so the Serving pages notice it with one cheap question.
 *  stalls.table_on (Settings page of the stall admin): the Coupon Cashier must type a table number, kept in orders.table_no. */
function kt_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM orders LIKE 'table_no'") && schema_has("SHOW COLUMNS FROM stalls LIKE 'kitchen_tick'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** stall id => [on (Yes / No in the form), active (Yes + somebody works there), table] of the open event. The Book section has no kitchen. */
function kt_all(): array {
    static $c = []; $ev = ev();
    if (!kt_ready() || is_book()) return [];
    if (!isset($c[$ev])) {
        $c[$ev] = []; $q = db()->prepare("SELECT s.id, s.kitchen_on, s.table_on, (s.kitchen_on = 1 AND EXISTS (SELECT 1 FROM users u WHERE u.stall_id = s.id AND u.role = 'kitchen' AND u.is_active = 1)) AS act FROM stalls s WHERE s.event_id = ?"); $q->execute([$ev]);
        foreach ($q->fetchAll() as $r) $c[$ev][(int)$r['id']] = ['on' => (int)$r['kitchen_on'] === 1, 'active' => (int)$r['act'] === 1, 'table' => (int)$r['kitchen_on'] === 1 && (int)$r['table_on'] === 1];
    }
    return $c[$ev];
}
function kt_on(int $sid): bool { return !empty(kt_all()[$sid]['on']); }
function kt_active(int $sid): bool { return !empty(kt_all()[$sid]['active']); }
function kt_table(int $sid): bool { return !empty(kt_all()[$sid]['table']); }
/** some stall of the event works with a kitchen now */
function kt_any(): bool { foreach (kt_all() as $r) if ($r['active']) return true; return false; }
/** 'prep' = the kitchen is still making it, 'ready', '' = no kitchen. A coupon never gets stuck: kitchen switched off, nobody there, or an older day = Serving works as always. */
function kt_state(array $o): string {
    $k = (int)($o['kitchen'] ?? 0);
    if ($k === 2) return 'ready';
    return $k === 1 && kt_active((int)$o['stall_id']) && (string)$o['created_at'] >= today_start() ? 'prep' : '';
}
/** the table number of a new order; throws when the stall wants one and it is missing */
function kt_table_in(int $sid, $v): ?string {
    if (!kt_table($sid)) return null;
    $v = digits_ascii(trim(is_scalar($v) ? (string)$v : ''));
    if (!preg_match('/^\d{1,4}$/', $v) || (int)$v < 1) throw new RuntimeException(t('api.kt_table'));
    return (string)(int)$v;
}
/** called inside the transaction of a new order: its parts that still wait for the Serving go to the kitchen */
function kt_new_order(PDO $pdo, int $sid, array $ids, ?string $table): void {
    if (!kt_ready() || !$ids) return;
    $in = implode(',', array_map('intval', $ids));
    if ($table !== null) $pdo->prepare("UPDATE orders SET table_no = ? WHERE id IN ($in)")->execute([$table]);
    if (kt_active($sid)) $pdo->exec("UPDATE orders o SET o.kitchen = 1 WHERE o.id IN ($in) AND EXISTS (SELECT 1 FROM order_items x WHERE x.order_id = o.id AND x.delivered_qty < x.qty)");
}
/** the coupons of the kitchen page: $state 1 = in preparation (oldest first), 2 = ready today (newest first, last 50). A coupon of several categories is one ticket. */
function kt_tickets(PDO $pdo, int $sid, int $state, array $only = []): array {
    $q = $pdo->prepare('SELECT o.id, ' . (ogrp_ready() ? 'COALESCE(o.group_id, o.id)' : 'o.id') . ' AS gid, o.order_code, o.table_no, o.created_at, o.ready_at, o.kprint, u.username FROM orders o JOIN users u ON u.id = o.user_id
        WHERE o.stall_id = ? AND o.kitchen = ? AND o.created_at >= ?' . ($state === 1 ? suspect_not_order_sql('o') : '') . ' ORDER BY ' . ($state === 1 ? 'o.id LIMIT 400' : 'o.ready_at DESC, o.id LIMIT 80'));
    $q->execute([$sid, $state, today_start()]); $rows = $q->fetchAll();
    if ($only) $rows = array_values(array_filter($rows, fn($r) => in_array((int)$r['gid'], $only, true)));
    if (!$rows) return [];
    $code = $pdo->query('SELECT id, order_code FROM orders WHERE id IN (' . implode(',', array_unique(array_map(fn($r) => (int)$r['gid'], $rows))) . ')')->fetchAll(PDO::FETCH_KEY_PAIR);
    $lines = []; foreach (by_code($pdo->query('SELECT order_id, item_id, item_name, qty, delivered_qty, pack_charge FROM order_items WHERE order_id IN (' . implode(',', array_map(fn($r) => (int)$r['id'], $rows)) . ') ORDER BY id')->fetchAll()) as $l) $lines[(int)$l['order_id']][] = $l;
    $out = [];
    foreach ($rows as $r) {
        $g = (int)$r['gid'];
        $out[$g] ??= ['id' => $g, 'code' => (string)($code[$g] ?? $r['order_code']), 'table' => (string)$r['table_no'], 'at' => date('h:i A', strtotime($r['created_at'])), 'ts' => strtotime($r['created_at']), 'by' => $r['username'], 'ready' => $r['ready_at'] ? date('h:i A', strtotime($r['ready_at'])) : '', 'printed' => true, 'given' => false, 'items' => []];
        if (!(int)$r['kprint']) $out[$g]['printed'] = false;
        foreach ($lines[(int)$r['id']] ?? [] as $l) {
            $n = $state === 1 ? (int)$l['qty'] - (int)$l['delivered_qty'] : (int)$l['qty']; if ((int)$l['delivered_qty'] > 0) $out[$g]['given'] = true;
            if ($n < 1) continue;
            $p = (float)$l['pack_charge'] > 0; $k = $l['item_name'] . '|' . (int)$p;
            $out[$g]['items'][$k] ??= ['name' => $l['item_name'], 'qty' => 0, 'pack' => $p]; $out[$g]['items'][$k]['qty'] += $n;
        }
    }
    $out = array_filter($out, fn($x) => (bool)$x['items']);   // completely refunded: nothing to make
    foreach ($out as &$x) $x['items'] = array_values($x['items']); unset($x);
    return array_values($out);
}
