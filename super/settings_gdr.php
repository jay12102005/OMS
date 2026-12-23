<?php
// Super admin: Godown reset = leftover stall stock of the daily-reset items goes back to the godown; the key makes the godown stock 0.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/settings_ui.php';
$me = require_login(['super_admin']);
$pdo = db(); $ready = app_settings_ready() && gdr_ready() && carry_ready();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify(); $a = (string)($_POST['action'] ?? '');
    if ($a === 'gd_lock' && app_settings_ready()) {   // the button sends the wanted state, so a double click does not switch it back
        $on = (string)($_POST['on'] ?? '1') !== '0'; setting_set('gd_add_lock', $on ? '1' : '0'); flash(t($on ? 'gdl.on_done' : 'gdl.off_done'));
    }
    elseif (!$ready) flash(t('cset.err_sql'), 'error');
    elseif ($a === 'gdr_save') {
        $cats = array_values(array_filter((array)($_POST['cats'] ?? []), fn($c) => is_string($c) && cat_valid($c)));
        $t1 = trim((string)($_POST['t1'] ?? '')); $t2 = trim((string)($_POST['t2'] ?? '')); $t3 = trim((string)($_POST['t3'] ?? ''));
        $ok = fn($v) => $v === '' || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v);
        if (!$ok($t1) || !$ok($t2) || !$ok($t3)) flash(t('gdr.err_time'), 'error');
        elseif ($t1 !== '' && $t2 !== '' && gdr_off($t1) > gdr_off($t2)) flash(t('gdr.err_order'), 'error');
        elseif ($t3 !== '' && $t2 !== '' && gdr_off($t3) < gdr_off($t2)) flash(t('gdr.err_order3'), 'error');
        else { setting_set('gdr_t3', $t3); setting_set('gdr_cats', implode(',', $cats)); setting_set('gdr_t1', $t1); setting_set('gdr_t2', $t2); flash(t('gdr.saved')); }
    }
    redirect('super/settings_gdr.php');
}
$sel = gdr_cats(); $t1 = gdr_t('gdr_t1'); $t2 = gdr_t('gdr_t2'); $t3 = gdr_t('gdr_t3');
$cnt = []; if (carry_ready()) foreach ($pdo->query("SELECT category, COUNT(*) n FROM items WHERE event_id = " . ev() . " AND carry_forward = 0 AND stock_only = 0 AND is_active = 1 GROUP BY category")->fetchAll() as $r) $cnt[$r['category']] = (int)$r['n'];
render_header(t('set.gdr'), 'settings');
settings_tabs('gdr');
?>
<h1 class="page-title">↩️ <?= e(t('set.gdr')) ?></h1>
<?php if (app_settings_ready()): $lk = gd_add_locked(); ?>
<section class="card">
  <h2 class="gd-head"><span>🔒 <?= e(t('gdl.title')) ?></span>
    <form method="post" class="gd-sw"><?= csrf_field() ?><input type="hidden" name="action" value="gd_lock"><input type="hidden" name="on" value="<?= $lk ? '0' : '1' ?>"><button class="gd-btn <?= $lk ? 'on' : 'off' ?>"><i></i><span><?= e(t($lk ? 'gd.on' : 'gd.off')) ?></span></button></form></h2>
  <p class="muted small"><?= e(t('gdl.note')) ?></p>
</section>
<?php endif; ?>
<?php if (!$ready): ?><section class="card"><p class="empty"><?= e(t('cset.err_sql')) ?> (upgrade.sql 77)</p></section><?php else: ?>
<section class="card">
  <p class="muted"><?= e(t('gdr.note')) ?></p>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="gdr_save">
    <div class="evc-t"><?= e(t('gdr.cats')) ?></div>
    <div class="evc-row" style="padding-bottom:6px">
    <?php foreach (cat_all() as $c): ?><label class="gdr-cat"><input type="checkbox" name="cats[]" value="<?= e($c) ?>" <?= in_array($c, $sel, true) ? 'checked' : '' ?>> <?= cat_icon($c) ?> <?= e(cat_name($c)) ?> <span class="muted small">(<?= (int)($cnt[$c] ?? 0) ?>)</span></label><?php endforeach; ?>
    </div>
    <p class="muted small"><?= e(t('gdr.cats_note')) ?></p>
    <div class="form-row" style="margin-top:10px">
      <label class="field"><span><?= e(t('gdr.t1')) ?></span><input type="time" name="t1" value="<?= e($t1) ?>"></label>
      <label class="field"><span><?= e(t('gdr.t2')) ?></span><input type="time" name="t2" value="<?= e($t2) ?>"></label>
      <label class="field"><span><?= e(t('gdr.t3')) ?></span><input type="time" name="t3" value="<?= e($t3) ?>"></label>
      <div class="field-actions"><button class="btn btn-primary"><?= e(t('common.save')) ?></button></div>
    </div>
    <p class="muted small"><?= e(t('gdr.t_note')) ?></p>
  </form>
</section>
<section class="card"><p class="small"><a href="<?= e(url('super/gdr_report.php')) ?>">📊 <?= e(t('gdr.menu')) ?> →</a></p></section>
<?php endif; ?>
<?php render_footer(); ?>
