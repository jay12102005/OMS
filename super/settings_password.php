<?php
// Super admin: password protection. Users ticked here keep their password; the others (users, sellers, stock managers) get a new one at the daily reset time.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/settings_ui.php';
require_once __DIR__ . '/../includes/usermgmt.php';
require_login(['super_admin']);
$pdo = db();
$ready = pw_lock_ready() && app_settings_ready();
$ph = "'" . implode("','", RESET_ROLES) . "'";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $a = $_POST['action'] ?? '';
    if (!$ready) flash(t('pws.err_sql'), 'error');
    elseif ($a === 'save_lock') {
        $ids = array_values(array_unique(array_map('intval', (array)($_POST['protect'] ?? []))));
        $pdo->beginTransaction();
        $pdo->exec("UPDATE users u SET u.pw_locked = 0 WHERE " . section_users_sql() . " AND u.role IN ($ph)");   // only the users shown on this page (this section's own + the ones that work for both sections)
        if ($ids) $pdo->prepare("UPDATE users u SET u.pw_locked = 1 WHERE " . section_users_sql() . " AND u.role IN ($ph) AND u.id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')')->execute($ids);
        $pdo->commit();
        flash(t('pws.saved_lock'));
    } elseif ($a === 'save_gate') { setting_set('pw_view_lock', !empty($_POST['pw_view_lock']) ? '1' : '0'); unset($_SESSION['pw_reveal']); flash(t('pwg.saved'));
    } elseif ($a === 'save_time') {
        $tm = trim($_POST['reset_time'] ?? '');
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $tm)) flash(t('cset.err_time'), 'error');
        else { setting_set('pw_reset_time', $tm); flash(t('pws.saved_time')); }
    }
    redirect('super/settings_password.php');
}

