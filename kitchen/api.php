<?php
// Kitchen page: the coupons to make, "ready", "back", and which coupons this screen may print by itself (a coupon is printed automatically only once, also with two screens)
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/orders.php';
$me = require_login(['kitchen'], true);
session_release_read();
$pdo = db(); $sid = (int)$me['stall_id']; $a = (string)($_GET['action'] ?? '');
try {
    if (!kt_on($sid)) throw new RuntimeException(t('kt.off'));
    if ($a === 'list') {
        $prep = array_merge(kt_tickets($pdo, $sid, 1), dn_tickets($pdo, $sid, 1)); usort($prep, fn($x, $y) => $x['ts'] <=> $y['ts']);   // coupons + rounds of the tables, oldest first
        $tbs = null; if (dn_on($sid)) { $q = $pdo->prepare('SELECT id, name FROM dine_tables WHERE stall_id = ? AND is_active = 1 ORDER BY LENGTH(name), name'); $q->execute([$sid]); $tbs = array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name']], $q->fetchAll()); }   // a stall with an Order person: the page shows its tables
        json_out(['ok' => true, 'now' => time(), 'tables' => $tbs, 'prep' => $prep, 'ready' => ($_GET['tab'] ?? '') === 'ready' ? array_merge(dn_tickets($pdo, $sid, 2), kt_tickets($pdo, $sid, 2)) : []]);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify(); $in = json_input(); $id = (int)($in['id'] ?? 0); $one = ogrp_ready() ? '(o.id = ? OR o.group_id = ?)' : '(o.id = ? AND ? > 0)'; $w = "o.stall_id = ? AND o.created_at >= ? AND $one"; $par = [$sid, today_start(), $id, $id];
        if ($id < 0 && dn_ready()) {   // a round of a table (Order person)
            $r = [-$id, $sid];
            if ($a === 'ready') { $pdo->prepare('UPDATE dine_rounds SET state = 2, ready_at = NOW(), ready_by = ? WHERE id = ? AND stall_id = ? AND state = 1')->execute(array_merge([(int)$me['id']], $r)); json_out(['ok' => true]); }
            if ($a === 'back') {
                $q = $pdo->prepare('UPDATE dine_rounds r JOIN dine_bills b ON b.id = r.bill_id SET r.state = 1, r.ready_at = NULL, r.ready_by = NULL WHERE r.id = ? AND r.stall_id = ? AND r.state = 2 AND b.status = 1'); $q->execute($r);   // after Complete the food is given and the bill is with the cashier
                if (!$q->rowCount()) throw new RuntimeException(t('api.dn_done')); json_out(['ok' => true]);
            }
            if ($a === 'reject') { dn_reject($pdo, $me, $sid, -$id, max(0, (int)($in['line'] ?? 0))); json_out(['ok' => true]); }
            if ($a === 'claim') { $q = $pdo->prepare('UPDATE dine_rounds SET kprint = 1 WHERE id = ? AND stall_id = ? AND kprint = 0'); $q->execute($r); json_out(['ok' => true, 'mine' => $q->rowCount() > 0]); }
        }
        if ($a === 'ready') {
            $q = $pdo->prepare("UPDATE orders o SET o.kitchen = 2, o.ready_at = NOW(), o.ready_by = ? WHERE $w AND o.kitchen = 1"); $q->execute(array_merge([(int)$me['id']], $par));
            if ($q->rowCount()) $pdo->prepare('UPDATE stalls SET kitchen_tick = kitchen_tick + 1 WHERE id = ?')->execute([$sid]);
            json_out(['ok' => true]);   // pressed twice / by another screen: it is ready, nothing to say
        }
        if ($a === 'back') {   // pressed Ready by mistake: only while the Serving has given nothing of it
            $q = $pdo->prepare("UPDATE orders o SET o.kitchen = 1, o.ready_at = NULL, o.ready_by = NULL WHERE $w AND o.kitchen = 2 AND NOT EXISTS (SELECT 1 FROM order_items x WHERE x.order_id = o.id AND x.delivered_qty > 0" . kti_sql('x') . ')'); $q->execute($par);
            if (!$q->rowCount()) throw new RuntimeException(t('api.kt_given'));
            $pdo->prepare('UPDATE stalls SET kitchen_tick = kitchen_tick + 1 WHERE id = ?')->execute([$sid]);
            json_out(['ok' => true]);
        }
        if ($a === 'claim') { $q = $pdo->prepare("UPDATE orders o SET o.kprint = 1 WHERE $w AND o.kprint = 0"); $q->execute($par); json_out(['ok' => true, 'mine' => $q->rowCount() > 0]); }
    }
    json_out(['ok' => false, 'error' => t('api.unknown')], 400);
} catch (PDOException $e) {
    error_log('[OMS kitchen/api] ' . $e->getMessage()); json_out(['ok' => false, 'error' => t('api.server')], 500);
} catch (RuntimeException $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    error_log('[OMS kitchen/api] ' . $e->getMessage()); json_out(['ok' => false, 'error' => t('api.server')], 500);
}
