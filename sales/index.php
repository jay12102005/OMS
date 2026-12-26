<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_login(['seller']);
render_header(t('sales.title'), 'deliver');
?>
<div class="page-head">
  <h1 class="page-title"><?= e(t('sales.heading')) ?></h1>
  <span class="live" title="<?= e(t('sales.live_tip')) ?>"><i></i> <?= e(t('sales.live')) ?> · <span id="updated">—</span></span>
</div>

<div class="toolbar">
  <div class="pills" role="tablist">
    <button class="pill active" data-filter="scan"><?= e(t('sales.tab_scan')) ?></button>
    <button class="pill" data-filter="open"><?= e(t('sales.pending')) ?></button>
    <button class="pill" data-filter="items"><?= e(t('sales.by_item')) ?></button>
    <button class="pill" data-filter="all"><?= e(t('sales.all')) ?></button>
  </div>
</div>

<!-- Scan page: Order ID + camera on top, the found order as a card (as wide as the camera window) below -->
<div id="scanPane" class="scan-pane">
  <form id="manualForm" class="manual">
    <input id="manualCode" maxlength="6" placeholder="<?= e(t('sales.manual_ph')) ?>" autocomplete="off" autocapitalize="off" spellcheck="false">
    <button class="btn btn-outline"><?= e(t('common.open')) ?></button>
  </form>
  <button id="btnScan" type="button" class="btn btn-primary btn-block"><?= e(t('sales.scan')) ?></button>
  <div id="scanRes" class="scan-res"></div>
</div>

<div id="listPane" hidden>
  <div id="dayBar" class="day-bar" hidden><label><?= e(t('day.label')) ?> <input type="date" id="dayIn" value="<?= e(business_date()) ?>" max="<?= e(business_date()) ?>"></label><button type="button" class="btn btn-sm" id="dayToday"><?= e(t('day.today')) ?></button></div>
  <p id="countInfo" class="muted small count-info"></p>
  <div id="orders" class="order-list"><p class="empty card"><?= e(t('js.loading')) ?></p></div>
</div>

<!-- Delivery question -->
<div id="dlvModal" class="modal" hidden role="dialog" aria-modal="true" aria-labelledby="dlvTitle">
  <div class="modal-box dlv-box">
    <h2 id="dlvTitle"><?= e(t('sales.confirm_title')) ?></h2>
    <div id="dlvCode" class="oc-code mono big"></div>
    <p id="dlvItem" class="dlv-item"></p>
    <div class="dlv-btns"><button type="button" class="btn btn-outline btn-lg" id="dlvNo"><?= e(t('common.cancel')) ?></button><button type="button" class="btn btn-success btn-lg" id="dlvOk"><?= e(t('sales.confirm_ok')) ?></button></div>
  </div>
</div>

<!-- QR scanner -->
<div id="scanModal" class="modal" hidden>
  <div class="modal-box">
    <div class="modal-head"><h2><?= e(t('sales.scan_title')) ?></h2><button class="btn btn-ghost btn-sm" data-close><?= e(t('common.close')) ?></button></div>
    <div id="reader" class="reader"></div>
    <p id="scanMsg" class="muted small center"></p>
  </div>
</div>
<?php render_footer(['sales.js'], ['api' => url('sales/api.php')], true); ?>
