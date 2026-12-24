<?php
// Self order page of the stall admin: live stock of the picked date, save an order, the list of the date
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/self_order.php';
$me = require_login(['stall_admin'], true);
session_release_read();
$pdo = db(); $sid = (int)$me['stall_id']; $act = (string)($_GET['action'] ?? '');
try {
    if (!so_ok($sid)) throw new RuntimeException(t('selfo.off'));
    menu_ctx_stall($sid);
    $day = so_date($_GET['date'] ?? ''); if ($day === '') throw new RuntimeException(t('selfo.err_date'));
    $cats = so_cats($sid);
    if ($act === 'stock') json_out(['ok' => true, 'items' => so_items($pdo, $sid, $cats, $day), 'combos' => so_combos($cats, $day), 'gives' => give_items($pdo, $sid, $cats)]);
    if ($act === 'list') json_out(['ok' => true, 'html' => so_list_html($pdo, $sid, $day)]);
    if ($act === 'place' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $in = json_input(); $rid = rid_clean($in['rid'] ?? ''); $what = json_encode([$sid, $day, $in['payment'] ?? '', $in['items'] ?? [], $in['combos'] ?? [], $in['give'] ?? [], $in['pack'] ?? []]);
        $oid = rid_done('self', $rid, $what);   // the answer of this same order was lost: the order that was made, never a second one
        if (!$oid) { $oid = so_place($pdo, $me, $sid, $cats, $day, $in); rid_save('self', $rid, $what, $oid); }
        json_out(['ok' => true, 'order' => so_receipt($pdo, $oid)]);
    }
    json_out(['ok' => false, 'error' => t('api.unknown')], 400);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[OMS self order] ' . $e->getMessage()); json_out(['ok' => false, 'error' => t('api.server')], 500);
} catch (RuntimeException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    json_out(['ok' => false, 'error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[OMS self order] ' . $e->getMessage()); json_out(['ok' => false, 'error' => t('api.server')], 500);
}
