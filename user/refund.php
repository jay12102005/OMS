<?php
// Order taker: refund. Scan (or type) the order code of one of your orders of today, choose how many packets to refund, give the money back.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/cash.php';
require_once __DIR__ . '/../includes/orders.php';
require_once __DIR__ . '/../includes/refund.php';
require_once __DIR__ . '/../includes/refund_req.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['user']);
if (!user_refund_ok((int)$me['id'])) redirect('user/index.php');   // online-only order takers have no refund page
$pdo = db(); $today = business_date();
$code = trim((string)($_GET['code'] ?? $_POST['code'] ?? ''));
$rqOn = rfq_ready();   // request flow (needs upgrade_36.sql); without the tables the old direct refund stays
$myReq = [];
if ($rqOn) {
    $H = (int)DAY_ROLLOVER_HOUR;
    $q = $pdo->prepare("SELECT * FROM refund_requests WHERE user_id = ? AND created_at >= DATE_ADD(?, INTERVAL $H HOUR) ORDER BY id DESC LIMIT 100"); $q->execute([(int)$me['id'], $today]); $myReq = $q->fetchAll();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $nonce = (string)($_POST['nonce'] ?? '');
    $ok = in_array($nonce, $_SESSION['rf_nonce'] ?? [], true);
    $_SESSION['rf_nonce'] = array_values(array_diff($_SESSION['rf_nonce'] ?? [], [$nonce]));   // one-time key: a double click or refresh can not refund twice
    if (!$ok) flash(t('rf.err_dup'), 'error');
    else {
        $q = [];
        foreach ((array)($_POST['qty'] ?? []) as $id => $v) { $v = trim((string)$v); if ($v !== '' && preg_match('/^\d{1,4}$/', $v)) $q[(int)$id] = (int)$v; }
        try {
            if ($rqOn) { rfq_create($pdo, $me, $code, $q, !empty($_POST['stock_back'])); flash(t('rq.sent')); redirect('user/refund.php'); }
            $r = do_refund($pdo, $me, $code, $q, !empty($_POST['stock_back'])); flash(t('rf.done', ['amt' => money($r['total']), 'n' => $r['packets'], 'code' => $r['order']])); }
        catch (RuntimeException $e) { flash($e->getMessage(), 'error'); }
    }
    redirect('user/refund.php?code=' . urlencode($code));
}

$order = null; $refd = []; $wait = []; $lines = []; $open = false; $multi = false; $catOf = [];
if ($code !== '') {
    $order = refund_find_order($pdo, (int)$me['id'], $code);
    if (!$order) flash(t('rf.err_order'), 'error');
    elseif ($order['payment_method'] !== 'cash') { flash(t('rf.err_online'), 'error'); $order = null; }   // online orders are never refunded here
    else {
        $grp = refund_group_orders($pdo, $order); $lines = refund_group_lines($pdo, $grp); $open = refund_order_open($order);
        $catOf = []; foreach ($grp as $go) $catOf[(int)$go['id']] = (string)$go['category'];
        $order['order_code'] = $grp[0]['order_code']; $order['created_at'] = $grp[0]['created_at']; $order['refund_total'] = array_sum(array_map(fn($x) => (float)$x['refund_total'], $grp));   // a combined order shows as one
        $multi = count($grp) > 1;
        // a refunded item is taken out of the order: it is listed on its own, so the cashier sees that it is refunded (it used to vanish and only the delivered item was left on the page)
        $gin = implode(',', array_map(fn($x) => (int)$x['id'], $grp));
        $refd = $pdo->query('SELECT item_name, SUM(qty) qty, SUM(amount) amount, MAX(refunded_at) at FROM refunds WHERE order_id IN (' . $gin . ') GROUP BY order_id, item_id, item_name ORDER BY MIN(id)')->fetchAll();
        if ($rqOn) foreach ($pdo->query("SELECT i.order_item_id, SUM(i.qty) q FROM refund_request_items i JOIN refund_requests r ON r.id = i.request_id WHERE r.status = 'pending' AND r.order_id IN ($gin) GROUP BY i.order_item_id")->fetchAll() as $w) $wait[(int)$w['order_item_id']] = (int)$w['q'];   // asked for, the stall admin has not decided yet
    }
}
$nonce = bin2hex(random_bytes(8));
$_SESSION['rf_nonce'] = array_slice(array_merge($_SESSION['rf_nonce'] ?? [], [$nonce]), -20);
$hist = refunds_list($pdo, [(int)$me['stall_id']], $today, $today, (int)$me['id']);
$anyDelivered = false; foreach ($lines as $l) if ((int)$l['delivered_qty'] > 0) $anyDelivered = true;
// packets the Serving (seller) has already given to the customer can not be refunded any more
$locked = $lines ? refund_locked($pdo, array_column($lines, 'id')) : []; $allLocked = (bool)$lines; $someLocked = false;
foreach ($lines as $l) { $lk = min((int)$l['qty'], (int)($locked[(int)$l['id']] ?? 0)); if ($lk < (int)$l['qty']) $allLocked = false; if ($lk > 0) $someLocked = true; }

