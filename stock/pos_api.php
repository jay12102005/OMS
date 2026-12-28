<?php
// Godown Admin: POS (?k=pos) and Use for godown (?k=use): live godown stock, save, the list under the page, one record to print again
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/godown_sale.php';
$me = require_login(['stock'], true);
session_release_read();
$pdo = db(); $act = (string)($_GET['action'] ?? ''); $kind = (string)($_GET['k'] ?? '');
try {
    if (!isset(GS_KINDS[$kind])) throw new RuntimeException(t('api.unknown'));
    if (!gs_ready()) throw new RuntimeException(t('gs.err_sql'));
    if ($act === 'stock') json_out(['ok' => true, 'items' => gs_items($pdo, $kind), 'combos' => [], 'gives' => []]);
    if ($act === 'list') json_out(['ok' => true, 'html' => gs_list_html($pdo, $kind, day_pick())]);
    if ($act === 'get') { $o = gs_fetch($pdo, $kind, ['all', '', ''], 1, max(1, (int)($_GET['id'] ?? 0)))[0] ?? null; if (!$o) throw new RuntimeException(t('gs.none')); json_out(['ok' => true, 'order' => $o]); }
    if ($act === 'place' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $in = json_input(); $rid = rid_clean($in['rid'] ?? ''); $what = json_encode([ev(), $kind, $in['payment'] ?? '', $in['items'] ?? [], $in['pack'] ?? []]);
        $id = rid_done('g' . $kind, $rid, $what);   // the answer of this same sale was lost: the one that was saved, never a second one
        if (!$id) { $id = gs_place($pdo, $me, $kind, $in); rid_save('g' . $kind, $rid, $what, $id); }
        json_out(['ok' => true, 'order' => gs_fetch($pdo, $kind, ['all', '', ''], 1, $id)[0]]);
    }
    json_out(['ok' => false, 'error' => t('api.unknown')], 400);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[OMS godown sale] ' . $e->getMessage()); json_out(['ok' => false, 'error' => t('api.server')], 500);
} catch (RuntimeException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    json_out(['ok' => false, 'error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[OMS godown sale] ' . $e->getMessage()); json_out(['ok' => false, 'error' => t('api.server')], 500);
}
