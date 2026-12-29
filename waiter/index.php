<?php
// Order person, page 1: choose a table -> menu + spicy level -> Add (kitchen) ... Complete (cashier)
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['waiter']); $sid = (int)$me['stall_id']; $on = dn_on($sid);
stall_rows_ensure($sid);
$q = db()->prepare('SELECT name FROM stalls WHERE id = ?'); $q->execute([$sid]); $stall = (string)$q->fetchColumn();
render_header(t('dn.tables'), 'wtables');
?>
<div class="page-head"><h1 class="page-title">🍽 <span id="wtTitle"><?= e(t('dn.tables')) ?></span> <span class="badge b-blue"><?= e($stall) ?></span></h1>
  <?php if ($on): ?><span class="live"><i></i> <?= e(t('sales.live')) ?> · <span id="wtUpd">—</span></span><?php endif; ?></div>
<?php if (!$on): ?><p class="empty card"><?= e(t('dn.off')) ?></p><?php render_footer(); exit; endif; ?>
<div id="wtTables" class="wt-grid"><p class="empty card"><?= e(t('js.loading')) ?></p></div>
<div id="wtPay" class="wt-pays" hidden></div>
<div id="wtOrder" hidden>
  <button type="button" class="btn btn-outline btn-sm" id="wtBack">← <?= e(t('dn.tables')) ?></button>
  <section class="card" id="wtBill"></section>
  <div id="wtPayT" class="wt-pays" hidden></div>
  <div id="wtMenuBox"><div class="page-head"><h2><?= e(t('shop.title')) ?></h2><input type="search" id="wtSearch" class="search" placeholder="<?= e(t('shop.search_ph')) ?>" autocomplete="off"></div><div id="wtMenu"></div></div>
  <div id="wtBar" class="wt-bar" hidden></div>
</div>
<?php render_footer(['waiter.js'], ['api' => url('waiter/api.php'), 'tables' => url('waiter/tables.php')]); ?>