$users = $pdo->query("SELECT u.id, u.name, u.username, u.role, u.is_active, " . ($ready ? 'u.pw_locked' : '0 AS pw_locked') . ", s.name AS stall_name
                      FROM users u LEFT JOIN stalls s ON s.id = u.stall_id WHERE " . section_users_sql() . " ORDER BY s.name IS NULL, s.name, FIELD(u.role, 'super_admin', 'stall_admin', 'cash', 'stock', 'seller', 'user'), u.username")->fetchAll();
// roles that are never reset are always protected
foreach ($users as &$u) $u['fixed'] = !in_array($u['role'], RESET_ROLES, true);
unset($u);
$locked = count(array_filter($users, fn($u) => $u['fixed'] || $u['pw_locked']));
render_header(t('set.password'), 'settings');
settings_tabs('password');
?>
<h1 class="page-title"><?= e(t('set.password')) ?></h1>
<?php if (!$ready): ?><div class="alert alert-error"><?= e(t('pws.err_sql')) ?></div><?php endif; ?>

<section class="card">
  <h2>🔒 <?= e(t('pwg.set_title')) ?></h2>
  <p class="muted small"><?= e(t('pwg.set_note')) ?></p>
  <form method="post" class="form-row">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_gate">
    <label class="pw-switch"><input type="checkbox" name="pw_view_lock" value="1" <?= pw_gate_on() ? 'checked' : '' ?> <?= $ready ? '' : 'disabled' ?>><span class="pw-sw-track"></span><b><?= e(t('pwg.set_label')) ?></b></label>
    <div class="field-actions"><button class="btn btn-primary" <?= $ready ? '' : 'disabled' ?>><?= e(t('common.save')) ?></button></div>
  </form>
</section>

<section class="card">
  <h2><?= e(t('pws.time_title')) ?></h2>
  <p class="muted small"><?= e(t('pws.time_note')) ?></p>
  <form method="post" class="form-row">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_time">
    <label class="field"><span><?= e(t('pws.time')) ?></span><input type="time" name="reset_time" value="<?= e(pw_reset_time()) ?>" required <?= $ready ? '' : 'disabled' ?>></label>
    <div class="field-actions"><button class="btn btn-primary" <?= $ready ? '' : 'disabled' ?>><?= e(t('common.save')) ?></button></div>
  </form>
  <p class="muted small">🕒 <?= e(t('pws.time_now', ['time' => pw_reset_label()])) ?></p>
</section>

<section class="card">
  <h2><?= e(t('pws.lock_title')) ?> <span class="muted">(<span id="lockCnt"><?= $locked ?></span>/<?= count($users) ?>)</span></h2>
  <p class="muted small"><?= e(t('pws.lock_note')) ?></p>
  <form method="post" id="lockForm">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_lock">
    <div class="lock-tools">
      <input type="search" id="lockSearch" placeholder="<?= e(t('pws.search')) ?>" autocomplete="off">
      <button type="button" class="btn btn-outline btn-sm" id="lockAll"><?= e(t('pws.tick_all')) ?></button>
      <button type="button" class="btn btn-outline btn-sm" id="lockNone"><?= e(t('pws.tick_none')) ?></button>
    </div>
    <div class="lock-list">
    <?php $lastStall = false; foreach ($users as $u): $sn = $u['stall_name'] ?? ''; if ($lastStall !== $sn): $lastStall = $sn; ?>
      <h3 class="lock-stall"><?= e($sn !== '' ? $sn : t('pws.no_stall')) ?></h3>
    <?php endif; ?>
      <label class="lock-row <?= $u['is_active'] ? '' : 'row-off' ?>" data-s="<?= e(mb_strtolower($u['name'] . ' ' . $u['username'] . ' ' . $sn)) ?>">
        <input type="checkbox" <?= $u['fixed'] ? 'checked disabled' : 'name="protect[]" value="' . (int)$u['id'] . '" ' . ($u['pw_locked'] ? 'checked ' : '') . ($ready ? '' : 'disabled') ?>>
        <span class="lock-name"><b><?= e($u['name']) ?></b> <span class="muted mono"><?= e($u['username']) ?></span></span>
        <span class="badge"><?= e(t('role.' . $u['role'])) ?></span><?php if ($u['fixed']): ?><small class="muted"><?= e(t('pws.always')) ?></small><?php endif; ?>
        <span class="lock-state"></span>
      </label>
    <?php endforeach; ?>
    <?php if (!$users): ?><p class="muted"><?= e(t('pws.none')) ?></p><?php endif; ?>
    </div>
    <div class="form-actions"><button class="btn btn-primary" <?= $ready ? '' : 'disabled' ?>><?= e(t('pws.save_lock')) ?></button></div>
  </form>
</section>
<script>
(function(){
  var f=document.getElementById('lockForm'), cnt=document.getElementById('lockCnt');
  var boxes=function(){return [].slice.call(f.querySelectorAll('input[type=checkbox]:not(:disabled)'));};
  function upd(){var n=0;[].slice.call(f.querySelectorAll('input[type=checkbox]')).forEach(function(b){if(b.checked)n++;b.closest('.lock-row').classList.toggle('is-locked',b.checked);});cnt.textContent=n;}
  f.addEventListener('change',upd); upd();
  function vis(b){return b.closest('.lock-row').style.display!=='none';}
  document.getElementById('lockAll').onclick=function(){boxes().forEach(function(b){if(vis(b))b.checked=true;});upd();};
  document.getElementById('lockNone').onclick=function(){boxes().forEach(function(b){if(vis(b))b.checked=false;});upd();};
  document.getElementById('lockSearch').addEventListener('input',function(){var q=this.value.trim().toLowerCase();
    f.querySelectorAll('.lock-row').forEach(function(r){r.style.display=(!q||r.dataset.s.indexOf(q)>-1)?'':'none';});
    f.querySelectorAll('.lock-stall').forEach(function(h){var n=h.nextElementSibling,any=false;while(n&&n.classList.contains('lock-row')){if(n.style.display!=='none')any=true;n=n.nextElementSibling;}h.style.display=any?'':'none';});});
})();
</script>
<?php render_footer(); ?>
