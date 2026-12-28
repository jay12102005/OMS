<?php
// Super admin: menu time = the hour at which the business day (and with it the menu of the day) changes. Default 2 AM.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/settings_ui.php';
require_login(['super_admin']);
$ready = app_settings_ready(); $to = '';
$stalls = db()->query('SELECT id, name FROM stalls WHERE event_id = ' . ev() . " AND type = 'food' ORDER BY name")->fetchAll(); $stallIds = array_map('intval', array_column($stalls, 'id'));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $h = $_POST['hour'] ?? '';
    if (($_POST['action'] ?? '') === 'cross_toggle') {   // Order interference ON / OFF
        if (!$ready) flash(t('cset.err_sql'), 'error');
        else { $was = order_cross_on(); setting_set('order_cross_stall', $was ? '0' : '1'); flash(t($was ? 'oi.now_off' : 'oi.now_on')); }
    } elseif (($_POST['action'] ?? '') === 'perm_toggle') {   // Menu permission ON / OFF (stall admin makes the menu of his stall)
        if (!$ready) flash(t('cset.err_sql'), 'error');
        else { $was = smk_perm_on(); setting_set('stall_menu_perm', $was ? '0' : '1'); flash(t($was ? 'smk.perm_now_off' : 'smk.perm_now_on')); }
        $to = '#perm';
    } elseif (($_POST['action'] ?? '') === 'perm_stalls') {   // the stalls that may make their own menu
        if (!$ready) flash(t('cset.err_sql'), 'error');
        elseif (smk_perm_on()) { setting_ids_set('stall_menu_stalls', array_intersect($stallIds, array_map('intval', (array)($_POST['stalls'] ?? [])))); flash(t('cset.saved')); }
        $to = '#perm';
    } elseif (($_POST['action'] ?? '') === 'susp_stalls') {   // the stalls whose Coupon Cashiers see the suspected coupons of all stalls
        if (!$ready || !suspect_ready()) flash(t('cset.err_sql'), 'error');
        elseif (suspect_on() && suspect_all()) { setting_ids_set('suspect_stalls', array_intersect($stallIds, array_map('intval', (array)($_POST['stalls'] ?? [])))); flash(t('cset.saved')); }
        $to = '#suspwho';
    } elseif (($_POST['action'] ?? '') === 'susp_early_save') {   // suspected N minutes before the godown return time
        $em = trim((string)($_POST['em'] ?? ''));
        if (!$ready || !suspect_ready()) flash(t('cset.err_sql'), 'error');
        elseif (!ctype_digit($em) || (int)$em > 720) flash(t('susp.early_err'), 'error');
        else { setting_set('suspect_early', (string)(int)$em); flash(t('susp.early_saved')); }
    } elseif (($_POST['action'] ?? '') === 'susp_toggle' || ($_POST['action'] ?? '') === 'susp_scope' || ($_POST['action'] ?? '') === 'susp_save') {   // Suspected coupons
        if (!$ready || !suspect_ready()) flash(t('cset.err_sql'), 'error');
        elseif ($_POST['action'] === 'susp_toggle') { $was = suspect_on(); setting_set('suspect_on', $was ? '0' : '1'); flash(t($was ? 'susp.now_off' : 'susp.now_on')); }
        elseif ($_POST['action'] === 'susp_scope') { setting_set('suspect_all', suspect_all() ? '0' : '1'); flash(t('susp.scope_saved')); $to = '#suspwho'; }
        else {
            $hh = trim((string)($_POST['sh'] ?? '')); $mm = trim((string)($_POST['sm'] ?? ''));
            if (!ctype_digit($hh) || !ctype_digit($mm) || (int)$mm > 59 || (int)$hh > 72 || (int)$hh * 60 + (int)$mm < 1) flash(t('susp.err_time'), 'error');
            else { setting_set('suspect_min', (string)((int)$hh * 60 + (int)$mm)); flash(t('susp.saved')); }
        }
    } elseif (!$ready) flash(t('cset.err_sql'), 'error');
    elseif (!ctype_digit((string)$h) || (int)$h > 23) flash(t('cset.err_time'), 'error');
    else { setting_set('day_rollover_hour', (string)(int)$h); flash(t('mnt.saved')); }
    redirect('super/settings_menu.php' . $to);
}
render_header(t('set.menu'), 'settings');
settings_tabs('menu');
$H = DAY_ROLLOVER_HOUR; $menuNow = date('Y-m-d', now_ts() - $H * 3600);
?>
<h1 class="page-title"><?= e(t('set.menu')) ?></h1>
<?php if (!$ready): ?><div class="alert alert-error"><?= e(t('cset.err_sql')) ?></div><?php endif; ?>
<?php if (DAY_ROLLOVER_FROM_CONFIG): ?><div class="alert alert-error"><?= e(t('mnt.err_config')) ?></div><?php endif; ?>
<section class="card">
  <h2><?= e(t('mnt.title')) ?></h2>
  <p class="muted small"><?= e(t('mnt.note')) ?></p>
  <form method="post" class="form-row">
    <?= csrf_field() ?>
    <label class="field"><span><?= e(t('mnt.hour')) ?></span>
      <select name="hour" <?= $ready ? '' : 'disabled' ?>>
        <?php for ($h = 0; $h < 24; $h++): ?><option value="<?= $h ?>" <?= $h === $H ? 'selected' : '' ?>><?= e(hour_label_en($h)) ?></option><?php endfor; ?>
      </select></label>
    <div class="field-actions"><button class="btn btn-primary" <?= $ready ? '' : 'disabled' ?>><?= e(t('common.save')) ?></button></div>
  </form>
  <?php $pOn = smk_perm_on(); ?>
  <h3 class="mnt-perm-h" id="perm"><?= e(t('smk.perm_title')) ?></h3>
  <form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="perm_toggle">
    <button class="sw <?= $pOn ? 'sw-on' : 'sw-off' ?>" <?= $ready ? '' : 'disabled' ?> onclick="return confirm(<?= e(json_encode(t($pOn ? 'smk.perm_confirm_off' : 'smk.perm_confirm_on'), JSON_UNESCAPED_UNICODE)) ?>)"><i></i><span><?= e($pOn ? t('cset.on') : t('cset.off')) ?></span></button></form>
  <p class="muted small"><?= e(t($pOn ? 'smk.perm_on_note' : 'smk.perm_off_note')) ?></p>
  <?php if ($pOn): $pSel = setting_ids_get('stall_menu_stalls') ?? $stallIds; ?>
  <form method="post" class="pick-box"><?= csrf_field() ?><input type="hidden" name="action" value="perm_stalls">
    <b><?= e(t('smk.perm_pick')) ?></b>
    <div class="pick-row"><?php foreach ($stalls as $s): ?><label class="gdr-cat"><input type="checkbox" name="stalls[]" value="<?= (int)$s['id'] ?>" <?= in_array((int)$s['id'], $pSel, true) ? 'checked' : '' ?>> <?= e($s['name']) ?></label><?php endforeach; ?></div>
    <button class="btn btn-primary"><?= e(t('common.save')) ?></button>
  </form>
  <?php endif; ?>
  <p class="muted small">🕒 <?= e(t('mnt.now', ['time' => day_start_label(), 'date' => fmt_date(strtotime($menuNow))])) ?></p>
  <div class="alert alert-info"><?= e(t('mnt.warn')) ?></div>
