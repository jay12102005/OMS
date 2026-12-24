<?php
// Stall admin: My Orders of the Self order page - his own self orders of one day, print again, search / scan, refund.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/self_order.php';
$me = require_login(['stall_admin']);
$stall = stall_ctx($me, true); $sid = (int)$stall['id'];
if (!so_ok($sid)) { flash(t('selfo.off'), 'error'); redirect('stall/stock.php'); }
$today = business_date(); $day = so_date($_GET['day'] ?? '') ?: $today;
$orders = so_my_orders(db(), $me, $sid, $day);
render_header(t('myo.title'), 'selforder');
render_stall_bar($me, $stall, 'selforder');
echo so_tabs('orders', $day);
?>
<div class="page-head">
  <h1 class="page-title"><?= e(t('myo.title')) ?></h1>
  <p class="muted my-total" style="margin:.1rem 0 .6rem"><?= e(t('myo.total')) ?>: <b><?= count($orders) ?></b> · <?= e(t('myo.day_amt')) ?>: <b><?= e(money(array_sum(array_column($orders, 'total_amount')))) ?></b></p>
  <form method="get" class="day-bar"><label><?= e(t('day.label')) ?> <input type="date" name="day" value="<?= e($day) ?>" max="<?= e($today) ?>" onchange="this.form.submit()"></label><?php if ($day !== $today): ?><a class="btn btn-sm" href="<?= e(url('stall/self_orders.php')) ?>"><?= e(t('day.today')) ?></a><?php endif; ?><noscript><button class="btn btn-sm"><?= e(t('common.apply')) ?></button></noscript></form>
  <div class="my-tools">
    <input type="search" id="mySearch" class="search" placeholder="<?= e(t('myo.search_ph')) ?>" aria-label="<?= e(t('myo.search_ph')) ?>" autocomplete="off" data-upper autocapitalize="characters" spellcheck="false">
    <button type="button" id="btnScan" class="btn btn-primary"><?= e(t('sales.scan')) ?></button>
  </div>
</div>
<p id="myNone" class="empty card" hidden><?= e(t('js.my_none')) ?></p>
<?php if (!$orders): ?><p class="empty card"><?= e(t('selfo.none')) ?></p><?php endif; ?>
<div class="order-list">
<?php foreach ($orders as $k => $o): ?>
  <section class="card order-card" data-code="<?= e(strtolower($o['code'])) ?>">
    <div class="order-card-head">
      <div><div class="oc-code mono big"><?= e($o['code']) ?></div><div class="muted small"><?= e($o['created_label']) ?></div></div>
      <div class="oc-badges"><span class="badge <?= $o['payment'] === 'online' ? 'b-blue' : 'b-grey' ?>"><?= e(t('pay.' . $o['payment'])) ?></span>
        <?php if (!$o['items']): ?><span class="badge b-grey"><?= e(t('status.refunded')) ?></span><?php endif; ?></div>
      <?php if ($o['refunded'] > 0): ?><div class="badge b-refund"><?= e(t('rf.refunded_so_far', ['amt' => money($o['refunded'])])) ?></div><?php endif; ?>
      <div class="qr-sm" data-qr="<?= e($o['code']) ?>"></div>
    </div>
    <?php if ($o['items']): ?>
    <table class="rtable">
      <thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.price')) ?></th><th class="num"><?= e(t('th.qty')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($o['items'] as $it): ?>
        <tr><td data-label="<?= e(t('th.item')) ?>"><?= e($it['name']) ?><?php if (wt_on()): ?> <span class="muted small">· <?= e(weight_fmt($it['weight'])) ?></span><?php endif; ?><?php if ($it['pack'] > 0): ?> <span class="badge b-amber">📦 +<?= e(money($it['pack'])) ?></span><?php endif; ?></td>
          <td data-label="<?= e(t('th.price')) ?>" class="num"><?= e(money($it['price'])) ?></td><td data-label="<?= e(t('th.qty')) ?>" class="num"><?= $it['qty'] ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
    <div class="order-card-foot">
      <span><?= $o['total_qty'] ?> <?= e(t('th.qty')) ?><?= wt_on() ? ' · ' . e(weight_fmt($o['total_weight'])) : '' ?> · <b><?= e(money($o['total_amount'])) ?></b></span>
      <?php if ($o['items']): ?><span><?php if ($o['payment'] === 'cash'): ?><a class="btn btn-outline btn-sm" href="<?= e(url('stall/self_refund.php?code=' . urlencode($o['code']))) ?>"><?= e(t('nav.refund')) ?></a> <?php endif; ?><button class="btn btn-outline btn-sm" data-print="<?= $k ?>"><?= e(t('sum.print')) ?></button></span><?php endif; ?>
    </div>
  </section>
<?php endforeach; ?>
</div>
<div id="scanModal" class="modal" hidden>
  <div class="modal-box">
    <div class="modal-head"><h2><?= e(t('sales.scan_title')) ?></h2><button class="btn btn-ghost btn-sm" data-close><?= e(t('common.close')) ?></button></div>
    <div id="reader" class="reader"></div>
    <p id="scanMsg" class="muted small center"></p>
  </div>
</div>
<?php render_footer(['myorders.js'], ['orders' => $orders], true); ?>
