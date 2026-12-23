<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/orders.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['user']);

$day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['day'] ?? '')) ? (string)$_GET['day'] : business_date();   // one day only (today by default)
[$d1, $d2] = day_window($day);
$orders = fetch_orders(db(), 'o.user_id = ? AND o.created_at >= ? AND o.created_at < ?', [$me['id'], $d1, $d2], 'o.created_at DESC', 300);
$grpCodes = [];   // combined order: group => codes of all its parts (a search for any code shows every part)
foreach ($orders as $o) if ($o['group'] > 0) $grpCodes[$o['group']][] = $o['code'];
$statusBadge = ['pending' => 'b-amber', 'partial' => 'b-blue', 'delivered' => 'b-green', 'refunded' => 'b-grey'];

render_header(t('myo.title'), 'my');
?>
<?php   // coupons (a coupon split by category counts once) and money of THIS DAY for this cashier - counted in the database, not from the 300 cards shown below. total_amount is already after refunds.
$myTotal = count($orders); $dayAmt = 0.0;
try { $cq = db()->prepare('SELECT COUNT(DISTINCT COALESCE(CONCAT(\'g\', o.group_id), CONCAT(\'o\', o.id))), COALESCE(SUM(o.total_amount), 0) FROM orders o WHERE o.user_id = ? AND o.created_at >= ? AND o.created_at < ? AND ' . order_event_sql('o')); $cq->execute([$me['id'], $d1, $d2]); [$myTotal, $dayAmt] = $cq->fetch(PDO::FETCH_NUM); $myTotal = (int)$myTotal; $dayAmt = (float)$dayAmt; }
catch (Throwable $e) { foreach ($orders as $o0) $dayAmt += (float)$o0['total_amount']; } ?>
<div class="page-head">
  <h1 class="page-title"><?= e(t('myo.title')) ?></h1>
<p class="muted my-total" style="margin:.1rem 0 .6rem"><?= e(t('myo.total')) ?>: <b><?= (int)$myTotal ?></b> · <?= e(t('myo.day_amt')) ?>: <b><?= e(money($dayAmt)) ?></b></p>
  <form method="get" class="day-bar"><label><?= e(t('day.label')) ?> <input type="date" name="day" value="<?= e($day) ?>" max="<?= e(business_date()) ?>" onchange="this.form.submit()"></label><?php if ($day !== business_date()): ?><a class="btn btn-sm" href="<?= e(url('user/orders.php')) ?>"><?= e(t('day.today')) ?></a><?php endif; ?><noscript><button class="btn btn-sm"><?= e(t('common.apply')) ?></button></noscript></form>
  <div class="my-tools">
    <input type="search" id="mySearch" class="search" placeholder="<?= e(t('myo.search_ph')) ?>" aria-label="<?= e(t('myo.search_ph')) ?>" autocomplete="off" data-upper autocapitalize="characters" spellcheck="false">
    <button type="button" id="btnScan" class="btn btn-primary"><?= e(t('sales.scan')) ?></button>
  </div>
</div>
<p id="myNone" class="empty card" hidden><?= e(t('js.my_none')) ?></p>
<?php if (!$orders): ?>
  <p class="empty card"><?= e(t($day === business_date() ? 'myo.empty' : 'day.none')) ?> <?php if ($day === business_date()): ?><a href="<?= e(url('user/index.php')) ?>"><?= e(t('myo.first')) ?></a>.<?php endif; ?></p>
<?php endif; ?>
<div class="order-list">
<?php foreach ($orders as $k => $o): $bc = $statusBadge[$o['status']]; ?>
  <section class="card order-card" data-code="<?= e(strtolower($o['group'] > 0 ? implode(' ', $grpCodes[$o['group']]) : $o['code'])) ?>">
    <div class="order-card-head">
      <div>
        <div class="oc-code mono big"><?= e($o['code']) ?></div>
        <div class="muted small"><?= e($o['created_label']) ?></div>
        <?php if ($o['group'] > 0 && count($grpCodes[$o['group']]) > 1): ?><div class="muted small">🔗 <?= e(t('myo.group')) ?> <span class="mono"><?= e(implode(', ', array_diff($grpCodes[$o['group']], [$o['code']]))) ?></span></div><?php endif; ?>
      </div>
      <div class="oc-badges">
        <span class="badge <?= $o['payment'] === 'online' ? 'b-blue' : 'b-grey' ?>"><?= e(t('pay.' . $o['payment'])) ?></span>
        <?php if (seller_role_on() || $o['status'] === 'refunded'): ?><span class="badge <?= $bc ?>"><?= e(t($o['status'] === 'partial' ? 'status.partial_long' : 'status.' . $o['status'])) ?></span><?php endif; ?>
      </div>
      <?php if ($o['refunded'] > 0): ?><div class="badge b-refund"><?= e(t('rf.refunded_so_far', ['amt' => money($o['refunded'])])) ?></div><?php endif; ?>
      <div class="qr-sm" data-qr="<?= e($o['code']) ?>"></div>
    </div>
    <table class="rtable">
      <thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.price')) ?></th><th class="num"><?= e(t('th.qty')) ?></th><?php if (seller_role_on()): ?><th class="num"><?= e(t('th.delivered')) ?></th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($o['items'] as $it): ?>
        <tr><td data-label="<?= e(t('th.item')) ?>"><?= e($it['name']) ?><?php if (wt_on()): ?> <span class="muted small">· <?= e(weight_fmt($it['weight'])) ?></span><?php endif; ?><?php if ($it['pack'] > 0): ?> <span class="badge b-amber">📦 +<?= e(money($it['pack'])) ?></span><?php endif; ?></td>
            <td data-label="<?= e(t('th.price')) ?>" class="num"><?= e(money($it['price'])) ?></td>
            <td data-label="<?= e(t('th.qty')) ?>" class="num"><?= $it['qty'] ?></td>
            <?php if (seller_role_on()): ?><td data-label="<?= e(t('th.delivered')) ?>" class="num"><?= $it['delivered'] ?> / <?= $it['qty'] ?></td><?php endif; ?></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <div class="order-card-foot">
      <span><?= $o['total_qty'] ?> <?= e(t('th.qty')) ?><?= wt_on() ? ' · ' . e(weight_fmt($o['total_weight'])) : '' ?> · <b><?= e(money($o['total_amount'])) ?></b></span>
      <button class="btn btn-outline btn-sm" data-print="<?= $k ?>"><?= e(t('sum.print')) ?></button>
    </div>
  </section>
<?php endforeach; ?>
</div>
<!-- QR scanner -->
<div id="scanModal" class="modal" hidden>
  <div class="modal-box">
    <div class="modal-head"><h2><?= e(t('sales.scan_title')) ?></h2><button class="btn btn-ghost btn-sm" data-close><?= e(t('common.close')) ?></button></div>
    <div id="reader" class="reader"></div>
    <p id="scanMsg" class="muted small center"></p>
  </div>
</div>
<?php render_footer(['myorders.js'], ['orders' => $orders], true); ?>
