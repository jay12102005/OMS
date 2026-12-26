<?php
// Super admin: Other setting. Self order and Suspected refund: each ON / OFF + the stalls that may use it. Serving: deliver only by scan ON / OFF.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/settings_ui.php';
require_once __DIR__ . '/../includes/self_order.php';
require_once __DIR__ . '/../includes/suspect_refund.php';
require_once __DIR__ . '/../includes/orders.php';
require_once __DIR__ . '/../includes/mfg.php';
$me = require_login(['super_admin']);
$pdo = db(); $ready = app_settings_ready();
$stalls = $pdo->query('SELECT id, name FROM stalls WHERE event_id = ' . ev() . " AND type = 'food' ORDER BY name")->fetchAll();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify(); $a = (string)($_POST['action'] ?? '');
    if (!$ready) flash(t('cset.err_sql'), 'error');
    elseif ($a === 'self_on') { $on = (string)($_POST['on'] ?? '0') === '1'; setting_set('self_order_on', $on ? '1' : '0'); flash(t($on ? 'selfo.on_done' : 'selfo.off_done')); }   // the button sends the wanted state, so a double click does not switch it back
    elseif ($a === 'self_stalls' && so_on()) {
        $pick = array_values(array_intersect(array_map('intval', array_column($stalls, 'id')), array_map('intval', (array)($_POST['stalls'] ?? []))));
        setting_set('self_order_stalls', implode(',', $pick)); flash(t('cset.saved'));
    }
    elseif ($a === 'spr_on') { $on = (string)($_POST['on'] ?? '0') === '1'; setting_set('susp_refund_on', $on ? '1' : '0'); flash(t($on ? 'spr.on_done' : 'spr.off_done')); }
    elseif ($a === 'spr_stalls' && spr_on()) {
        $pick = array_values(array_intersect(array_map('intval', array_column($stalls, 'id')), array_map('intval', (array)($_POST['stalls'] ?? []))));
        setting_set('susp_refund_stalls', implode(',', $pick)); flash(t('cset.saved'));
    }
    elseif ($a === 'sso_on') { $on = (string)($_POST['on'] ?? '0') === '1'; setting_set('serving_scan_only', $on ? '1' : '0'); flash(t($on ? 'sso.on_done' : 'sso.off_done')); }
    elseif ($a === 'mfg_on') { $on = (string)($_POST['on'] ?? '0') === '1'; if ($on && !mfg_ready()) flash(t('mfg.err_sql'), 'error'); else { setting_set('mfg_on', $on ? '1' : '0'); flash(t($on ? 'mfg.on_done' : 'mfg.off_done')); } }
    redirect('super/settings_other.php');
}
// Delivery record: every delivery of one coupon - who, when, how (scan / typed code / list) and from which phone
$dlr = null; $dlrCode = is_string($_GET['dlr'] ?? null) ? trim($_GET['dlr']) : '';
if ($ready && $dlrCode !== '' && preg_match('/^[A-Za-z0-9]{6}$/', $dlrCode)) {
    $dlr = []; $grp = ogrp_ready() ? ', group_id' : ', NULL AS group_id';
    foreach (array_unique([$dlrCode, strtoupper($dlrCode)]) as $c) {
        $q = $pdo->prepare('SELECT id' . $grp . ' FROM orders o WHERE o.order_code = ? AND ' . order_event_sql()); $q->execute([$c]);
        if (!($os = $q->fetchAll())) continue;
        $w = 'o.id IN (' . implode(',', array_map(fn($r) => (int)$r['id'], $os)) . ')'; $g = array_filter(array_map(fn($r) => (int)$r['group_id'], $os));
        if ($g) $w = "($w OR o.group_id IN (" . implode(',', $g) . '))';   // a coupon of several categories is one coupon
        $dlr = $pdo->query('SELECT o.created_at, oi.item_name, oi.qty oq, d.qty, d.delivered_at, u.name, u.username, u.role, ' . (dlv_record_ready() ? 'd.via, d.device' : 'NULL AS via, NULL AS device') . " FROM orders o JOIN order_items oi ON oi.order_id = o.id LEFT JOIN deliveries d ON d.order_item_id = oi.id LEFT JOIN users u ON u.id = d.delivered_by WHERE $w ORDER BY oi.id, d.id")->fetchAll();
        break;
    }
}
$on = so_on(); $sel = so_stalls();
render_header(t('set.other'), 'settings');
settings_tabs('other');
?>
<h1 class="page-title">🧩 <?= e(t('set.other')) ?></h1>
<?php if (!$ready): ?><section class="card"><p class="empty"><?= e(t('cset.err_sql')) ?></p></section><?php else: ?>
<section class="card">
  <h2 class="gd-head"><span>🧾 <?= e(t('selfo.title')) ?></span>
    <form method="post" class="gd-sw"><?= csrf_field() ?><input type="hidden" name="action" value="self_on"><input type="hidden" name="on" value="<?= $on ? '0' : '1' ?>"><button class="gd-btn <?= $on ? 'on' : 'off' ?>"><i></i><span><?= e(t($on ? 'gd.on' : 'gd.off')) ?></span></button></form></h2>
  <p class="muted small"><?= e(t('selfo.set_note')) ?></p>
  <?php if ($on): ?>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="self_stalls">
    <div class="evc-t"><?= e(t('selfo.pick')) ?></div>
    <div class="evc-row" style="padding-bottom:6px">
    <?php foreach ($stalls as $s): ?><label class="gdr-cat"><input type="checkbox" name="stalls[]" value="<?= (int)$s['id'] ?>" <?= in_array((int)$s['id'], $sel, true) ? 'checked' : '' ?>> <?= e($s['name']) ?></label><?php endforeach; ?>
    </div>
    <button class="btn btn-primary"><?= e(t('common.save')) ?></button>
  </form>
  <?php endif; ?>
