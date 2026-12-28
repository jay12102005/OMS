<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_login(['user']);

$me = current_user();
$pdo = db();
$myCat = user_category((int)$me['id']);
stall_rows_ensure((int)$me['stall_id']);   // a new stall: its items get their stock rows
if (user_is_barcode((int)$me['id'], (int)$me['stall_id'])) { require __DIR__ . '/barcode_page.php'; exit; }   // Barcode system: scan the items, take the money, hand over
if (dn_active((int)$me['stall_id'])) redirect('user/bills.php');   // the stall has an Order person: he takes the orders, the cashier only the money
$myCats = user_cats_usable((int)$me['id'], (int)$me['stall_id']);   // a cashier can work with several Scan & Delivery categories of his stall: one cart, items of all of them
$catBlocked = !$myCats;
if ($myCats) $myCat = $myCats[0];
$rowsAll = [];
foreach ($myCats as $mc) { $q = $pdo->prepare(stall_sale_items_sql(sale_items_order(), $mc, true)); $q->execute([(int)$me['stall_id']]); foreach ($q->fetchAll() as $r) $rowsAll[] = $r; }
$q = null;   // category taken away from the stall, or switched OFF for it (Stalls page): no ordering   // the super admin took this category away from the user's stall
$items = $catBlocked ? [] : mp_rows($rowsAll, (int)$me['stall_id']);
$q = $pdo->prepare('SELECT pay_perm FROM users WHERE id = ?'); $q->execute([$me['id']]); $perm = (string)$q->fetchColumn();
$payTypes = $perm === 'cash' ? ['cash'] : ($perm === 'online' ? ['online'] : ['cash', 'online']);
foreach ($items as &$i) { $i['id'] = (int)$i['id']; $i['price'] = (float)$i['price']; $i['weight'] = (float)$i['weight']; $i['stock'] = (int)$i['stock']; $i['stall_stock'] = (int)($i['stall_stock'] ?? $i['stock']); $i['unsold'] = (int)($i['unsold'] ?? 0); $i['stopped'] = (int)$i['stopped']; $i['pack_charge'] = (float)$i['pack_charge']; $i['discount_pct'] = (float)($i['discount_pct'] ?? 0); $i['counters'] = $i['counters'] === null ? [] : array_map('intval', explode(',', $i['counters'])); unset($i['mpos']); }
unset($i);

$bookSale = book_sale_on() && !$catBlocked;   // Book stall: discounts, combos, free coupons
$combos = []; if ($bookSale) foreach ($myCats as $mc) foreach (today_combos($mc) as $cb) $combos[] = $cb;
render_header(t('nav.place_order'), 'order');
?>
<div class="shop">
  <div class="shop-main">
    <div class="page-head">
      <h1 class="page-title"><?= e(t('shop.title')) ?></h1>
      <input type="search" id="search" class="search" placeholder="<?= e(t('shop.search_ph')) ?>" aria-label="<?= e(t('shop.search_ph')) ?>">
    </div>

    <?php if (is_book() && !book_sale_on()): ?><div class="alert alert-error">⚠️ <?= e(t('book.sql_missing')) ?></div><?php endif; ?>
    <?php if (!$items): ?>
      <?php $why = $catBlocked ? [] : cashier_empty_why((int)$me['stall_id'], $myCat); ?>
      <p class="empty card"><?= e(t($catBlocked ? 'cat.user_blocked' : (array_sum(array_map('today_menu_id', $myCats)) === 0 ? 'shop.no_menu' : 'shop.empty'))) ?><?php if ($why): ?><br><b>⚠️ <?= e(t($why['key'], $why['p'])) ?></b><?php endif; ?></p>
    <?php endif; ?>
    <div id="itemList" class="item-grid"></div>
  </div>

  <!-- Right side: sticky Order Summary (only the cart lines scroll) -->
  <aside class="shop-side">
    <section class="card summary" id="summary">
      <h2 class="sum-title"><?= e(t('sum.title')) ?></h2>

      <div class="sum-controls">
        <fieldset class="pay">
          <legend class="sr-only"><?= e(t('sum.payment')) ?></legend>
          <?php foreach ($payTypes as $k => $pt): ?>
          <label class="pay-opt"><input type="radio" name="payment" value="<?= $pt ?>" <?= $k === 0 ? 'checked' : '' ?>><span><?= e(t('pay.' . $pt)) ?></span></label>
          <?php endforeach; ?>
        </fieldset>
        <?php if (kt_table((int)$me['stall_id'])): ?><label class="tb-field"><span>🍽 <?= e(t('kt.table')) ?></span><input id="tableNo" type="text" inputmode="numeric" maxlength="4" autocomplete="off" placeholder="<?= e(t('kt.table_ph')) ?>"></label><?php endif; ?>
        <div class="summary-actions">
          <button id="btnPlace" class="btn btn-primary btn-lg" disabled><?= e(t('sum.place')) ?></button>
          <button id="btnPrint" class="btn btn-outline btn-lg" disabled><?= e(t('sum.print')) ?></button>
        </div>
      </div>
      <div id="placedBox" class="alert alert-success" hidden></div>

      <div class="sum-id">
        <div class="sum-id-text">
          <span class="muted small"><?= e(t('sum.order_id')) ?></span>
          <div id="orderCode" class="order-code mono">······</div>
          <span class="muted small qr-have"><?= e(t('sum.scan')) ?></span><span class="muted small qr-wait"><?= e(t('sum.qr_wait')) ?></span><span class="muted small qr-pre"><?= e(t('sum.qr_pre')) ?></span>
        </div>
        <div id="qrBox" class="qr-box"></div>
      </div>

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
<?php render_footer(['user.js'], ['pre' => kt_on((int)$me['stall_id']), 'items' => $items, 'api' => url('user/api.php'), 'low' => LOW_STOCK, 'book' => $bookSale, 'gives' => $catBlocked ? [] : give_items($pdo, (int)$me['stall_id'], $myCats), 'catn' => count($myCats) > 1 ? array_combine($myCats, array_map(fn($c) => cat_icon($c) . ' ' . cat_name($c), $myCats)) : (object)[], 'combos' => $combos, 'left' => combo_left_mode(), 'coupons' => $bookSale ? array_map(fn($id, $n) => ['id' => $id, 'name' => $n], array_keys(free_coupons(true)), free_coupons(true)) : []]); ?>