render_header(t('nav.refund'), 'refund');
?>
<div class="page-head">
  <h1 class="page-title"><?= e(t('nav.refund')) ?></h1>
  <form method="get" class="my-tools" autocomplete="off">
    <input type="search" name="code" id="rfCode" class="search" value="<?= e($code) ?>" placeholder="<?= e(t('rf.code_ph')) ?>" maxlength="6" data-upper autocapitalize="characters" spellcheck="false" aria-label="<?= e(t('rf.code_ph')) ?>">
    <button class="btn btn-outline"><?= e(t('rf.find')) ?></button>
    <button type="button" id="btnScan" class="btn btn-primary"><?= e(t('sales.scan')) ?></button>
  </form>
</div>
<p class="muted small"><?= e(t('rf.note')) ?></p>

<?php if ($order): ?>
<section class="card">
  <div class="order-card-head">
    <div><div class="oc-code mono big"><?= e($order['order_code']) ?></div><div class="muted small"><?= e(fmt_dt(strtotime($order['created_at']))) ?></div></div>
    <div class="oc-badges"><span class="badge <?= $order['payment_method'] === 'online' ? 'b-blue' : 'b-grey' ?>"><?= e(t('pay.' . $order['payment_method'])) ?></span>
      <?php if ((float)$order['refund_total'] > 0): ?><span class="badge b-amber"><?= e(t('rf.refunded_so_far', ['amt' => money($order['refund_total'])])) ?></span><?php endif; ?></div>
  </div>
  <?php if ($refd): ?>
  <table class="rtable" id="rfDone"><thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.qty')) ?></th><th class="num"><?= e(t('th.amount')) ?></th></tr></thead><tbody>
  <?php foreach ($refd as $r): ?><tr><td class="td-stack" data-label="<?= e(t('th.item')) ?>"><b><?= e($r['item_name']) ?></b> <span class="badge b-green">✔ <?= e(t('status.refunded')) ?></span><div class="muted small"><?= e(fmt_dt(strtotime($r['at']))) ?></div></td><td data-label="<?= e(t('th.qty')) ?>" class="num"><?= (int)$r['qty'] ?></td><td data-label="<?= e(t('th.amount')) ?>" class="num"><?= e(money($r['amount'])) ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>
  <?php if ($wait): ?><p class="alert alert-error"><b>⏳ <?= e(t('rq.err_pending')) ?></b></p><?php endif; ?>
  <?php if (!$open): ?><p class="alert alert-error"><?= e(t('rf.err_old')) ?></p>
  <?php elseif (!$lines): ?><p class="empty"><?= e(t('rf.all_refunded')) ?></p>
  <?php elseif ($allLocked): ?>
  <p class="alert alert-error"><b><?= e(t($refd ? 'rf.locked_rest' : 'rf.locked_all')) ?></b></p>
  <table class="rtable"><thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.ordered')) ?></th><th class="num"><?= e(t('th.delivered')) ?></th></tr></thead><tbody>
  <?php foreach ($lines as $l): ?><tr><td data-label="<?= e(t('th.item')) ?>"><b><?= e($l['item_name']) ?></b></td><td data-label="<?= e(t('th.ordered')) ?>" class="num"><?= (int)$l['qty'] ?></td><td data-label="<?= e(t('th.delivered')) ?>" class="num"><?= (int)$l['delivered_qty'] ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <?php else: ?>
  <?php if ($someLocked): ?><p class="alert alert-error"><b><?= e(t('rf.locked_some')) ?></b></p><?php endif; ?>
  <form method="post" id="rfForm" autocomplete="off">
    <?= csrf_field() ?><input type="hidden" name="code" value="<?= e($code) ?>"><input type="hidden" name="nonce" value="<?= e($nonce) ?>">
    <table class="rtable">
      <thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.price')) ?></th><th class="num"><?= e(t('th.ordered')) ?></th><th class="num"><?= e(t('th.delivered')) ?></th><th class="num"><?= e(t('rf.refund_qty')) ?></th><th class="num"><?= e(t('th.amount')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($lines as $l): $q = (int)$l['qty']; $d = (int)$l['delivered_qty']; $lk = min($q, (int)($locked[(int)$l['id']] ?? 0)); $mx = $q - $lk; $dd = max(0, $d - $lk); ?>
        <tr><td data-label="<?= e(t('th.item')) ?>"><b><?= e($l['item_name']) ?></b><?php if ($multi): ?> <span class="badge b-grey"><?= e(cat_name($catOf[(int)$l['order_id']] ?? '')) ?></span><?php endif; ?><?php if ((float)$l['pack_charge'] > 0): ?> <span class="badge b-amber">📦 +<?= e(money($l['pack_charge'])) ?></span><div class="muted small"><?= e(t('rf.pack_inc')) ?></div><?php endif; ?><?php if ($lk > 0): ?><div><span class="badge b-red">🔒 <?= e(t('rf.locked_line', ['n' => $lk])) ?></span></div><?php endif; ?><?php if (!empty($wait[(int)$l['id']])): ?><div><span class="badge b-amber">⏳ <?= e(t('rq.st_pending')) ?> · <?= $wait[(int)$l['id']] ?></span></div><?php endif; ?></td>
          <td data-label="<?= e(t('th.price')) ?>" class="num"><?= e(money($l['price'])) ?></td>
          <td data-label="<?= e(t('th.ordered')) ?>" class="num"><?= $q ?></td>
          <td data-label="<?= e(t('th.delivered')) ?>" class="num"><?= $d ?></td>
          <td data-label="<?= e(t('rf.refund_qty')) ?>" class="num"><input class="note-in" type="number" name="qty[<?= (int)$l['id'] ?>]" data-price="<?= e($l['price']) ?>" data-pack="<?= e($l['pack_charge']) ?>" data-qty="<?= $mx ?>" data-del="<?= $dd ?>" min="0" max="<?= $mx ?>" step="1" inputmode="numeric" placeholder="0"<?= $mx < 1 ? ' disabled' : '' ?>></td>
          <td data-label="<?= e(t('th.amount')) ?>" class="num"><span data-amt><?= e(money(0)) ?></span></td></tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr class="grand-row"><td colspan="5"><b><?= e(t('rf.refund_total')) ?></b></td><td class="num"><b id="rfTotal"><?= e(money(0)) ?></b></td></tr>
        <tr id="rfPackRow" hidden><td colspan="5" class="muted small">📦 <?= e(t('rf.pack_in_total')) ?></td><td class="num muted small" id="rfPack"><?= e(money(0)) ?></td></tr></tfoot>
    </table>
    <p id="rfWarn" class="alert alert-error" hidden><?= e(t('rf.warn_delivered')) ?></p>
    <?php if ($anyDelivered): ?><label class="chk"><input type="checkbox" name="stock_back" value="1" checked> <?= e(t('rf.stock_back')) ?></label><?php endif; ?>
    <div class="so-actions"><button class="btn btn-danger btn-lg" id="rfBtn"><?= e(t($rqOn ? 'rq.send' : 'rf.give')) ?></button></div>
  </form>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($rqOn): ?>
