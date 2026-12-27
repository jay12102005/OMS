<?php
// Coupon Cashier of a stall with an Order person: no menu, the completed tables come here for payment + print
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/orders.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['user']); $sid = (int)$me['stall_id']; $pdo = db();
$q = $pdo->prepare('SELECT pay_perm FROM users WHERE id = ?'); $q->execute([$me['id']]); $perm = (string)$q->fetchColumn(); $pays = $perm === 'cash' ? ['cash'] : ($perm === 'online' ? ['online'] : ['cash', 'online']);
if (isset($_GET['api'])) {
    session_release_read();
    try {
        if (!dn_ready()) throw new RuntimeException(t('api.unknown'));
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            csrf_verify(); $in = json_input(); $pay = (string)($in['payment'] ?? ''); if (!in_array($pay, $pays, true)) throw new RuntimeException(t('api.pick_payment'));
            json_out(['ok' => true, 'order' => dn_receipt($pdo, dn_pay($pdo, $me, $sid, (int)($in['bill'] ?? 0), $pay, (float)($in['total'] ?? 0)))]);
        }
        $o = []; foreach (dn_bills($pdo, $sid, '2') as $b) $o[] = ['id' => (int)$b['id'], 'table' => $b['table_name'], 'by' => (string)$b['by_name'], 'at' => date('h:i A', strtotime($b['completed_at'])), 'label' => fmt_dt(strtotime($b['completed_at'])), 'total' => $b['total'], 'qty' => $b['qty'], 'items' => array_map(fn($l) => ['name' => $l['name'], 'qty' => $l['qty'], 'price' => $l['price'], 'weight' => $l['weight']], dn_sum($b['lines']))];
        json_out(['ok' => true, 'bills' => $o]);
    } catch (PDOException $e) { error_log('[OMS user/bills] ' . $e->getMessage()); json_out(['ok' => false, 'error' => t('api.server')], 500);
    } catch (RuntimeException $e) { json_out(['ok' => false, 'error' => $e->getMessage()], 400);
    } catch (Throwable $e) { error_log('[OMS user/bills] ' . $e->getMessage()); json_out(['ok' => false, 'error' => t('api.server')], 500); }
}
if (!dn_active($sid) && !dn_unpaid($sid)) redirect('user/index.php');
$q = $pdo->prepare('SELECT name FROM stalls WHERE id = ?'); $q->execute([$sid]); $stall = (string)$q->fetchColumn();
render_header(t('dn.bills'), 'bills');
?>
<div class="page-head"><h1 class="page-title">🧾 <?= e(t('dn.bills')) ?></h1><span class="live"><i></i> <?= e(t('sales.live')) ?> · <span id="blUpd">—</span></span></div>
<div id="blList" class="kt-list"><p class="empty card"><?= e(t('js.loading')) ?></p></div>
<?php render_footer(['bills.js'], ['api' => url('user/bills.php?api=1'), 'pays' => $pays, 'stall' => $stall, 'user' => $me['username']]); ?>
