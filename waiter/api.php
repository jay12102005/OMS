<?php
// Order person: tables, today's menu, one table, Add / remove / Complete / open again
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/orders.php';
$me = require_login(['waiter'], true);
session_release_read();
$pdo = db(); $sid = (int)$me['stall_id']; $a = (string)($_GET['action'] ?? '');
$row = function (array $b): array {   // a bill, ready for the page
    return ['id' => (int)$b['id'], 'tid' => (int)$b['table_id'], 'table' => (string)$b['table_name'], 'at' => $b['completed_at'] ? date('h:i A', strtotime($b['completed_at'])) : '', 'state' => (int)$b['status'] === 2 ? 'pay' : 'open', 'total' => $b['total'], 'qty' => $b['qty'], 'prep' => $b['prep'], 'rej' => $b['rej'],
        'lines' => array_map(fn($l) => ['id' => (int)$l['id'], 'name' => $l['item_name'], 'qty' => (int)$l['qty'], 'price' => (float)$l['price'], 'spice' => (int)$l['spice'], 'ready' => (int)$l['state'] === 2, 'rej' => !empty($l['rejected_at']), 'del' => empty($l['rejected_at']) && (int)$b['status'] === 1 && ((int)$l['state'] === 1 || $l['ready_by'] === null)], $b['lines'])];
};
$bill = function (int $tid) use ($pdo, $sid, $row): ?array { foreach (dn_bills($pdo, $sid, '1') as $b) if ((int)$b['table_id'] === $tid) return $row($b); return null; };   // the open bill of a table (a completed one waits at the cashier, its table is free)
try {
    if (!dn_on($sid)) throw new RuntimeException(t('dn.off'));
    if ($a === 'list') {
        $by = []; $pay = []; foreach (dn_bills($pdo, $sid) as $b) { if ((int)$b['status'] === 2) $pay[] = $row($b); else $by[(int)$b['table_id']] = $b; }
        $q = $pdo->prepare('SELECT id, name FROM dine_tables WHERE stall_id = ? AND is_active = 1 ORDER BY LENGTH(name), name'); $q->execute([$sid]); $o = [];
        foreach ($q->fetchAll() as $r) { $b = $by[(int)$r['id']] ?? null; $o[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'state' => $b ? 'open' : 'free', 'total' => $b['total'] ?? 0, 'qty' => $b['qty'] ?? 0, 'prep' => $b['prep'] ?? 0, 'rej' => $b['rej'] ?? 0, 'bill' => (int)($b['id'] ?? 0)]; }
        json_out(['ok' => true, 'tables' => $o, 'pay' => $pay]);
    }
    if ($a === 'menu') {
        $o = []; foreach (dn_items($pdo, $sid) as $r) $o[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'cat' => cat_name((string)$r['category']), 'price' => (float)$r['price'], 'stock' => max(0, (int)$r['stock']), 'stopped' => (int)$r['stopped'], 'spicy' => dn_spicy((string)$r['category'])] + (isset($r['prices']) ? ['prices' => $r['prices']] : []);
        json_out(['ok' => true, 'items' => $o]);
    }
    if ($a === 'table') json_out(['ok' => true, 'bill' => $bill((int)($_GET['id'] ?? 0))]);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify(); $in = json_input(); $tid = (int)($in['table'] ?? 0);
        if ($a === 'add') dn_add($pdo, $me, $sid, $tid, rid_clean($in['rid'] ?? ''), (array)($in['items'] ?? []), (int)($in['bill'] ?? 0));
        elseif ($a === 'remove') dn_remove($pdo, $sid, (int)($in['line'] ?? 0));
        elseif ($a === 'complete') dn_complete($pdo, $sid, (int)($in['bill'] ?? 0), (float)($in['total'] ?? 0));
        elseif ($a === 'free') dn_free($pdo, $sid, (int)($in['bill'] ?? 0));
        elseif ($a === 'reopen') dn_reopen($pdo, $sid, $tid, (int)($in['bill'] ?? 0));
        else json_out(['ok' => false, 'error' => t('api.unknown')], 400);
        json_out(['ok' => true, 'bill' => $bill($tid)]);
    }
    json_out(['ok' => false, 'error' => t('api.unknown')], 400);
} catch (PDOException $e) {
    error_log('[OMS waiter/api] ' . $e->getMessage()); json_out(['ok' => false, 'error' => t('api.server')], 500);
} catch (RuntimeException $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    error_log('[OMS waiter/api] ' . $e->getMessage()); json_out(['ok' => false, 'error' => t('api.server')], 500);
}
