<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/orders.php';
$me  = require_login(['seller'], true);
session_release_read();
$pdo = db();
$action = $_GET['action'] ?? '';

try {
    // Cheap change check (primary-key lookups only). The page asks this every 5 seconds and loads the list only when the token changed,
    // so 20+ sellers watching the screen do not run the heavy list query all the time.
    if ($action === 'ping') {
        $r = $pdo->prepare('SELECT (SELECT COALESCE(MAX(id), 0) FROM orders) a, (SELECT COALESCE(MAX(id), 0) FROM deliveries) b,
                                   (SELECT COUNT(*) FROM item_sellers WHERE seller_id = ?) c, (SELECT COALESCE(SUM(item_id), 0) FROM item_sellers WHERE seller_id = ?) d'
            . (menu_alloc_ready() ? ', (SELECT COUNT(*) FROM menu_item_sellers) e, (SELECT COALESCE(SUM(menu_id * 7919 + item_id * 13 + seller_id), 0) FROM menu_item_sellers) f' : ''));
        $r->execute([$me['id'], $me['id']]); $tok = implode('-', array_values($r->fetch()));
        if (kt_any()) { $k = $pdo->prepare('SELECT SUM(kitchen_tick) FROM stalls WHERE event_id = ?'); $k->execute([ev()]); $tok .= '-k' . (int)$k->fetchColumn(); }   // the kitchen made something ready
        json_out(['ok' => true, 'token' => $tok]);
    }

    // Orders list (loaded when the page opens, after an action, and when the ping token changes)
    if ($action === 'list') {
        $status = $_GET['status'] ?? 'open';
        $q = trim($_GET['q'] ?? '');
        // orders of ANY stall that contain items assigned to this seller
        $day = $status !== 'open' && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['day'] ?? '')) ? (string)$_GET['day'] : business_date();   // both lists show one business day: Pending = today, All orders = the picked day
        $where = seller_day_scope_sql($pdo, (int)$me['id'], $day, $status === 'open'); $params = [];
        if ($q !== '') { $where .= ' AND (LOWER(o.order_code) LIKE ? OR u.name LIKE ?' . (ogrp_ready() ? ' OR (o.group_id IS NOT NULL AND o.group_id IN (SELECT g.group_id FROM orders g WHERE LOWER(g.order_code) LIKE ?))' : '') . ')'; $params[] = '%' . strtolower($q) . '%'; $params[] = '%' . $q . '%'; if (ogrp_ready()) $params[] = '%' . strtolower($q) . '%'; }   // (the event filter is inside seller_scope_sql)
        if ($status !== 'open') { [$d1, $d2] = day_window($day); $where .= ' AND o.created_at >= ? AND o.created_at < ?'; $params[] = $d1; $params[] = $d2; }   // All orders: one day (today by default)
        else { $where .= ' AND o.created_at >= ?'; $params[] = today_start(); }   // Pending: only today's coupons (a new day starts new); an older one is found by its code or in All orders with its date
        if (serving_scan_only()) {   // only the counts, never the coupons: nothing can be delivered from a list
            $c = $pdo->prepare("SELECT COUNT(*) FROM orders o JOIN users u ON u.id = o.user_id WHERE $where"); $c->execute($params); $n = (int)$c->fetchColumn(); $out = ['ok' => true, 'orders' => [], 'total' => $n, 'count_only' => true];
            if ($status === 'open') $out['pend'] = seller_pending_items($pdo, (int)$me['id']);   // the Pending page: how many of every item, not how many coupons
            json_out($out);
        }
        $limit = max(20, min(500, (int)($_GET['limit'] ?? 100)));
        $c = $pdo->prepare("SELECT COUNT(*) FROM orders o JOIN users u ON u.id = o.user_id WHERE $where"); $c->execute($params);
        $total = (int)$c->fetchColumn();
        $orders = fetch_orders($pdo, $where, $params, 'o.created_at DESC, o.id DESC', $limit, (int)$me['id']);   // newest order always on top
        json_out(['ok' => true, 'orders' => $orders, 'total' => $total] + ($status === 'open' ? ['pend' => seller_pending_items($pdo, (int)$me['id'])] : []));
    }

    // One order (for QR scan / manual search) — exact, case-sensitive match
    if ($action === 'get') {
        $code = trim($_GET['code'] ?? '');
        if (!preg_match('/^[A-Za-z0-9]{6}$/', $code)) throw new RuntimeException(t('api.bad_id'));
        // exactly as scanned / typed first (so a scanned old code with small letters never opens another order); then the capital version; only orders of THIS event are looked at
        $cg = fn(string $c): array => ogrp_ready() ? [$c, $c, $me['id']] : [$c, $me['id']];   // the order of this code, or the part of its group that holds this seller's items
        $cw = ogrp_ready() ? order_code_group_sql() : 'o.order_code = ?';
        // a cart split by category has several parts under one code: the part that still has something to give comes first, a finished part only when nothing is left
        $find = fn(string $c): array => fetch_orders($pdo, $cw . ' AND ' . seller_scope_sql(true), $cg($c), 'o.id', 1, (int)$me['id']) ?: fetch_orders($pdo, $cw . ' AND ' . seller_scope_sql(), $cg($c), 'o.id', 1, (int)$me['id']);
        $o = $find($code);
        if (!$o && $code !== strtoupper($code)) $o = $find(strtoupper($code));
        if (!$o) {   // old order typed in capitals: a single case-insensitive match
            $all = fetch_orders($pdo, 'LOWER(CONVERT(o.order_code USING utf8mb4)) = LOWER(?) AND ' . seller_scope_sql(), [$code, $me['id']], 'o.id', 2, (int)$me['id']);
            if (count($all) === 1) $o = $all;
        }
        // this part is given, but another part of the same coupon with items of this counter waits and is suspected: say that, not "already delivered"
        if ($o && $o[0]['group'] > 0 && $o[0]['status'] === 'delivered' && suspect_on()) {
            $sq = $pdo->prepare('SELECT 1 FROM orders o WHERE o.group_id = ? AND ' . seller_scope_sql(true, true) . ' LIMIT 1'); $sq->execute([$o[0]['group'], $me['id']]);
            if ($sq->fetchColumn()) throw new RuntimeException(t('susp.seller_blocked', ['t' => suspect_limit_label()]));
        }
        if (!$o && suspect_on()) {   // a suspected coupon: the seller must not give the items (the cashier reverts it first)
            $sq = $pdo->prepare('SELECT 1 FROM orders o WHERE ' . order_code_group_sql() . ' AND ' . suspect_is_sql('o') . ' LIMIT 1'); $sq->execute([$code, $code]);
            if ($sq->fetchColumn()) throw new RuntimeException(t('susp.seller_blocked', ['t' => suspect_limit_label()]));
        }
        if (!$o) {   // fully refunded: its lines are gone, but the order itself is still there -> say so clearly
            $rq = $pdo->prepare('SELECT 1 FROM orders o WHERE ' . order_event_sql('o') . ' AND LOWER(CONVERT(o.order_code USING utf8mb4)) = LOWER(?) AND NOT EXISTS (SELECT 1 FROM order_items x WHERE x.order_id = o.id) LIMIT 1'); $rq->execute([$code]);
            if ($rq->fetchColumn()) throw new RuntimeException(t('sales.refunded_err'));
            throw new RuntimeException(t('api.not_found', ['code' => strtoupper($code)]));
        }
        json_out(['ok' => true, 'order' => $o[0]]);
    }

    // Item delivery (full or partial)
    if ($action === 'deliver' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $in = json_input();
        $itemId = (int)($in['item_id'] ?? 0); $qty = (int)($in['qty'] ?? 0);
        if ($itemId < 1 || $qty < 1) throw new RuntimeException(t('api.bad_qty'));

        $rid = rid_clean($in['rid'] ?? ''); $done = rid_done('deliver', $rid, $itemId . '|' . $qty);
        if ($done) json_out(['ok' => true, 'order' => fetch_orders($pdo, 'o.id = ?', [$done], 'o.id', 1, (int)$me['id'])[0]]);   // the answer of this same delivery was lost: it is not counted twice
        if (serving_scan_only() && ($in['src'] ?? '') !== 'scan') throw new RuntimeException(t('sales.scan_first'));   // a list that was still open when the switch was turned ON
        $rec = dlv_record_ready(); $how = (string)(is_string($in['how'] ?? null) ? $in['how'] : ''); $how = in_array($how, ['scan', 'code', 'list'], true) ? $how : (($in['src'] ?? '') === 'list' ? 'list' : null);   // how it was delivered: scanned / code typed / from the list
        for ($try = 0; ; $try++) {
            try {
                $pdo->beginTransaction();
                if (suspect_on()) { $sq = $pdo->prepare('SELECT 1 FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE oi.id = ? AND ' . suspect_is_sql('o')); $sq->execute([$itemId]); if ($sq->fetchColumn()) throw new RuntimeException(t('susp.seller_blocked', ['t' => suspect_limit_label()])); }
                // the item must be assigned to this seller (the order may come from any stall while Order interference is ON; from his own stall only when it is OFF)
                $st = $pdo->prepare('SELECT oi.id, oi.order_id, oi.item_id, oi.item_name, oi.qty, oi.delivered_qty, oo.created_at, oo.stall_id' . (kt_ready() ? ', oo.kitchen' : '') . (kti_ready() ? ', oi.kt_off' : '') . ' FROM (SELECT ? AS sid) p JOIN order_items oi ON oi.id = ? JOIN orders oo ON oo.id = oi.order_id
                                     WHERE ' . eff_seller_sql('oi.item_id', biz_day_sql('oo.created_at'), 'p.sid') . seller_stall_sql('oo.stall_id', 'p.sid') . ' FOR UPDATE');
                $st->execute([$me['id'], $itemId]);
                $row = $st->fetch();
                if (!$row) throw new RuntimeException(t('api.item_nf'));
                $pending = (int)$row['qty'] - (int)$row['delivered_qty'];
                if ($pending < 1) throw new RuntimeException(t('api.already'));
                if (empty($row['kt_off']) && kt_state($row) === 'prep') throw new RuntimeException(t('api.kt_prep'));   // the kitchen has not pressed "Order is ready" yet
                if ($qty > $pending) throw new RuntimeException(t('api.only_pending', ['n' => $pending]));

                // a coupon of an older day holds no stock: it may only take what today's coupons do not need
                if ($row['created_at'] < today_start()) stall_free_guard($pdo, (int)$me['stall_id'], (int)$row['item_id'], $qty, (string)$row['item_name']);
                // the sale reduces the stock of the SELLER'S stall
                $dec = $pdo->prepare('UPDATE stall_items SET stock = stock - ? WHERE item_id = ? AND stall_id = ? AND stock >= ?');
                $dec->execute([$qty, (int)$row['item_id'], (int)$me['stall_id'], $qty]);
                if ($dec->rowCount() !== 1) {
                    $l = $pdo->prepare('SELECT stock FROM stall_items WHERE item_id = ? AND stall_id = ?'); $l->execute([(int)$row['item_id'], (int)$me['stall_id']]);
                    throw new RuntimeException(t('api.seller_stock_low', ['n' => (int)$l->fetchColumn()]));
                }
                $pdo->prepare('UPDATE order_items SET delivered_qty = delivered_qty + ? WHERE id = ?')->execute([$qty, $itemId]);
                if ($rec) $pdo->prepare('INSERT INTO deliveries (order_item_id, qty, delivered_by, via, device) VALUES (?,?,?,?,?)')->execute([$itemId, $qty, $me['id'], $how, dlv_device($in['dev'] ?? '') ?: null]);
                else $pdo->prepare('INSERT INTO deliveries (order_item_id, qty, delivered_by) VALUES (?,?,?)')->execute([$itemId, $qty, $me['id']]);
                $pdo->commit();
                break;
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                if (in_array(($e->errorInfo[1] ?? 0), [1213, 1205], true) && $try < 2) { usleep(random_int(30000, 120000)); continue; }   // deadlock / lock wait: just retry
                throw $e;
            }
        }
        rid_save('deliver', $rid, $itemId . '|' . $qty, (int)$row['order_id']);

        json_out(['ok' => true, 'order' => fetch_orders($pdo, 'o.id = ?', [$row['order_id']], 'o.id', 1, (int)$me['id'])[0]]);
    }

    json_out(['ok' => false, 'error' => t('api.unknown')], 400);
} catch (PDOException $e) {   // a database error must never reach the screen
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[OMS sales/api] ' . $e->getMessage());
    json_out(['ok' => false, 'error' => t('api.server')], 500);
} catch (RuntimeException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    json_out(['ok' => false, 'error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[OMS sales/api] ' . $e->getMessage());
    json_out(['ok' => false, 'error' => t('api.server')], 500);
}
