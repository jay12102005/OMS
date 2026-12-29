<?php
/** ORDER PERSON - tables (upgrade.sql section 101). stalls.order_on: chosen in the form of the Stall Admin together with Kitchen person = Yes (Food stalls only). When it is Yes AND the stall has an active Order person:
 *  the Order person picks a table and adds items with a spicy level (one "Add" = one round = one ticket of the kitchen) -> kitchen presses ready -> ... more rounds ... -> Complete -> the bill goes to the Coupon Cashier -> he takes the money.
 *  Only then a normal order is made (handed over already, no Serving), so every report, refund and cash page works as always.
 *  The stock of the stall goes down when a round is added; a removed line / cancelled bill gives it back. dine_bills.status: 1 open, 2 waits for payment, 3 paid, 4 cancelled. dine_rounds.state: 1 in preparation, 2 ready. */
const DN_SPICE = [1 => 'low', 2 => 'medium', 3 => 'high'];
function dn_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = kt_ready() && schema_has("SHOW TABLES LIKE 'dine_lines'") && schema_has("SHOW COLUMNS FROM orders LIKE 'bill_id'") && schema_has("SHOW COLUMNS FROM stalls LIKE 'order_on'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** kitchen can reject an item of a table (upgrade.sql section 102: dine_lines.rejected_at / rejected_by). A rejected line stays visible for the Order person but is not in the bill. */
function dn_rej_ready(): bool { static $r = null; if ($r === null) { try { $r = dn_ready() && schema_has("SHOW COLUMNS FROM dine_lines LIKE 'rejected_at'"); } catch (Throwable $e) { $r = false; } } return $r; }
function dn_live_sql(string $l = 'l'): string { return dn_rej_ready() ? " AND $l.rejected_at IS NULL" : ''; }
/** stall id => [on (Yes in the form), active (Yes + an active Order person)] of the open event */
function dn_all(): array {
    static $c = []; $ev = ev();
    if (!dn_ready() || is_book()) return [];
    if (!isset($c[$ev])) {
        $c[$ev] = []; $q = db()->prepare("SELECT s.id, EXISTS (SELECT 1 FROM users u WHERE u.stall_id = s.id AND u.role = 'waiter' AND u.is_active = 1) AS act FROM stalls s WHERE s.event_id = ? AND s.kitchen_on = 1 AND s.order_on = 1"); $q->execute([$ev]);
        foreach ($q->fetchAll() as $r) $c[$ev][(int)$r['id']] = (int)$r['act'] === 1;
    }
    return $c[$ev];
}
function dn_on(int $sid): bool { return isset(dn_all()[$sid]); }
function dn_active(int $sid): bool { return !empty(dn_all()[$sid]); }
/** bills that wait for the cashier. They must be paid even when the Order person was switched off meanwhile. */
function dn_unpaid(int $sid): int { if (!dn_ready()) return 0; $q = db()->prepare('SELECT COUNT(*) FROM dine_bills WHERE stall_id = ? AND status = 2'); $q->execute([$sid]); return (int)$q->fetchColumn(); }
/** tables with an open bill (not completed or not paid) */
function dn_bills_open(int $sid): int { if (!dn_ready()) return 0; $q = db()->prepare('SELECT COUNT(*) FROM dine_bills WHERE stall_id = ? AND status IN (1,2)'); $q->execute([$sid]); return (int)$q->fetchColumn(); }
/** ice cream & cold drinks have no spicy level */
function dn_spicy(string $cat): bool { return $cat !== 'ice'; }
function dn_cats(int $sid): array { return array_values(array_filter(stall_cats_on($sid), fn($c) => !stall_cat_pending($sid, $c))); }
/** SQL: today's menu of one category of a stall with an Order person: every item of the menu in the order it was ticked, no Serving needed. Params: [stallId] */
function dn_items_sql(string $extra, string $cat): string { return stall_barcode_items_sql($extra, $cat); }
/** categories sold by the stalls with an Order person (the godown shows their menu items although no Serving has them) */
function dn_event_cats_sql(string $col): string { $c = []; foreach (array_keys(dn_all()) as $s) foreach (stall_cats($s) as $k) $c[$k] = db()->quote((string)$k); return $c ? "$col IN (" . implode(',', $c) . ')' : '1 = 0'; }
/** today's menu of the stall, every category (no Serving needed). $only = just these item ids */
function dn_items(PDO $pdo, int $sid, array $only = []): array {
    $x = $only ? ' AND i.id IN (' . implode(',', array_map('intval', $only)) . ')' : ''; $o = [];
    foreach (dn_cats($sid) as $c) { $q = $pdo->prepare(dn_items_sql($x, $c)); $q->execute([$sid]); foreach ($q->fetchAll() as $r) $o[] = $r; }
    return mp_rows($o, $sid);
}
/** runs $f inside a transaction, again after a deadlock */
function dn_tx(PDO $pdo, callable $f) {
    for ($n = 0; ; $n++) {
        try { $pdo->beginTransaction(); $r = $f(); $pdo->commit(); return $r; }
        catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); if ($e instanceof PDOException && in_array($e->errorInfo[1] ?? 0, [1213, 1205], true) && $n < 2) { usleep(random_int(30000, 120000)); continue; } throw $e; }
    }
}
function dn_stock_back(PDO $pdo, int $sid, array $lines): void {   // only what was taken from TODAY's stock
    $u = $pdo->prepare('UPDATE stall_items SET stock = stock + ? WHERE stall_id = ? AND item_id = ?'); usort($lines, fn($a, $b) => $a['item_id'] <=> $b['item_id']);
    foreach ($lines as $l) if ((string)$l['created_at'] >= today_start()) $u->execute([(int)$l['qty'], $sid, (int)$l['item_id']]);
}
/** one "Add": the items go to the kitchen, the table gets a bill when it has none. $rid = same press sent twice -> saved once. */
function dn_add(PDO $pdo, array $me, int $sid, int $tableId, string $rid, array $in, int $seen = 0): void {
    if ($rid === '') throw new RuntimeException(t('api.unknown'));
    $want = []; $need = [];
    foreach ($in as $l) {
        $id = (int)($l['id'] ?? 0); $q = (int)($l['qty'] ?? 0); $sp = (int)($l['spice'] ?? 0); if ($id < 1 || $q < 1 || $q > 999) continue;
        $sp = isset(DN_SPICE[$sp]) ? $sp : 0; $p = is_numeric($l['price'] ?? null) ? number_format((float)$l['price'], 2, '.', '') : ''; $k = "$id|$sp|$p"; $want[$k] = ['id' => $id, 'sp' => $sp, 'p' => $p, 'q' => ($want[$k]['q'] ?? 0) + $q]; $need[$id] = ($need[$id] ?? 0) + $q;
    }
    if (!$want) throw new RuntimeException(t('api.cart_empty'));
    ksort($need);
    $done = function () use ($pdo, $rid, $me): bool { $q = $pdo->prepare('SELECT 1 FROM dine_rounds WHERE rid = ? AND user_id = ?'); $q->execute([$rid, (int)$me['id']]); return (bool)$q->fetchColumn(); };
    if ($done()) return;
    try {
        dn_tx($pdo, function () use ($pdo, $me, $sid, $tableId, $rid, $want, $need, $seen) {
            $q = $pdo->prepare('SELECT * FROM dine_tables WHERE id = ? AND stall_id = ? AND is_active = 1 FOR UPDATE'); $q->execute([$tableId, $sid]); $tb = $q->fetch(); if (!$tb) throw new RuntimeException(t('api.dn_table'));
            $q = $pdo->prepare('SELECT id, status FROM dine_bills WHERE table_id = ? AND status = 1 FOR UPDATE'); $q->execute([$tableId]); $b = $q->fetch();   // a completed bill waits at the cashier, the table is free for the next guests
            if ($seen > 0 && (int)($b['id'] ?? 0) !== $seen) throw new RuntimeException(t('api.dn_at_cashier'));   // another phone completed the bill meanwhile: these items must not start a new bill unnoticed
            $ids = array_keys($need); $in = implode(',', $ids);
            $pdo->query("SELECT item_id FROM stall_items WHERE stall_id = $sid AND item_id IN ($in) ORDER BY item_id FOR UPDATE")->fetchAll();
            $db = array_column(dn_items($pdo, $sid, $ids), null, 'id'); if (count($db) !== count($need)) throw new RuntimeException(t('api.unavailable'));
            $dec = $pdo->prepare('UPDATE stall_items SET stock = stock - ? WHERE stall_id = ? AND item_id = ? AND stock >= ?');
            foreach ($need as $id => $n) {
                if ($db[$id]['stopped']) throw new RuntimeException(ctry_stop_msg($db[$id]));
                $dec->execute([$n, $sid, $id, $n]);
                if ($dec->rowCount() !== 1) throw new RuntimeException((int)$db[$id]['stock'] < 1 ? t('api.out_of_stock', ['name' => $db[$id]['name']]) : t('api.only_left', ['name' => $db[$id]['name'], 'n' => (int)$db[$id]['stock']]));
            }
            if ($b) $bid = (int)$b['id']; else { $pdo->prepare('INSERT INTO dine_bills (stall_id, table_id, table_name, opened_by) VALUES (?,?,?,?)')->execute([$sid, $tableId, $tb['name'], (int)$me['id']]); $bid = (int)$pdo->lastInsertId(); }
            $kit = kt_active($sid);   // no active Kitchen person: nothing waits, the round counts as ready
            $round = function (bool $k, string $r) use ($pdo, $bid, $sid, $me): int { $pdo->prepare('INSERT INTO dine_rounds (bill_id, stall_id, user_id, rid, state, kprint' . ($k ? '' : ', ready_at') . ') VALUES (?,?,?,?,?,?' . ($k ? '' : ',NOW()') . ')')->execute([$bid, $sid, (int)$me['id'], $r, $k ? 1 : 2, $k ? 0 : 1]); return (int)$pdo->lastInsertId(); };
            $noK = $kit ? array_flip(kti_off($pdo, $sid, $ids)) : []; $rounds = [];   // items the stall admin switched off for the kitchen: a round of their own, ready at once
            $ins = $pdo->prepare('INSERT INTO dine_lines (bill_id, round_id, item_id, item_name, category, price, weight, qty, spice) VALUES (?,?,?,?,?,?,?,?,?)');
            foreach ($want as $w) { $d = $db[$w['id']]; $wk = $kit && !isset($noK[$w['id']]); $rd = $rounds[(int)$wk] ??= $round($wk, $rounds ? $rid . '-2' : $rid); $pr = mp_parts($d, $w['q'], $w['p'] === '' ? [] : [$w['p'] => $w['q']])[0][0]; $ins->execute([$bid, $rd, $w['id'], mp_name($d, $pr, $sid), $d['category'], $pr, $d['weight'], $w['q'], dn_spicy((string)$d['category']) && $w['sp'] ? $w['sp'] : null]); }
        });
    } catch (PDOException $e) { if (($e->errorInfo[1] ?? 0) == 1062 && $done()) return; throw $e; }   // the same press arrived twice at the same moment
}
/** a line that the kitchen has not made yet is taken off the table */
function dn_remove(PDO $pdo, int $sid, int $lineId): void {
    dn_tx($pdo, function () use ($pdo, $sid, $lineId) {
        $q = $pdo->prepare('SELECT bill_id FROM dine_lines WHERE id = ?'); $q->execute([$lineId]); $bid = (int)$q->fetchColumn();
        $q = $pdo->prepare('SELECT status FROM dine_bills WHERE id = ? AND stall_id = ? FOR UPDATE'); $q->execute([$bid, $sid]); $st = $q->fetchColumn();
        if ($st === false) return;   // already removed
        if ((int)$st !== 1) throw new RuntimeException(t('api.dn_at_cashier'));
        $q = $pdo->prepare('SELECT l.*, r.state, r.ready_by, r.created_at FROM dine_lines l JOIN dine_rounds r ON r.id = l.round_id WHERE l.id = ? FOR UPDATE'); $q->execute([$lineId]); $l = $q->fetch(); if (!$l || !empty($l['rejected_at'])) return;   // the kitchen rejected it: the stock is back already
        if ((int)$l['state'] === 2 && $l['ready_by'] !== null) throw new RuntimeException(t('api.dn_made'));
        $pdo->prepare('DELETE FROM dine_lines WHERE id = ?')->execute([$lineId]); dn_stock_back($pdo, $sid, [$l]);
        $q = $pdo->prepare('SELECT 1 FROM dine_lines l WHERE l.bill_id = ?' . dn_live_sql() . ' LIMIT 1'); $q->execute([$bid]);
        if (!$q->fetchColumn()) $pdo->prepare('UPDATE dine_bills SET status = 4 WHERE id = ?')->execute([$bid]);   // nothing left: the table is free
    });
}
/** Stall admin: a bill nobody will pay (guests left, mistake). The table is free and today's stock comes back. */
function dn_cancel(PDO $pdo, array $me, int $sid, int $bid): bool {
    return dn_tx($pdo, function () use ($pdo, $me, $sid, $bid) {
        $q = $pdo->prepare('SELECT status FROM dine_bills WHERE id = ? AND stall_id = ? FOR UPDATE'); $q->execute([$bid, $sid]); if (!in_array((int)$q->fetchColumn(), [1, 2], true)) return false;
        $q = $pdo->prepare('SELECT l.item_id, l.qty, r.created_at FROM dine_lines l JOIN dine_rounds r ON r.id = l.round_id WHERE l.bill_id = ?' . dn_live_sql()); $q->execute([$bid]); dn_stock_back($pdo, $sid, $q->fetchAll());
        $pdo->prepare('UPDATE dine_bills SET status = 4, paid_by = ?, paid_at = NOW() WHERE id = ?')->execute([(int)$me['id'], $bid]); return true;
    });
}
/** Kitchen: an item ($lineId) or the whole round (0) can not be made. It leaves the bill, the stock comes back, the Order person sees it as rejected. */
function dn_reject(PDO $pdo, array $me, int $sid, int $roundId, int $lineId): void {
    if (!dn_rej_ready()) throw new RuntimeException(t('api.unknown'));
    dn_tx($pdo, function () use ($pdo, $me, $sid, $roundId, $lineId) {
        $q = $pdo->prepare('SELECT bill_id FROM dine_rounds WHERE id = ? AND stall_id = ?'); $q->execute([$roundId, $sid]); $bid = (int)$q->fetchColumn();
        $q = $pdo->prepare('SELECT t.id FROM dine_tables t JOIN dine_bills b ON b.table_id = t.id WHERE b.id = ? FOR UPDATE'); $q->execute([$bid]); $tid = (int)$q->fetchColumn();
        $q = $pdo->prepare('SELECT status FROM dine_bills WHERE id = ? AND stall_id = ? FOR UPDATE'); $q->execute([$bid, $sid]); $st = (int)$q->fetchColumn();
        if ($st !== 1 && $st !== 2) throw new RuntimeException(t($st === 3 ? 'api.dn_paid' : 'api.dn_changed'));
        $q = $pdo->prepare('SELECT state, created_at FROM dine_rounds WHERE id = ? FOR UPDATE'); $q->execute([$roundId]); $r = $q->fetch();
        if ((int)$r['state'] !== 1) throw new RuntimeException(t('api.dn_made'));
        $q = $pdo->prepare('SELECT * FROM dine_lines WHERE round_id = ? AND rejected_at IS NULL' . ($lineId ? ' AND id = ?' : '') . ' FOR UPDATE'); $q->execute($lineId ? [$roundId, $lineId] : [$roundId]); $ls = $q->fetchAll();
        if (!$ls) return;   // pressed twice, or the Order person removed it
        $pdo->prepare('UPDATE dine_lines SET rejected_at = NOW(), rejected_by = ? WHERE id IN (' . implode(',', array_map(fn($l) => (int)$l['id'], $ls)) . ')')->execute([(int)$me['id']]);
        dn_stock_back($pdo, $sid, array_map(fn($l) => $l + ['created_at' => $r['created_at']], $ls));
        if ($st === 2) { $q = $pdo->prepare('SELECT 1 FROM dine_lines WHERE bill_id = ? AND rejected_at IS NULL LIMIT 1'); $q->execute([$bid]); if (!$q->fetchColumn()) $pdo->prepare('UPDATE dine_bills SET status = ?, completed_at = NULL WHERE id = ?')->execute([dn_other_open($pdo, $tid, $bid) ? 4 : 1, $bid]); }   // nothing left to pay: back to the Order person (closed when the table has new guests)
    });
}
/** Order person: Complete (the bill goes to the cashier). Only when the kitchen has made everything. $total = what the page showed (another phone may have added something). */
function dn_complete(PDO $pdo, int $sid, int $bid, float $total): void {
    dn_tx($pdo, function () use ($pdo, $sid, $bid, $total) {
        $q = $pdo->prepare('SELECT status FROM dine_bills WHERE id = ? AND stall_id = ? FOR UPDATE'); $q->execute([$bid, $sid]); $st = (int)$q->fetchColumn();
        if ($st === 2) return;
        $b = $st === 1 ? (dn_bills($pdo, $sid, '1', $bid)[$bid] ?? null) : null;
        if (!$b || $b['qty'] < 1 || abs($b['total'] - $total) > 0.005) throw new RuntimeException(t('api.dn_changed'));
        if ($b['prep'] > 0) throw new RuntimeException(t('js.dn_wait_kitchen'));
        $pdo->prepare('UPDATE dine_bills SET status = 2, completed_at = NOW() WHERE id = ?')->execute([$bid]);
    });
}
/** has the table another open bill (new guests)? */
function dn_other_open(PDO $pdo, int $tableId, int $bid): bool { $q = $pdo->prepare('SELECT 1 FROM dine_bills WHERE table_id = ? AND status = 1 AND id <> ? LIMIT 1'); $q->execute([$tableId, $bid]); return (bool)$q->fetchColumn(); }
/** Order person: a completed bill that is not paid yet is opened again. Only while nobody new sits at the table: a table has one open bill. */
function dn_reopen(PDO $pdo, int $sid, int $tableId, int $bid): void {
    dn_tx($pdo, function () use ($pdo, $sid, $tableId, $bid) {
        $q = $pdo->prepare('SELECT id FROM dine_tables WHERE id = ? AND stall_id = ? FOR UPDATE'); $q->execute([$tableId, $sid]); if (!$q->fetchColumn()) throw new RuntimeException(t('api.dn_table'));
        $q = $pdo->prepare('SELECT status FROM dine_bills WHERE id = ? AND stall_id = ? AND table_id = ? FOR UPDATE'); $q->execute([$bid, $sid, $tableId]); $st = (int)$q->fetchColumn();
        if ($st === 1) return;   // pressed twice
        if ($st !== 2) throw new RuntimeException(t($st === 3 ? 'api.dn_paid' : 'api.dn_changed'));
        if (dn_other_open($pdo, $tableId, $bid)) throw new RuntimeException(t('api.dn_new_guests'));
        $pdo->prepare('UPDATE dine_bills SET status = 1, completed_at = NULL WHERE id = ?')->execute([$bid]);
    });
}
/** Order person: everything of the table was rejected, the table is free again */
function dn_free(PDO $pdo, int $sid, int $bid): void {
    dn_tx($pdo, function () use ($pdo, $sid, $bid) {
        $q = $pdo->prepare('SELECT status FROM dine_bills WHERE id = ? AND stall_id = ? FOR UPDATE'); $q->execute([$bid, $sid]); if ((int)$q->fetchColumn() !== 1) return;
        if ((dn_bills($pdo, $sid, '1', $bid)[$bid]['qty'] ?? 0) > 0) throw new RuntimeException(t('api.dn_changed'));
        $pdo->prepare('UPDATE dine_bills SET status = 4 WHERE id = ?')->execute([$bid]);
    });
}
/** open bills of the stall with their lines: [bill id => row + total, qty, prep, rej, lines]. A round nobody can finish (no active Kitchen person, an older day) does not count as in preparation, so a table never gets stuck. */
function dn_bills(PDO $pdo, int $sid, string $status = '1,2', int $only = 0): array {
    $q = $pdo->prepare("SELECT b.*, u.name AS by_name, u.username FROM dine_bills b LEFT JOIN users u ON u.id = b.opened_by WHERE b.stall_id = ? AND b.status IN ($status)" . ($only ? ' AND b.id = ' . $only : '') . ' ORDER BY COALESCE(b.completed_at, b.opened_at), b.id'); $q->execute([$sid]);
    $o = []; foreach ($q->fetchAll() as $b) $o[(int)$b['id']] = $b + ['total' => 0.0, 'qty' => 0, 'prep' => 0, 'rej' => 0, 'lines' => []]; $kit = kt_active($sid); $t0 = today_start();
    if (!$o) return [];
    $bl = $pdo->query('SELECT l.*, r.state, r.ready_by, r.created_at FROM dine_lines l JOIN dine_rounds r ON r.id = l.round_id WHERE l.bill_id IN (' . implode(',', array_keys($o)) . ') ORDER BY l.id')->fetchAll();
    foreach (by_code($bl) as $l) {
        $b = &$o[(int)$l['bill_id']]; if (!$kit || (string)$l['created_at'] < $t0) $l['state'] = 2;
        if (!empty($l['rejected_at'])) { $b['rej']++; $b['lines'][] = $l; unset($b); continue; }
        $b['total'] = round($b['total'] + (float)$l['price'] * (int)$l['qty'], 2); $b['qty'] += (int)$l['qty']; if ((int)$l['state'] === 1) $b['prep'] += (int)$l['qty']; $b['lines'][] = $l; unset($b);
    }
    return $o;
}
/** the lines of a bill as the customer sees them: one line per item and price */
function dn_sum(array $lines): array {
    $s = []; foreach ($lines as $l) { if (!empty($l['rejected_at'])) continue; $k = $l['item_id'] . '|' . $l['price']; $s[$k] ??= ['item_id' => (int)$l['item_id'], 'name' => $l['item_name'], 'category' => $l['category'], 'price' => (float)$l['price'], 'weight' => (float)$l['weight'], 'qty' => 0]; $s[$k]['qty'] += (int)$l['qty']; }
    return array_values($s);
}
/** The cashier took the money: the bill becomes a normal order (one part per category, all delivered). Returns the order id; pressed twice = the same order. */
function dn_pay(PDO $pdo, array $me, int $sid, int $bid, string $pay, float $seen): int {
    return dn_tx($pdo, function () use ($pdo, $me, $sid, $bid, $pay, $seen): int {
        $q = $pdo->prepare('SELECT * FROM dine_bills WHERE id = ? AND stall_id = ? FOR UPDATE'); $q->execute([$bid, $sid]); $b = $q->fetch();
        if ($b && (int)$b['status'] === 3 && (int)$b['paid_by'] === (int)$me['id'] && $b['order_id']) return (int)$b['order_id'];
        if (!$b || (int)$b['status'] !== 2) throw new RuntimeException(t($b && (int)$b['status'] === 3 ? 'api.dn_paid' : 'api.dn_changed'));
        $q = $pdo->prepare('SELECT * FROM dine_lines WHERE bill_id = ? ORDER BY id'); $q->execute([$bid]); $parts = []; $total = 0.0;
        foreach (dn_sum($q->fetchAll()) as $l) { $parts[ogrp_ready() ? $l['category'] : ''][] = $l; $total += $l['price'] * $l['qty']; }
        if (!$parts || abs($total - $seen) > 0.005) throw new RuntimeException(t('api.dn_changed'));   // another amount than the cashier saw on the screen
        $evc = orders_ev_ready(); $ids = [];
        $insO = $pdo->prepare('INSERT INTO orders (order_code, ' . ($evc ? 'event_id, ' : '') . 'stall_id, category, user_id, payment_method, total_qty, total_weight, total_amount, table_no, bill_id) VALUES (?,' . ($evc ? '?,' : '') . '?,?,?,?,?,?,?,?,?)');
        $insL = $pdo->prepare('INSERT INTO order_items (order_id, item_id, item_name, price, weight, qty, delivered_qty, pack_charge) VALUES (?,?,?,?,?,?,?,0)');
        $insD = $pdo->prepare('INSERT INTO deliveries (order_item_id, qty, delivered_by) VALUES (?,?,?)');
        foreach ($parts as $lines) {
            $n = 0; $w = 0.0; $a = 0.0; foreach ($lines as $l) { $n += $l['qty']; $w += $l['qty'] * $l['weight']; $a += $l['qty'] * $l['price']; }
            $insO->execute(array_merge([gen_order_code($pdo)], $evc ? [ev()] : [], [$sid, $lines[0]['category'], (int)$me['id'], $pay, $n, $w, round($a, 2), $b['table_name'], $bid])); $oid = (int)$pdo->lastInsertId(); $ids[] = $oid;
            foreach ($lines as $l) {
                $insL->execute([$oid, $l['item_id'], $l['name'], $l['price'], $l['weight'], $l['qty'], $l['qty']]); $li = (int)$pdo->lastInsertId();
                $insD->execute([$li, $l['qty'], (int)$me['id']]);   // the stock of the item went down when it was ordered
                pool_use($pdo, $sid, $li, $l['item_id'], $l['qty']);   // the stock item (dish) of this item goes down
            }
        }
        if (count($ids) > 1) $pdo->prepare('UPDATE orders SET group_id = ? WHERE id IN (' . implode(',', $ids) . ')')->execute([$ids[0]]);
        $pdo->prepare('UPDATE dine_bills SET status = 3, paid_by = ?, paid_at = NOW(), order_id = ? WHERE id = ?')->execute([(int)$me['id'], $ids[0], $bid]);
        return $ids[0];
    });
}
/** the paid order as the page prints it: one receipt for all the parts */
function dn_receipt(PDO $pdo, int $oid): array {
    $o = fetch_orders($pdo, 'o.id = ?', [$oid])[0];
    if ((int)($o['group'] ?? 0) > 0) foreach (fetch_orders($pdo, 'o.group_id = ? AND o.id <> ?', [$oid, $oid], 'o.id', 10) as $x) { $o['items'] = array_merge($o['items'], $x['items']); foreach (['total_qty', 'total_amount', 'total_weight'] as $f) $o[$f] += $x[$f] ?? 0; }
    return $o;
}
/** the rounds of the tables for the kitchen page, in the form of kt_tickets(). id = minus the round id. Ready ones only while the bill is open: after Complete the table is free. */
function dn_tickets(PDO $pdo, int $sid, int $state): array {
    if (!dn_ready()) return [];
    $q = $pdo->prepare('SELECT r.*, b.table_id, b.table_name, u.username, l.id AS lid, l.item_id, l.item_name, l.qty, l.spice FROM (SELECT * FROM dine_rounds WHERE stall_id = ? AND state = ? AND created_at >= ?' . ($state === 2 ? ' AND ready_by IS NOT NULL AND bill_id IN (SELECT id FROM dine_bills WHERE stall_id = ' . $sid . ' AND status = 1)' : '') . ' ORDER BY ' . ($state === 1 ? 'id LIMIT 400' : 'ready_at DESC LIMIT 200') . ') r
        JOIN dine_bills b ON b.id = r.bill_id AND b.status <> 4 JOIN dine_lines l ON l.round_id = r.id' . dn_live_sql() . ' LEFT JOIN users u ON u.id = r.user_id ORDER BY l.id'); $q->execute([$sid, $state, today_start()]); $o = [];
    foreach (by_code($q->fetchAll()) as $r) {
        $i = (int)$r['id']; $o[$i] ??= ['id' => -$i, 'code' => 'B' . $r['bill_id'], 'tid' => (int)$r['table_id'], 'table' => (string)$r['table_name'], 'at' => date('h:i A', strtotime($r['created_at'])), 'ts' => strtotime($r['created_at']), 'rts' => $r['ready_at'] ? strtotime($r['ready_at']) : 0, 'by' => (string)$r['username'], 'ready' => $r['ready_at'] ? date('h:i A', strtotime($r['ready_at'])) : '', 'printed' => (bool)(int)$r['kprint'], 'given' => false, 'items' => []];
        $o[$i]['items'][] = ['line' => (int)$r['lid'], 'name' => $r['item_name'], 'qty' => (int)$r['qty'], 'pack' => false, 'spice' => $r['spice'] ? (int)$r['spice'] : 0];
    }
    return array_values($o);
}
