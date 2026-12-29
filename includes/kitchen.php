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
function kt_table(int $sid): bool { return !empty(kt_all()[$sid]['table']) && !dn_on($sid); }   // with an Order person the tables are created ones, nobody types a number
/** some stall of the event works with a kitchen now */
function kt_any(): bool { foreach (kt_all() as $r) if ($r['active']) return true; return false; }
/** 'prep' = the kitchen is still making it, 'ready', '' = no kitchen. A coupon never gets stuck: kitchen switched off, nobody there, or an older day = Serving works as always. */
function kt_state(array $o): string {
    $k = (int)($o['kitchen'] ?? 0);
    if ($k === 2) return 'ready';
    return $k === 1 && kt_active((int)$o['stall_id']) && (string)$o['created_at'] >= today_start() ? 'prep' : '';
}
/** Kitchen per item (upgrade.sql section 110), chosen by the stall admin on his Menu page: stall_items.kt_off 1 = the item does not go to the kitchen, the Serving gives it at once. stall_items.kt_num 1 = the item gets a number (1, 2, 3 ...
 *  per stall and item, starts with 1 every business day: kt_num_day / kt_num_last), printed on the coupon and shown in the kitchen. Kept on the order line: order_items.kt_off / kt_no. */
function kti_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = kt_ready() && schema_has("SHOW COLUMNS FROM stall_items LIKE 'kt_num_last'") && schema_has("SHOW COLUMNS FROM order_items LIKE 'kt_no'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** item ids of the stall that do not go to the kitchen (of $ids) */
function kti_off(PDO $pdo, int $sid, array $ids): array {
    if (!kti_ready() || !$ids) return [];
    return array_map('intval', $pdo->query("SELECT item_id FROM stall_items WHERE stall_id = $sid AND kt_off = 1 AND item_id IN (" . implode(',', array_map('intval', $ids)) . ')')->fetchAll(PDO::FETCH_COLUMN));
}
/** all switches of the stall: item id => [kitchen, number] */
function kti_all(PDO $pdo, int $sid): array {
    if (!kti_ready()) return [];
    $o = []; foreach ($pdo->query("SELECT item_id, kt_off, kt_num FROM stall_items WHERE stall_id = $sid")->fetchAll() as $r) $o[(int)$r['item_id']] = [!(int)$r['kt_off'], (int)$r['kt_num'] === 1]; return $o;
}
/** SQL: only the order lines that belong to the kitchen */
function kti_sql(string $x): string { return kti_ready() ? " AND $x.kt_off = 0" : ''; }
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
    if (!kt_active($sid)) return;
    if (kti_ready()) {   // the stock rows of these items are locked by this order already, so two orders never get the same number
        $its = $pdo->query("SELECT DISTINCT x.item_id, si.kt_off, si.kt_num FROM order_items x JOIN stall_items si ON si.item_id = x.item_id AND si.stall_id = $sid WHERE x.order_id IN ($in) AND x.delivered_qty < x.qty AND (si.kt_off = 1 OR si.kt_num = 1) ORDER BY x.item_id")->fetchAll();
        $up = $pdo->prepare('UPDATE stall_items SET kt_num_last = IF(kt_num_day = ?, kt_num_last + 1, 1), kt_num_day = ? WHERE stall_id = ? AND item_id = ?'); $day = business_date();
        foreach ($its as $x) { $i = (int)$x['item_id'];
            if ((int)$x['kt_off']) { $pdo->exec("UPDATE order_items SET kt_off = 1 WHERE order_id IN ($in) AND item_id = $i"); continue; }
            $up->execute([$day, $day, $sid, $i]); $pdo->exec("UPDATE order_items SET kt_no = (SELECT kt_num_last FROM stall_items WHERE stall_id = $sid AND item_id = $i) WHERE order_id IN ($in) AND item_id = $i AND delivered_qty < qty");
        }
    }
    $pdo->exec("UPDATE orders o SET o.kitchen = 1 WHERE o.id IN ($in) AND EXISTS (SELECT 1 FROM order_items x WHERE x.order_id = o.id AND x.delivered_qty < x.qty" . kti_sql('x') . ')');
}
/** the coupons of the kitchen page: $state 1 = in preparation (oldest first), 2 = ready today (newest first, last 50). A coupon of several categories is one ticket. */
function kt_tickets(PDO $pdo, int $sid, int $state, array $only = []): array {
    $q = $pdo->prepare('SELECT o.id, ' . (ogrp_ready() ? 'COALESCE(o.group_id, o.id)' : 'o.id') . ' AS gid, o.order_code, o.table_no, o.created_at, o.ready_at, o.kprint, u.username FROM orders o JOIN users u ON u.id = o.user_id
        WHERE o.stall_id = ? AND o.kitchen = ? AND o.created_at >= ?' . ($state === 1 ? suspect_not_order_sql('o') : '') . ' ORDER BY ' . ($state === 1 ? 'o.id LIMIT 400' : 'o.ready_at DESC, o.id LIMIT 80'));
    $q->execute([$sid, $state, today_start()]); $rows = $q->fetchAll();
    if ($only) $rows = array_values(array_filter($rows, fn($r) => in_array((int)$r['gid'], $only, true)));
    if (!$rows) return [];
    $code = $pdo->query('SELECT id, order_code FROM orders WHERE id IN (' . implode(',', array_unique(array_map(fn($r) => (int)$r['gid'], $rows))) . ')')->fetchAll(PDO::FETCH_KEY_PAIR);
    $lines = []; foreach (by_code($pdo->query('SELECT x.order_id, x.item_id, x.item_name, x.qty, x.delivered_qty, x.pack_charge, ' . (kti_ready() ? 'x.kt_no' : 'NULL') . ' AS kt_no FROM order_items x WHERE x.order_id IN (' . implode(',', array_map(fn($r) => (int)$r['id'], $rows)) . ')' . kti_sql('x') . ' ORDER BY x.id')->fetchAll()) as $l) $lines[(int)$l['order_id']][] = $l;
    $out = [];
    foreach ($rows as $r) {
        $g = (int)$r['gid'];
        $out[$g] ??= ['id' => $g, 'code' => (string)($code[$g] ?? $r['order_code']), 'table' => (string)$r['table_no'], 'at' => date('h:i A', strtotime($r['created_at'])), 'ts' => strtotime($r['created_at']), 'by' => $r['username'], 'ready' => $r['ready_at'] ? date('h:i A', strtotime($r['ready_at'])) : '', 'printed' => true, 'given' => false, 'items' => []];
        if (!(int)$r['kprint']) $out[$g]['printed'] = false;
        foreach ($lines[(int)$r['id']] ?? [] as $l) {
            $n = $state === 1 ? (int)$l['qty'] - (int)$l['delivered_qty'] : (int)$l['qty']; if ((int)$l['delivered_qty'] > 0) $out[$g]['given'] = true;
            if ($n < 1) continue;
            $p = (float)$l['pack_charge'] > 0; $k = $l['item_name'] . '|' . (int)$p;
            $out[$g]['items'][$k] ??= ['name' => $l['item_name'], 'qty' => 0, 'pack' => $p, 'no' => (int)$l['kt_no']]; $out[$g]['items'][$k]['qty'] += $n;
        }
    }
    $out = array_filter($out, fn($x) => (bool)$x['items']);   // completely refunded: nothing to make
    foreach ($out as &$x) $x['items'] = array_values($x['items']); unset($x);
    return array_values($out);
}
