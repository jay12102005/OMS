<?php
/** Refunds. An order taker scans/enters the code of one of his orders of the current business day and gives money back for some packets.
 *  Undelivered packets are removed first (they were never sold). If more are refunded than are pending, delivered packets are taken back:
 *  the delivery is reversed (sales go down) and, if chosen, the packets go back to the stock of the stall that delivered them.
 *  Order lines, order totals, deliveries and stock are all changed in ONE transaction, so every report stays correct. */
require_once __DIR__ . '/orders.php';   // ogrp_ready() for combined orders
const REFUND_DAYS_BACK = 0;   // 0 = only orders of the current business day can be refunded (older days are already counted in cash reports)

/** Online-only order takers never refund (they take no cash); everybody else refunds CASH orders only. */
function user_refund_ok(int $userId): bool {
    try { $q = db()->prepare('SELECT pay_perm FROM users WHERE id = ?'); $q->execute([$userId]); return (string)$q->fetchColumn() !== 'online'; }
    catch (Throwable $e) { return true; }
}
function refund_pack_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM refunds LIKE 'pack_amount'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}

/** Order (of this user) by code. Exact match first; else a single case-insensitive match. null = not found. */
function refund_find_order(PDO $pdo, int $userId, string $code, bool $lock = false): ?array {
    $code = trim($code);
    if (!preg_match('/^[A-Za-z0-9]{6}$/', $code)) return null;
    $lk = $lock ? ' FOR UPDATE' : '';
    $ev = ' AND ' . order_event_sql('orders');   // only orders of THIS event are looked at
    $st = $pdo->prepare('SELECT * FROM orders WHERE order_code = ? AND user_id = ?' . $ev . $lk);
    $st->execute([$code, $userId]); $o = $st->fetch();   // exactly as scanned / typed (so a scanned old code with small letters never opens another order)
    if (!$o && $code !== strtoupper($code)) { $st->execute([strtoupper($code), $userId]); $o = $st->fetch(); }   // the capital version (new orders)
    if (!$o) {   // an older order typed in capitals: a single case-insensitive match
        $st = $pdo->prepare('SELECT * FROM orders WHERE LOWER(CONVERT(order_code USING utf8mb4)) = LOWER(CAST(? AS CHAR CHARACTER SET utf8mb4)) AND user_id = ?' . $ev . ' LIMIT 2' . $lk); $st->execute([$code, $userId]);
        $all = $st->fetchAll(); $o = count($all) === 1 ? $all[0] : null;
    }
    return $o ?: null;
}
/** Can this order still be refunded (is it from an allowed business day)? */
function refund_order_open(array $o): bool {
    $first = date('Y-m-d', strtotime(business_date() . ' -' . (int)REFUND_DAYS_BACK . ' days'));
    return strtotime($o['created_at']) >= strtotime($first . sprintf(' %02d:00:00', DAY_ROLLOVER_HOUR));
}

/** All parts of the combined (split-by-category) order this order belongs to - same cashier, same event - first part first. A normal order = just itself. */
function refund_group_orders(PDO $pdo, array $o, bool $lock = false): array {
    if (!ogrp_ready() || empty($o['group_id'])) return [$o];
    $st = $pdo->prepare('SELECT * FROM orders WHERE group_id = ? AND user_id = ? AND ' . order_event_sql('orders') . ' ORDER BY id' . ($lock ? ' FOR UPDATE' : ''));
    $st->execute([(int)$o['group_id'], (int)$o['user_id']]); $g = $st->fetchAll();
    return $g ?: [$o];
}
/** Lines of all given orders (each line keeps its order_id) */
function refund_group_lines(PDO $pdo, array $orders, bool $lock = false): array {
    $ids = array_map(fn($x) => (int)$x['id'], $orders);
    $st = $pdo->prepare('SELECT * FROM order_items WHERE order_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY order_id, id' . ($lock ? ' FOR UPDATE' : '')); $st->execute($ids); return $lock ? $st->fetchAll() : by_code($st->fetchAll(), 'item_id', 'order_id');
}

/** Packets of each line that a SELLER (Serving) has already given to the customer: order_item_id => packets. Those can not be refunded any more.
 *  (Lines closed by the cashier himself - Serving OFF, barcode counter - are not locked: no seller scanned them.) */
