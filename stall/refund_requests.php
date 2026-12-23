<?php
// Stall Admin: refund requests sent by the Coupon Cashiers. Accept = the refund is given now, Reject = nothing changes.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/refund_req.php';
$me = require_login(['stall_admin']);
$pdo = db();
if (isset($_GET['poll'])) { json_out(['n' => rfq_pending_count($me)]); }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try { flash(rfq_decide($pdo, $me, (int)($_POST['id'] ?? 0), ($_POST['do'] ?? '') === 'accept')); }
    catch (RuntimeException $e) { flash($e->getMessage(), 'error'); }
    redirect('stall/refund_requests.php');
}
$ready = rfq_ready();
$pend = $ready ? rfq_list($pdo, $me, true) : []; $done = $ready ? rfq_list($pdo, $me, false) : [];
$multi = false;
render_header(t('rq.title'), 'rfreq');
?>
<div class="page-head"><h1 class="page-title"><?= e(t('rq.title')) ?></h1></div>
<?php if (!$ready): ?><p class="alert alert-error"><?= e(t('rq.no_table')) ?></p><?php endif; ?>
<section class="card">
  <h2><?= e(t('rq.pending')) ?> <span class="badge b-amber"><?= count($pend) ?></span></h2>
  <?php if (!$pend): ?><p class="empty"><?= e(t('rq.none_pending')) ?></p><?php endif; ?>
  <div class="rq-list">
  <?php foreach ($pend as $r): ?>
    <div class="rq-card">
      <div class="rq-top"><div><div class="mono big"><?= e($r['order_code']) ?></div>
        <div class="muted small"><?= e($r['username']) ?> · <?= e(fmt_dt(strtotime($r['created_at']))) ?><?= $multi ? ' · ' . e($r['stall_name']) : '' ?></div></div>
        <div class="rq-sum"><b><?= e(money($r['total_amount'])) ?></b><div class="muted small"><?= e(t('th.qty')) ?>: <?= (int)$r['total_qty'] ?></div></div></div>
      <ul class="rq-items"><?php foreach ($r['items'] as $i): ?><li><?= e($i['item_name']) ?> × <?= (int)$i['qty'] ?> <span class="muted">· <?= e(money($i['amount'])) ?></span></li><?php endforeach; ?></ul>
      <form method="post" class="rq-act" data-amt="<?= e(money($r['total_amount'])) ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
        <button name="do" value="accept" class="btn btn-primary"><?= e(t('rq.accept')) ?></button>
        <button name="do" value="reject" class="btn btn-danger"><?= e(t('rq.reject')) ?></button></form>
    </div>
  <?php endforeach; ?>
  </div>
</section>
<section class="card">
  <h2><?= e(t('rq.decided')) ?></h2>
  <?php if (!$done): ?><p class="empty"><?= e(t('rq.none_decided')) ?></p><?php else: ?>
  <div class="st-wrap"><table class="rtable"><thead><tr><th><?= e(t('th.date')) ?></th><th><?= e(t('rf.order')) ?></th><th><?= e(t('th.username')) ?></th><th class="num"><?= e(t('th.qty')) ?></th><th class="num"><?= e(t('th.amount')) ?></th><th><?= e(t('rq.status')) ?></th></tr></thead><tbody>
  <?php foreach ($done as $r): ?><tr><td data-label="<?= e(t('th.date')) ?>"><?= e(fmt_dt(strtotime($r['decided_at'] ?: $r['created_at']), false)) ?></td><td data-label="<?= e(t('rf.order')) ?>" class="mono"><?= e($r['order_code']) ?></td>
    <td data-label="<?= e(t('th.username')) ?>"><?= e($r['username']) ?></td><td data-label="<?= e(t('th.qty')) ?>" class="num"><?= (int)$r['total_qty'] ?></td><td data-label="<?= e(t('th.amount')) ?>" class="num"><?= e(money($r['total_amount'])) ?></td>
    <td data-label="<?= e(t('rq.status')) ?>"><span class="badge <?= $r['status'] === 'accepted' ? 'b-green' : 'b-red' ?>"><?= e(t('rq.st_' . $r['status'])) ?></span></td></tr><?php endforeach; ?>
  </tbody></table></div><?php endif; ?>
</section>
<?php render_footer(['refund_req.js']); ?>