<section class="card" id="rqMine">
  <h2><?= e(t('rq.mine')) ?> <span class="muted small">· <?= e(fmt_date(strtotime($today))) ?></span></h2>
  <?php if (!$myReq): ?><p class="empty"><?= e(t('rq.none_mine')) ?></p><?php else: ?>
  <div class="st-wrap"><table class="rtable"><thead><tr><th><?= e(t('th.date')) ?></th><th><?= e(t('rf.order')) ?></th><th class="num"><?= e(t('th.qty')) ?></th><th class="num"><?= e(t('th.amount')) ?></th><th><?= e(t('rq.status')) ?></th></tr></thead><tbody>
  <?php foreach ($myReq as $r): ?><tr><td data-label="<?= e(t('th.date')) ?>"><?= e(fmt_dt(strtotime($r['created_at']), false)) ?></td><td data-label="<?= e(t('rf.order')) ?>" class="mono"><?= e($r['order_code']) ?></td>
    <td data-label="<?= e(t('th.qty')) ?>" class="num"><?= (int)$r['total_qty'] ?></td><td data-label="<?= e(t('th.amount')) ?>" class="num"><?= e(money($r['total_amount'])) ?></td>
    <td data-label="<?= e(t('rq.status')) ?>"><span class="badge <?= ['pending' => 'b-amber', 'accepted' => 'b-green', 'rejected' => 'b-red'][$r['status']] ?>"><?= e(t('rq.st_' . $r['status'])) ?></span></td></tr><?php endforeach; ?>
  </tbody></table></div><?php endif; ?>
</section>
<?php endif; ?>
<section class="card">
  <h2><?= e(t('rf.history')) ?> <span class="muted small">· <?= e(fmt_date(strtotime($today))) ?></span></h2>
  <?php render_refunds_table($hist, false, false); ?>
</section>

<div id="scanModal" class="modal" hidden>
  <div class="modal-box">
    <div class="modal-head"><h2><?= e(t('sales.scan_title')) ?></h2><button class="btn btn-ghost btn-sm" data-close><?= e(t('common.close')) ?></button></div>
    <div id="reader" class="reader"></div>
    <p id="scanMsg" class="muted small center"></p>
  </div>
</div>
<?php render_footer(['refund.js'], ['rq' => $rqOn], true); ?>