function refund_locked(PDO $pdo, array $lineIds): array {
    $lineIds = array_values(array_unique(array_map('intval', $lineIds)));
    if (!$lineIds) return [];
    $st = $pdo->prepare('SELECT d.order_item_id, SUM(d.qty) FROM deliveries d JOIN users u ON u.id = d.delivered_by WHERE u.role = \'seller\' AND d.order_item_id IN (' . implode(',', $lineIds) . ') GROUP BY d.order_item_id');
    $st->execute(); $out = [];
    foreach ($st->fetchAll(PDO::FETCH_NUM) as $r) $out[(int)$r[0]] = (int)$r[1];
    return $out;
}
/** A refund of more packets than the line can give back (the rest was delivered by Serving) is refused with a clear message */
function refund_check_locked(array $lines, array $do, array $locked): void {
    foreach ($do as $id => $q) {
        $L = $lines[$id]; $max = (int)$L['qty'] - min((int)$L['qty'], (int)($locked[$id] ?? 0));
        if ($q > $max) throw new RuntimeException(t('rf.err_locked', ['name' => $L['item_name'], 'n' => $max]));
    }
}

/** Gives the refund. $qtys: order_item_id => packets. Returns ['total' => amount, 'packets' => n, 'order' => code]. Throws RuntimeException with a message for the user. */
/** $by = the stall admin who gives the refund of a SUSPECTED coupon himself (includes/suspect_refund.php): any date, only packets that were never given; booked on him, not on the cashier ($me). */
function do_refund(PDO $pdo, array $me, string $code, array $qtys, bool $stockBack, ?array $by = null, bool $anyDay = false): array {   // $anyDay = a self order of the stall admin (stall/self_refund.php): orders of earlier days too
    $pdo->beginTransaction();
    try {
        $o = refund_find_order($pdo, (int)$me['id'], $code, true);
        if (!$o) throw new RuntimeException(t('rf.err_order'));
        if ((!$by && !user_refund_ok((int)$me['id'])) || $o['payment_method'] !== 'cash') throw new RuntimeException(t('rf.err_online'));
        $grp = refund_group_orders($pdo, $o, true);   // a combined order: all its parts are refunded together
        $ordById = array_column($grp, null, 'id'); $vis = (string)$grp[0]['order_code'];   // the code the customer holds is the first part
        if (!$by && !$anyDay) foreach ($grp as $go) if (!refund_order_open($go)) throw new RuntimeException(t('rf.err_old'));
        $lines = array_column(refund_group_lines($pdo, $grp, true), null, 'id');
        $do = [];
        foreach ($qtys as $id => $q) {
            $id = (int)$id; $q = (int)$q;
            if ($q < 1) continue;
            if (!isset($lines[$id])) throw new RuntimeException(t('rf.err_order'));
            if ($q > (int)$lines[$id]['qty']) throw new RuntimeException(t('rf.err_qty', ['name' => $lines[$id]['item_name'], 'n' => (int)$lines[$id]['qty']]));
            if ($by && (!empty($ordById[(int)$lines[$id]['order_id']]['suspect_off']) || $q > (int)$lines[$id]['qty'] - (int)$lines[$id]['delivered_qty'])) throw new RuntimeException(t('susp.err_nf'));   // reverted or given in the meantime
            $do[$id] = $q;
        }
        if (!$do) throw new RuntimeException(t('rf.err_none'));
        refund_check_locked($lines, $do, refund_locked($pdo, array_keys($lines)));   // what Serving has delivered is final

        // a self order of an earlier day: these items start from 0 every day, so the packets go back to the stock of THAT day (so_day_stock()), never into today's stall stock
        $noStk = ($anyDay && carry_ready() && !refund_order_open($grp[0])) ? array_flip(array_map('intval', $pdo->query('SELECT id FROM items WHERE carry_forward = 0 AND id IN (' . implode(',', array_map(fn($i) => (int)$lines[$i]['item_id'], array_keys($do))) . ')')->fetchAll(PDO::FETCH_COLUMN))) : [];
        $total = 0.0; $packets = 0; $packTotal = 0.0; $perOrder = [];
        $delRows = $pdo->prepare('SELECT d.id, d.qty, u.stall_id FROM deliveries d LEFT JOIN users u ON u.id = d.delivered_by WHERE d.order_item_id = ? ORDER BY d.id DESC');
        $delDel = $pdo->prepare('DELETE FROM deliveries WHERE id = ?'); $delUp = $pdo->prepare('UPDATE deliveries SET qty = qty - ? WHERE id = ?');
        $stk = $pdo->prepare('INSERT INTO stall_items (item_id, stall_id, stock) VALUES (?,?,?) ON DUPLICATE KEY UPDATE stock = stock + VALUES(stock)');
        $packOn = refund_pack_ready();
        $insR = $pdo->prepare('INSERT INTO refunds (order_id, order_code, stall_id, user_id, item_id, item_name, qty, qty_delivered, stock_back, unit_price, amount, payment_method' . ($packOn ? ', pack_amount' : '') . ') VALUES (?,?,?,?,?,?,?,?,?,?,?,?' . ($packOn ? ',?' : '') . ')');
        foreach ($do as $id => $r) {
            $L = $lines[$id]; $Lo = $ordById[(int)$L['order_id']]; $pending = (int)$L['qty'] - (int)$L['delivered_qty'];
            $fromDelivered = max(0, $r - $pending);                     // undelivered packets go first
            if ($fromDelivered > 0) {                                   // reverse the latest deliveries
                $rem = $fromDelivered; $delRows->execute([$id]);
                foreach ($delRows->fetchAll() as $d) {
                    if ($rem < 1) break;
                    $take = min($rem, (int)$d['qty']);
                    if ($take === (int)$d['qty']) $delDel->execute([(int)$d['id']]); else $delUp->execute([$take, (int)$d['id']]);
                    if ($stockBack && $d['stall_id'] !== null && !isset($noStk[(int)$L['item_id']])) $stk->execute([(int)$L['item_id'], (int)$d['stall_id'], $take]);
                    $rem -= $take;
                }
                if ($rem > 0) throw new RuntimeException(t('api.server'));   // deliveries do not add up: never happens, refuse instead of guessing
            }
            pool_refund($pdo, (int)$Lo['stall_id'], $id, (int)$L['item_id'], $r, ($r - $fromDelivered) + ($stockBack ? $fromDelivered : 0));   // stock items (dish) taken by this sale
            $newQty = (int)$L['qty'] - $r;
            if ($newQty === 0) $pdo->prepare('DELETE FROM order_items WHERE id = ?')->execute([$id]);
            else $pdo->prepare('UPDATE order_items SET qty = ?, delivered_qty = delivered_qty - ? WHERE id = ?')->execute([$newQty, $fromDelivered, $id]);
            $amt = round($r * (float)$L['price'], 2); $total += $amt; $packets += $r; $perOrder[(int)$Lo['id']] = ($perOrder[(int)$Lo['id']] ?? 0) + $amt;   // the price of the line already includes the packaging charge, so it is refunded too
            $pk = min($amt, round($r * (float)$L['pack_charge'], 2)); $packTotal += $pk;
            $row = [(int)$Lo['id'], $vis, (int)$Lo['stall_id'], (int)($by['id'] ?? $me['id']), $L['item_id'], $L['item_name'], $r, $fromDelivered, ($stockBack && $fromDelivered > 0) ? 1 : 0, $L['price'], $amt, $Lo['payment_method']];
            if ($packOn) $row[] = $pk;
            $insR->execute($row);
        }
        // totals of the order are recalculated from its lines (never by subtracting), so they can not drift
        foreach ($perOrder as $oid => $share) $pdo->prepare('UPDATE orders o SET o.total_qty = (SELECT COALESCE(SUM(qty), 0) FROM order_items WHERE order_id = o.id),
                         o.total_weight = (SELECT COALESCE(SUM(qty * weight), 0) FROM order_items WHERE order_id = o.id),
                         o.total_amount = (SELECT COALESCE(SUM(qty * price), 0) FROM order_items WHERE order_id = o.id),
                         o.refund_total = o.refund_total + ? WHERE o.id = ?')->execute([number_format($share, 2, '.', ''), $oid]);
        $pdo->commit();
        return ['total' => $total, 'packets' => $packets, 'order' => $vis, 'pack' => $packTotal];
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

/** Refund rows of stalls in a business-date range, newest first */
function refunds_list(PDO $pdo, array $stallIds, string $from, string $to, int $userId = 0, string $cat = ''): array {   // $cat: category of the order taker ('' = every category that is ON); one user = no category filter
    $stallIds = array_values(array_unique(array_map('intval', $stallIds)));
    if (!$stallIds) return [];
    $H = (int)DAY_ROLLOVER_HOUR;
    $sql = 'SELECT r.*, u.username, s.name AS stall_name, ro.user_id AS order_user FROM refunds r JOIN users u ON u.id = r.user_id JOIN stalls s ON s.id = r.stall_id LEFT JOIN orders ro ON ro.id = r.order_id
            WHERE r.stall_id IN (' . implode(',', array_fill(0, count($stallIds), '?')) . ") AND r.refunded_at >= DATE_ADD(?, INTERVAL $H HOUR) AND r.refunded_at < DATE_ADD(?, INTERVAL " . (24 + $H) . ' HOUR)'
         . ($userId ? ' AND r.user_id = ?' : cat_exact_sql('COALESCE(ro.category, u.category)', $cat)) . ' ORDER BY r.id DESC LIMIT 500';
    try { $st = $pdo->prepare($sql); $st->execute(array_merge($stallIds, [$from, $to], $userId ? [$userId] : [])); return $st->fetchAll(); }
    catch (Throwable $e) { return []; }   // refunds table not created yet
}
/** Table of refunds (used by the user page and the stall report) */
function render_refunds_table(array $rows, bool $showStall = false, bool $showUser = true): void {
    if (!$rows) { echo '<p class="empty">' . e(t('rf.none')) . '</p>'; return; }
    $tq = 0; $ta = 0.0; ?>
  <div class="st-wrap"><table class="rtable">
    <thead><tr><th><?= e(t('th.date')) ?></th><?php if ($showStall): ?><th><?= e(t('common.stall')) ?></th><?php endif; ?><th><?= e(t('rf.order')) ?></th><?php if ($showUser): ?><th><?= e(t('th.username')) ?></th><?php endif; ?>
      <th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.qty')) ?></th><th class="num"><?= e(t('th.amount')) ?></th><th><?= e(t('th.payment')) ?></th><th><?= e(t('rf.was_delivered')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $tq += (int)$r['qty']; $ta += (float)$r['amount']; $ts = strtotime($r['refunded_at']); ?>
      <tr><td data-label="<?= e(t('th.date')) ?>"><?= e(fmt_dt($ts, false)) ?></td>
        <?php if ($showStall): ?><td data-label="<?= e(t('common.stall')) ?>"><?= e($r['stall_name']) ?></td><?php endif; ?>
        <td data-label="<?= e(t('rf.order')) ?>" class="mono"><?= e($r['order_code']) ?></td>
        <?php if ($showUser): ?><td data-label="<?= e(t('th.username')) ?>"><?= e($r['username']) ?></td><?php endif; ?>
        <td data-label="<?= e(t('th.item')) ?>"><?= e($r['item_name']) ?></td><td data-label="<?= e(t('th.qty')) ?>" class="num"><?= (int)$r['qty'] ?></td>
        <td data-label="<?= e(t('th.amount')) ?>" class="num"><?= e(money($r['amount'])) ?><?php if (!empty($r['pack_amount']) && (float)$r['pack_amount'] > 0): ?><div class="muted small">📦 <?= e(t('rf.incl_pack', ['amt' => money($r['pack_amount'])])) ?></div><?php endif; ?></td><td data-label="<?= e(t('th.payment')) ?>"><?= e(t('pay.' . $r['payment_method'])) ?></td>
        <td data-label="<?= e(t('rf.was_delivered')) ?>"><?= (int)$r['qty_delivered'] > 0 ? (int)$r['qty_delivered'] . ($r['stock_back'] ? ' · ' . e(t('rf.back_in_stock')) : '') : '<span class="muted">—</span>' ?></td></tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr class="grand-row"><td colspan="<?= 2 + ($showStall ? 1 : 0) + ($showUser ? 1 : 0) ?>"><b><?= e(t('common.total')) ?></b></td><td class="num"><b><?= $tq ?></b></td><td class="num"><b><?= e(money($ta)) ?></b></td><td colspan="2"></td></tr></tfoot>
  </table></div>
<?php }
