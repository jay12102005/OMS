<?php
// Stall admin: Self order. Pick a date, sell the items of that date's menu from that date's stock (Settings > Other setting, only ticked stalls).
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/self_order.php';
$me = require_login(['stall_admin']);
$stall = stall_ctx($me, true); $sid = (int)$stall['id']; $pdo = db();
if (!so_ok($sid)) { flash(t('selfo.off'), 'error'); redirect('stall/stock.php'); }
$today = business_date(); $day = so_date($_GET['date'] ?? '') ?: $today;
$cats = so_cats($sid); $items = so_items($pdo, $sid, $cats, $day); $book = book_sale_on();
render_header(t('nav.self_order'), 'selforder');
render_stall_bar($me, $stall, 'selforder');
echo so_tabs('sell', $day);
?>
<form method="get" class="card filters">
  <label class="field"><span><?= e(t('selfo.date')) ?></span><input type="date" name="date" value="<?= e($day) ?>" max="<?= e($today) ?>" onchange="if (this.value) this.form.submit()"></label>
  <?php if ($day !== $today): ?><div class="field-actions"><a class="btn btn-outline" href="<?= e(url('stall/self_order.php')) ?>"><?= e(t('day.today')) ?></a></div><?php endif; ?>
  <noscript><div class="field-actions"><button class="btn btn-primary"><?= e(t('common.apply')) ?></button></div></noscript>
</form>
<?php if ($day !== $today): ?><div class="alert alert-error">📅 <?= e(t('selfo.old_note', ['date' => fmt_date(strtotime($day))])) ?></div><?php endif; ?>
<div class="shop">
  <div class="shop-main">
    <div class="page-head">
      <h1 class="page-title"><?= e(t('nav.self_order')) ?> <span class="muted small">· <?= e(fmt_date(strtotime($day))) ?></span></h1>
      <input type="search" id="search" class="search" placeholder="<?= e(t('shop.search_ph')) ?>" aria-label="<?= e(t('shop.search_ph')) ?>">
    </div>
    <?php if (!$items): ?><p class="empty card"><?= e(t(!$cats ? 'cat.user_blocked' : (array_sum(array_map('today_menu_id', $cats)) === 0 ? 'selfo.no_menu' : 'selfo.no_items'))) ?></p><?php endif; ?>
    <div id="itemList" class="item-grid"></div>
  </div>
  <aside class="shop-side">
    <section class="card summary" id="summary">
      <h2 class="sum-title"><?= e(t('sum.title')) ?></h2>
      <div class="sum-controls">
        <fieldset class="pay"><legend class="sr-only"><?= e(t('sum.payment')) ?></legend>
          <?php foreach (['cash', 'online'] as $k => $pt): ?><label class="pay-opt"><input type="radio" name="payment" value="<?= $pt ?>" <?= $k === 0 ? 'checked' : '' ?>><span><?= e(t('pay.' . $pt)) ?></span></label><?php endforeach; ?>
        </fieldset>
        <div class="summary-actions">
          <button id="btnPlace" class="btn btn-primary btn-lg" disabled><?= e(t('sum.place')) ?></button>
          <button id="btnPrint" class="btn btn-outline btn-lg" disabled><?= e(t('sum.print')) ?></button>
        </div>
      </div>
      <div id="placedBox" class="alert alert-success" hidden></div>
      <div class="sum-id" hidden><div id="orderCode"></div><div id="qrBox"></div></div>
      <div id="cartLines" class="cart-lines"></div>
      <dl class="totals">
        <div><dt><?= e(t('sum.total_qty')) ?></dt><dd id="tQty">0</dd></div>
        <div <?= wt_on() ? '' : 'hidden' ?>><dt><?= e(t('sum.total_weight')) ?></dt><dd id="tWeight">0 g</dd></div>
        <div class="grand"><dt><?= e(t('sum.total_amount')) ?></dt><dd id="tAmount"><?= e(money(0)) ?></dd></div>
      </dl>
      <div id="giveBox" class="cp-cards give-box" hidden></div>
    </section>
  </aside>
</div>
<section class="card">
  <h2><?= e(t('selfo.list')) ?> <span class="muted small">· <?= e(fmt_date(strtotime($day))) ?></span></h2>
  <div id="soList"><?= so_list_html($pdo, $sid, $day) ?></div>
  <p class="muted small"><?= e(t('selfo.note')) ?></p>
</section>
<script>
document.addEventListener('oms:placed', function () { OMS.get(PAGE.api + '?action=list' + PAGE.qs).then(function (r) { document.getElementById('soList').innerHTML = r.html; }).catch(function () {}); });
</script>
<?php render_footer(['user.js'], ['items' => $items, 'api' => url('stall/self_api.php'), 'qs' => '&date=' . $day, 'skey' => '_self_' . $sid . '_' . $day, 'low' => LOW_STOCK, 'book' => $book, 'gives' => give_items($pdo, $sid, $cats),
    'catn' => count($cats) > 1 ? array_combine($cats, array_map(fn($c) => cat_icon($c) . ' ' . cat_name($c), $cats)) : (object)[], 'combos' => so_combos($cats, $day), 'left' => combo_left_mode(),
    'coupons' => $book ? array_map(fn($id, $n) => ['id' => $id, 'name' => $n], array_keys(free_coupons(true)), free_coupons(true)) : []]); ?>
