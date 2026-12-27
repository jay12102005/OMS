<?php
// User page of a category that uses the BARCODE system: scan the item barcodes (camera / scanner / typing), take cash or online, hand the items over. No seller.
// Included by user/index.php ($me, $pdo, $myCat are set there).
$q = $pdo->prepare('SELECT pay_perm FROM users WHERE id = ?'); $q->execute([$me['id']]); $perm = (string)$q->fetchColumn();
$payTypes = $perm === 'cash' ? ['cash'] : ($perm === 'online' ? ['online'] : ['cash', 'online']);
$myCats = user_cats_usable((int)$me['id'], (int)$me['stall_id']);   // a cashier can work with several Barcode categories of his stall: one cart, items of all of them
if ($myCats) $myCat = $myCats[0]; else $myCats = [$myCat];
$items = stall_barcode_items_multi($pdo, (int)$me['stall_id'], $myCats);
foreach ($items as &$i) { $i['id'] = (int)$i['id']; $i['price'] = (float)$i['price']; $i['weight'] = (float)$i['weight']; $i['stock'] = (int)$i['stock']; $i['stopped'] = (int)$i['stopped']; $i['barcode'] = (string)($i['barcode'] ?? ''); $i['discount_pct'] = (float)($i['discount_pct'] ?? 0); unset($i['pack_charge'], $i['category']); }
unset($i);
$bookSale = book_sale_on();   // Book stall: item discount, combo groups, free coupons (also in the barcode system)
$combos = []; if ($bookSale) foreach ($myCats as $mc) foreach (today_combos($mc) as $cb) $combos[] = $cb;
render_header(t('nav.place_order'), 'order');
?>
<div class="shop bc">
  <div class="shop-main">
    <div class="page-head">
      <h1 class="page-title">🔖 <?= e(t('bc.title')) ?></h1>
    </div>
    <section class="card bc-scan">
      <div class="form-row">
        <label class="field grow"><span><?= e(t('bc.scan_label')) ?></span>
          <input id="bcInput" type="text" autocomplete="off" autocapitalize="off" spellcheck="false" inputmode="text" autofocus placeholder="<?= e(t('bc.scan_ph')) ?>"></label>
        <div class="field-actions"><button type="button" id="bcCam" class="btn btn-primary">📷 <?= e(t('bc.camera')) ?></button></div>
      </div>
      <p class="muted small"><?= e(t('bc.scan_hint')) ?></p>
      <div id="bcMsg" class="muted small" aria-live="polite"></div>
    </section>
    <?php if (is_book() && !book_sale_on()): ?><div class="alert alert-error">⚠️ <?= e(t('book.sql_missing')) ?></div><?php endif; ?>
    <?php if (!$items): ?><p class="empty card"><?= e(t('shop.empty')) ?></p><?php endif; ?>
    <details id="listDd" class="cart-dd"><summary class="cart-dd-sum">🍽 <?= e(t('bc.items_list')) ?> (<?= (int)count($items) ?>)</summary><div id="bcList" class="item-grid"></div></details>
  </div>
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
        <div class="summary-actions"><button id="bcPlace" class="btn btn-primary btn-lg" disabled><?= e(t('bc.place')) ?></button>
          <button id="bcPrint" type="button" class="btn btn-outline btn-lg" disabled><?= e(t('sum.print')) ?></button></div>
      </div>
      <div id="bcDone" class="alert alert-success" hidden></div>
      <div id="bcCart" class="cart-lines"></div>
      <dl class="totals">
        <div><dt><?= e(t('sum.total_qty')) ?></dt><dd id="bcQty">0</dd></div>
        <div class="grand"><dt><?= e(t('sum.total_amount')) ?></dt><dd id="bcAmt"><?= e(money(0)) ?></dd></div>
      </dl>
      <div id="giveBox" class="cp-cards give-box" hidden></div>
    </section>
  </aside>
</div>
<div id="bcScanModal" class="modal" hidden>
  <div class="modal-box">
    <div class="modal-head"><h2><?= e(t('bc.scan_title')) ?></h2><div style="display:flex;gap:6px;align-items:center"><button type="button" class="btn btn-outline btn-sm" id="bcCamSwitch" title="<?= e(t('js.bc_cam_switch')) ?>" hidden>📷</button><button type="button" class="btn btn-ghost btn-sm" data-close><?= e(t('common.close')) ?></button></div></div>
    <div class="reader bc-video"><video id="bcVideo" playsinline muted autoplay></video><div class="bc-line"></div><div id="bcFlash" class="bc-flash" hidden></div></div>
    <p id="bcScanMsg" class="muted small center"></p>
    <div class="bc-sheet">   <!-- phone only: the scanned items, as in the summary, under the camera -->
      <div id="bcCart2" class="cart-lines"></div>
      <dl class="totals"><div><dt><?= e(t('sum.total_qty')) ?></dt><dd id="bcQty2">0</dd></div><div class="grand"><dt><?= e(t('sum.total_amount')) ?></dt><dd id="bcAmt2"><?= e(money(0)) ?></dd></div></dl>
      <button type="button" id="bcNext" class="btn btn-primary btn-lg"><?= e(t('bc.next')) ?></button>
    </div>
  </div>
</div>
<?php render_footer(['zxing/zxing-reader.js', 'barcode.js'], ['items' => $items, 'api' => url('user/api.php'), 'zx' => url('assets/zxing/'), 'book' => $bookSale, 'gives' => give_items($pdo, (int)$me['stall_id'], $myCats), 'combos' => $combos, 'left' => combo_left_mode(), 'coupons' => $bookSale ? array_map(fn($id, $n) => ['id' => $id, 'name' => $n], array_keys(free_coupons(true)), free_coupons(true)) : []]); ?>
