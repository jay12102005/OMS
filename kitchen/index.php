<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['kitchen']); $on = kt_on((int)$me['stall_id']);
$q = db()->prepare('SELECT name FROM stalls WHERE id = ?'); $q->execute([(int)$me['stall_id']]); $stall = (string)$q->fetchColumn();
render_header(t('kt.title'), 'kitchen');
?>
<div class="page-head"><h1 class="page-title">👨‍🍳 <?= e(t('kt.title')) ?> <span class="badge b-blue"><?= e($stall) ?></span></h1>
  <?php if ($on): ?><span class="live"><i></i> <?= e(t('sales.live')) ?> · <span id="ktUpd">—</span></span><?php endif; ?></div>
<?php if (!$on): ?><p class="empty card"><?= e(t('kt.off')) ?></p><?php render_footer(); exit; endif; ?>
<div class="toolbar kt-bar">
  <div class="pills" id="ktPills"><button class="pill active" data-tab="prep"><?= e(t('status.prep')) ?> <b id="ktN"></b></button><button class="pill" data-tab="ready"><?= e(t('status.ready')) ?></button></div>
  <div class="kt-auto"><span>🖨 <?= e(t('kt.auto')) ?></span><button type="button" class="gd-btn off" id="ktAuto" aria-pressed="false"><i></i><span></span></button></div>
</div>
<details class="muted small kt-help"><summary><?= e(t('kt.help_t')) ?></summary><p><?= e(t('kt.help')) ?></p></details>
<div id="ktTables" class="kt-list kt-tables" hidden></div>
<div id="ktEmpty" class="wt-grid kt-tables" hidden></div>
<h2 id="ktCoup" hidden><?= e(t('kti.coupons')) ?></h2>
<div id="ktList" class="kt-list"><p class="empty card"><?= e(t('js.loading')) ?></p></div>
<?php render_footer(['kitchen.js'], ['api' => url('kitchen/api.php'), 'stall' => $stall, 'rej' => dn_rej_ready(), 'dn' => dn_on((int)$me['stall_id']), 'on' => t('gd.on'), 'off' => t('gd.off')]); ?>