</section>
<?php $xOn = order_cross_on(); ?>
<section class="card">
  <h2><?= e(t('oi.title')) ?></h2>
  <form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="cross_toggle">
    <button class="sw <?= $xOn ? 'sw-on' : 'sw-off' ?>" <?= $ready ? '' : 'disabled' ?> onclick="return confirm(<?= e(json_encode(t($xOn ? 'oi.confirm_off' : 'oi.confirm_on'), JSON_UNESCAPED_UNICODE)) ?>)"><i></i><span><?= e($xOn ? t('cset.on') : t('cset.off')) ?></span></button></form>
  <p class="muted small"><?= e(t($xOn ? 'oi.on_note' : 'oi.off_note')) ?></p>
</section>
<?php $sOn = suspect_on(); $sm = suspect_minutes() ?: 180; ?>
<section class="card">
  <h2>⚠️ <?= e(t('susp.title')) ?></h2>
  <form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="susp_toggle">
    <button class="sw <?= $sOn ? 'sw-on' : 'sw-off' ?>" <?= ($ready && suspect_ready()) ? '' : 'disabled' ?> onclick="return confirm(<?= e(json_encode(t($sOn ? 'susp.confirm_off' : 'susp.confirm_on'), JSON_UNESCAPED_UNICODE)) ?>)"><i></i><span><?= e($sOn ? t('cset.on') : t('cset.off')) ?></span></button></form>
  <p class="muted small"><?= e(t($sOn ? 'susp.on_note' : 'susp.off_note')) ?></p>
  <?php if (!suspect_ready()): ?><div class="alert alert-error"><?= e(t('cset.err_sql')) ?></div><?php endif; ?>
  <?php if ($sOn): ?>
  <form method="post" class="form-row"><?= csrf_field() ?><input type="hidden" name="action" value="susp_save">
    <label class="field"><span><?= e(t('susp.hours')) ?></span><input type="number" name="sh" min="0" max="72" value="<?= intdiv($sm, 60) ?>" inputmode="numeric"></label>
    <label class="field"><span><?= e(t('susp.minutes')) ?></span><input type="number" name="sm" min="0" max="59" value="<?= $sm % 60 ?>" inputmode="numeric"></label>
    <div class="field-actions"><button class="btn btn-primary"><?= e(t('common.save')) ?></button></div>
  </form>
  <h3 class="mnt-perm-h"><?= e(t('susp.early_title')) ?></h3>
  <p class="muted small"><?= e(t('susp.early_note')) ?><?php $__t2 = (string)setting_get('gdr_t2', ''); echo ' ' . e($__t2 !== '' ? t('susp.early_t2', ['t' => $__t2]) : t('susp.early_no_t2')); ?></p>
  <form method="post" class="form-row"><?= csrf_field() ?><input type="hidden" name="action" value="susp_early_save">
    <label class="field"><span><?= e(t('susp.early_min')) ?></span><input type="number" name="em" min="0" max="720" value="<?= suspect_early_min() ?>" inputmode="numeric"></label>
    <div class="field-actions"><button class="btn btn-primary"><?= e(t('common.save')) ?></button></div>
  </form>
  <h3 class="mnt-perm-h" id="suspwho"><?= e(t('susp.scope_title')) ?></h3>
  <form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="susp_scope">
    <button class="sw <?= suspect_all() ? 'sw-on' : 'sw-off' ?>"><i></i><span><?= e(suspect_all() ? t('cset.on') : t('cset.off')) ?></span></button></form>
  <p class="muted small"><?= e(t(suspect_all() ? 'susp.scope_all' : 'susp.scope_own')) ?></p>
  <?php if (suspect_all()): $uSel = setting_ids_get('suspect_stalls') ?? $stallIds; ?>
  <form method="post" class="pick-box"><?= csrf_field() ?><input type="hidden" name="action" value="susp_stalls">
    <b><?= e(t('susp.pick')) ?></b>
    <div class="pick-row"><?php foreach ($stalls as $s): ?><label class="gdr-cat"><input type="checkbox" name="stalls[]" value="<?= (int)$s['id'] ?>" <?= in_array((int)$s['id'], $uSel, true) ? 'checked' : '' ?>> <?= e($s['name']) ?></label><?php endforeach; ?></div>
    <button class="btn btn-primary"><?= e(t('common.save')) ?></button>
  </form>
  <?php endif; ?>
  <?php endif; ?>
</section>
<?php render_footer(); ?>
