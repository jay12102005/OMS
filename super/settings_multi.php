<?php
// Super admin Settings > Multi collection: Cash / Online - ON = the stall admin can collect many times from a user, OFF = only one entry per user and day.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/cash.php';
require_once __DIR__ . '/../includes/collect_rules.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/settings_ui.php';
require_login(['super_admin']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (isset($_POST['gap'])) { $g = trim((string)$_POST['gap']); if (preg_match('/^\d{1,4}$/', $g) && (int)$g <= 1440 && app_settings_ready()) { setting_set('multi_gap', (string)(int)$g); flash(t('mc.gap_saved', ['min' => (int)$g])); } else flash(t('mc.gap_bad'), 'error'); redirect('super/settings_multi.php'); }
    $m = (string)($_POST['mode'] ?? ''); $c = (string)($_POST['cat'] ?? '');
    if ($m === 'cash' && app_settings_ready()) { $now = !multi_on('cash'); setting_set('multi_cash', $now ? '1' : '0'); flash(t('mc.saved', ['mode' => t('pay.cash'), 'state' => t($now ? 'cset.on' : 'cset.off')])); }
    elseif ($m === 'online' && cat_valid($c) && app_settings_ready()) { $now = !multi_on('online', $c); setting_set('multi_online_' . $c, $now ? '1' : '0'); flash(t('mc.saved', ['mode' => mode_label('online:' . $c), 'state' => t($now ? 'cset.on' : 'cset.off')])); }
    else flash(t('cat.not_ready'), 'error');
    redirect('super/settings_multi.php');
}
render_header(t('set.multi'), 'settings');
settings_tabs('multi');
?>
<h1 class="page-title"><?= e(t('set.multi')) ?></h1>
<?php if (!cash_role_on()): ?><div class="alert alert-info"><?= e(t('cr.multi_off')) ?></div><?php endif; ?>
<section class="card">
  <p class="muted"><?= e(t('mc.intro')) ?></p>
  <div class="st-wrap"><table class="rtable">
    <thead><tr><th><?= e(t('mc.mode')) ?></th><th><?= e(t('th.status')) ?></th><th></th></tr></thead>
    <tbody>
    <?php $rowsM = [['cash', '', '💵 ' . t('pay.cash')]]; foreach (cat_all() as $c) $rowsM[] = ['online', $c, '💳 ' . t('pay.online') . ' · ' . cat_icon($c) . ' ' . cat_name($c)];
          foreach ($rowsM as [$m, $c, $label]): $on = multi_on($m, $c); ?>
      <tr><td data-label="<?= e(t('mc.mode')) ?>"><b><?= e($label) ?></b></td>
        <td data-label="<?= e(t('th.status')) ?>"><span class="badge <?= $on ? 'b-green' : 'b-grey' ?>"><?= e($on ? t('mc.state_on') : t('mc.state_off')) ?></span></td>
        <td class="actions"><form method="post"><?= csrf_field() ?><input type="hidden" name="mode" value="<?= e($m) ?>"><input type="hidden" name="cat" value="<?= e($c) ?>"><button class="btn btn-outline btn-sm"><?= e($on ? t('mc.turn_off') : t('mc.turn_on')) ?></button></form></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <p class="muted small"><?= e(t('mc.note')) ?></p>
</section>
<section class="card">
  <h2>⏱ <?= e(t('mc.gap_title')) ?></h2>
  <p class="muted"><?= e(t('mc.gap_note')) ?></p>
  <form method="post" class="form-row"><?= csrf_field() ?>
    <label class="field"><span><?= e(t('mc.gap_label')) ?></span><input type="number" name="gap" min="0" max="1440" step="1" inputmode="numeric" value="<?= multi_gap() ?>"></label>
    <div class="field-actions"><button class="btn btn-primary"><?= e(t('common.save')) ?></button></div>
  </form>
</section>
<?php render_footer(); ?>