</section>
<?php $sOn = spr_on(); $sSel = spr_stalls(); ?>
<section class="card">
  <h2 class="gd-head"><span>⚠️ <?= e(t('spr.title')) ?></span>
    <form method="post" class="gd-sw"><?= csrf_field() ?><input type="hidden" name="action" value="spr_on"><input type="hidden" name="on" value="<?= $sOn ? '0' : '1' ?>"><button class="gd-btn <?= $sOn ? 'on' : 'off' ?>"><i></i><span><?= e(t($sOn ? 'gd.on' : 'gd.off')) ?></span></button></form></h2>
  <p class="muted small"><?= e(t('spr.set_note')) ?></p>
  <?php if ($sOn): ?>
  <?php if (!suspect_on()): ?><p class="alert alert-error"><?= e(t('spr.susp_off')) ?></p><?php endif; ?>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="spr_stalls">
    <div class="evc-t"><?= e(t('selfo.pick')) ?></div>
    <div class="evc-row" style="padding-bottom:6px">
    <?php foreach ($stalls as $s): ?><label class="gdr-cat"><input type="checkbox" name="stalls[]" value="<?= (int)$s['id'] ?>" <?= in_array((int)$s['id'], $sSel, true) ? 'checked' : '' ?>> <?= e($s['name']) ?></label><?php endforeach; ?>
    </div>
    <button class="btn btn-primary"><?= e(t('common.save')) ?></button>
  </form>
  <?php endif; ?>
</section>
<?php $cOn = serving_scan_only(); ?>
<section class="card">
  <h2 class="gd-head"><span>📷 <?= e(t('sso.title')) ?></span>
    <form method="post" class="gd-sw"><?= csrf_field() ?><input type="hidden" name="action" value="sso_on"><input type="hidden" name="on" value="<?= $cOn ? '0' : '1' ?>"><button class="gd-btn <?= $cOn ? 'on' : 'off' ?>"><i></i><span><?= e(t($cOn ? 'gd.on' : 'gd.off')) ?></span></button></form></h2>
  <p class="muted small"><?= e(t('sso.set_note')) ?></p>
</section>
<?php $mOn = mfg_on(); ?>
<section class="card">
  <h2 class="gd-head"><span>🏭 <?= e(t('mfg.menu')) ?></span>
    <form method="post" class="gd-sw"><?= csrf_field() ?><input type="hidden" name="action" value="mfg_on"><input type="hidden" name="on" value="<?= $mOn ? '0' : '1' ?>"><button class="gd-btn <?= $mOn ? 'on' : 'off' ?>"><i></i><span><?= e(t($mOn ? 'gd.on' : 'gd.off')) ?></span></button></form></h2>
  <p class="muted small"><?= e(t('mfg.set_note')) ?></p>
  <?php if (!mfg_ready()): ?><p class="alert alert-error"><?= e(t('mfg.err_sql')) ?></p><?php endif; ?>
</section>
<section class="card" id="dlr">
  <h2>🔎 <?= e(t('dlr.title')) ?></h2>
  <p class="muted small"><?= e(t('dlr.note')) ?></p>
  <?php if (!dlv_record_ready()): ?><p class="alert alert-error"><?= e(t('dlr.err_sql')) ?></p><?php endif; ?>
  <form method="get" action="#dlr" class="manual"><input name="dlr" maxlength="6" value="<?= e($dlrCode) ?>" placeholder="<?= e(t('sales.manual_ph')) ?>" autocomplete="off" data-upper><button class="btn btn-outline"><?= e(t('common.open')) ?></button></form>
  <?php if ($dlrCode !== '' && !$dlr): ?><p class="empty"><?= e(t('api.not_found', ['code' => $dlrCode])) ?></p><?php endif; ?>
  <?php if ($dlr): ?>
  <p><b class="mono big"><?= e(strtoupper($dlrCode)) ?></b> · <?= e(t('dlr.made')) ?>: <?= e(date('d-m-Y h:i:s A', strtotime($dlr[0]['created_at']))) ?></p>
  <div class="table-wrap"><table class="table"><thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.qty')) ?></th><th><?= e(t('dlr.when')) ?></th><th><?= e(t('dlr.who')) ?></th><th><?= e(t('dlr.how')) ?></th><th><?= e(t('dlr.phone')) ?></th></tr></thead><tbody>
  <?php foreach ($dlr as $r): ?>
    <?php if ($r['delivered_at'] === null): ?><tr><td><?= e($r['item_name']) ?></td><td class="num"><?= (int)$r['oq'] ?></td><td colspan="4"><span class="badge b-amber"><?= e(t('dlr.notyet')) ?></span></td></tr>
    <?php else: ?><tr><td><?= e($r['item_name']) ?></td><td class="num"><?= (int)$r['qty'] ?></td><td><?= e(date('d-m-Y h:i:s A', strtotime($r['delivered_at']))) ?></td><td><?= e($r['name']) ?> <small class="muted"><?= e($r['username']) ?></small></td><td><?= in_array($r['via'], ['scan', 'code', 'list'], true) ? '<span class="badge ' . ($r['via'] === 'list' ? 'b-amber' : 'b-green') . '">' . e(t('sales.via_' . $r['via'])) . '</span>' : '<span class="muted small">' . e(t($r['role'] === 'seller' ? 'dlr.unknown' : 'dlr.direct')) . '</span>' ?></td><td class="mono"><?= e($r['device'] ?: '—') ?></td></tr><?php endif; ?>
  <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php render_footer(); ?>
