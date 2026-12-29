<?php
// Settings of the stall admin: alarm of the Technical person ON / OFF, Table number ON / OFF (a stall with a Kitchen person and no Order person), open table bills
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/chat.php';
$me = require_login(['stall_admin']);
$stall = stall_ctx($me, true); $sid = (int)$stall['id'];
$kon = kt_on($sid); $chat = chat_ready() && app_settings_ready(); if (!$chat && !$kon && !dn_bills_open($sid)) { flash(t('kt.off'), 'error'); redirect('stall/stock.php'); }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (($_POST['action'] ?? '') === 'table' && $kon && !dn_on($sid)) { $on = ($_POST['on'] ?? '0') === '1'; db()->prepare('UPDATE stalls SET table_on = ? WHERE id = ? AND event_id = ?')->execute([$on ? 1 : 0, $sid, ev()]); flash(t($on ? 'kt.table_on_done' : 'kt.table_off_done')); }   // the button sends the wanted state, so a double click does not switch it back
    if (($_POST['action'] ?? '') === 'alarm' && $chat) { $aOn = ($_POST['on'] ?? '0') === '1'; alarm_set($sid, $aOn); flash(t($aOn ? 'tc.set_on' : 'tc.set_off')); }
    if (in_array($_POST['action'] ?? '', ['bill_cancel', 'bill_send'], true) && dn_ready()) {   // Order person: open bills of the tables
        $b = (int)($_POST['bill'] ?? 0);
        if ($_POST['action'] === 'bill_cancel') $ok = dn_cancel(db(), $me, $sid, $b);
        else { $q = db()->prepare('UPDATE dine_bills SET status = 2, completed_at = NOW() WHERE id = ? AND stall_id = ? AND status = 1'); $q->execute([$b, $sid]); $ok = $q->rowCount() > 0; }
        flash(t($ok ? ($_POST['action'] === 'bill_cancel' ? 'dn.cancelled' : 'dn.sent') : 'api.dn_changed'), $ok ? 'success' : 'error');
        if (!$chat && !$kon && !dn_bills_open($sid)) redirect('stall/stock.php');
    }
    redirect('stall/settings.php');
}
$on = kt_table($sid);
render_header(t('nav.settings'), 'ssettings');
render_stall_bar($me, $stall, 'settings');
?>
<h1 class="page-title">⚙️ <?= e(t('nav.settings')) ?></h1>
<?php if ($chat): $aOn = alarm_on($sid); ?><section class="card">
  <h2 class="gd-head"><span>🚨 <?= e(t('tc.set_h')) ?></span>
    <form method="post" class="gd-sw"><?= csrf_field() ?><input type="hidden" name="action" value="alarm"><input type="hidden" name="on" value="<?= $aOn ? '0' : '1' ?>"><button class="gd-btn <?= $aOn ? 'on' : 'off' ?>"><i></i><span><?= e(t($aOn ? 'gd.on' : 'gd.off')) ?></span></button></form></h2>
  <p class="muted small"><?= e(t('tc.set_note')) ?></p>
</section><?php endif; ?>
<?php if ($kon && !dn_on($sid)): ?><section class="card">
  <h2 class="gd-head"><span>🍽 <?= e(t('kt.table_set')) ?></span>
    <form method="post" class="gd-sw"><?= csrf_field() ?><input type="hidden" name="action" value="table"><input type="hidden" name="on" value="<?= $on ? '0' : '1' ?>"><button class="gd-btn <?= $on ? 'on' : 'off' ?>"><i></i><span><?= e(t($on ? 'gd.on' : 'gd.off')) ?></span></button></form></h2>
  <p class="muted small"><?= e(t('kt.table_note')) ?></p>
</section><?php endif; ?>
<?php $bills = dn_ready() ? dn_bills(db(), $sid) : []; if ($bills || dn_on($sid)): ?>
<section class="card"><h2>🧾 <?= e(t('dn.open_bills')) ?> <span class="muted">(<?= count($bills) ?>)</span></h2>
  <p class="muted small"><?= e(t('dn.open_note')) ?></p>
  <?php if ($bills): ?><table class="rtable"><thead><tr><th><?= e(t('js.kt_table')) ?></th><th><?= e(t('role.waiter')) ?></th><th><?= e(t('th.date')) ?></th><th class="num"><?= e(t('th.qty')) ?></th><th class="num"><?= e(t('common.total')) ?></th><th><?= e(t('th.status')) ?></th><th></th></tr></thead><tbody>
  <?php foreach ($bills as $b): ?><tr><td data-label="<?= e(t('js.kt_table')) ?>"><b><?= e($b['table_name']) ?></b></td><td data-label="<?= e(t('role.waiter')) ?>"><?= e((string)$b['by_name']) ?></td><td data-label="<?= e(t('th.date')) ?>"><?= e(fmt_dt(strtotime($b['opened_at']))) ?></td><td data-label="<?= e(t('th.qty')) ?>" class="num"><?= (int)$b['qty'] ?></td><td data-label="<?= e(t('common.total')) ?>" class="num"><?= e(money($b['total'], $sid)) ?></td>
    <td data-label="<?= e(t('th.status')) ?>"><span class="badge <?= (int)$b['status'] === 2 ? 'b-blue' : 'b-amber' ?>"><?= e(t((int)$b['status'] === 2 ? 'js.dn_at_cashier' : 'js.dn_open')) ?></span></td>
    <td><?php if ((int)$b['status'] === 1): ?><form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="bill_send"><input type="hidden" name="bill" value="<?= (int)$b['id'] ?>"><button class="btn btn-outline btn-sm"><?= e(t('dn.send')) ?></button></form> <?php endif; ?><form method="post" class="inline" onsubmit="return confirm(<?= e(json_encode(t('dn.cancel_q', ['t' => $b['table_name'], 'amt' => money($b['total'], $sid)]), JSON_UNESCAPED_UNICODE)) ?>)"><?= csrf_field() ?><input type="hidden" name="action" value="bill_cancel"><input type="hidden" name="bill" value="<?= (int)$b['id'] ?>"><button class="btn btn-danger btn-sm"><?= e(t('dn.cancel')) ?></button></form></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
</section>
<?php endif; ?>
<?php if ($kon && !kt_active($sid)): ?><div class="alert alert-info">👨‍🍳 <?= e(t('kt.nobody')) ?></div><?php endif; ?>
<?php render_footer(); ?>
