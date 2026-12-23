<?php
// Super admin: settings. Cash collection rounds (add / edit / ON-OFF time lock / delete)
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/settings_ui.php';
require_login(['super_admin']);
$pdo = db();
const MAX_ROUNDS = 12;
$setReady = app_settings_ready(); $rndReady = cash_rounds_ready();
$validTime = fn($v) => (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string)$v);
/** another ACTIVE round (not $skip) already starts at this time? */
$timeTaken = function (string $hhmm, int $skip = 0): bool {
    foreach (cash_rounds() as $r) if ($r['no'] !== $skip && round_offset($r['time']) === round_offset($hhmm)) return true;
    return false;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $a = $_POST['action'] ?? '';
    try {
        if ($a === 'role_toggle') {   // Cash Collection role ON / OFF (works without the rounds table; the setting is per event)
            if (!$setReady) flash(t('cset.err_sql'), 'error');
            else { $nowOn = cash_role_on(); setting_set('cash_role_off', $nowOn ? '1' : '0'); flash(t($nowOn ? 'cr.now_off' : 'cr.now_on')); }
        } elseif (!$rndReady) {
            flash(t('cset.err_sql'), 'error');
        } elseif ($a === 'round_add') {
            $tm = trim($_POST['time'] ?? ''); $lock = !empty($_POST['lock']) ? 1 : 0;
            if (!$validTime($tm)) flash(t('cset.err_time'), 'error');
            elseif ($timeTaken($tm)) flash(t('cset.err_time_taken'), 'error');
            elseif (count(cash_rounds()) >= MAX_ROUNDS) flash(t('cset.err_max', ['n' => MAX_ROUNDS]), 'error');
            else {
                $no = (int)$pdo->query('SELECT GREATEST((SELECT COALESCE(MAX(round_no), 0) FROM event_rounds WHERE event_id = ' . ev() . '), (SELECT COALESCE(MAX(round_no), 0) FROM cash_entries WHERE stall_id IN (SELECT id FROM stalls WHERE event_id = ' . ev() . '))) + 1')->fetchColumn();   // never re-use a number that has old entries
                if ($no > 250) flash(t('cset.err_max', ['n' => MAX_ROUNDS]), 'error');
                else { $pdo->prepare('INSERT INTO event_rounds (event_id, round_no, start_time, time_lock, is_active) VALUES (' . ev() . ',?,?,?,1)')->execute([$no, $tm . ':00', $lock]); flash(t('cset.round_added')); }
            }
        } else {
            $no = (int)($_POST['no'] ?? 0); $r = cash_round($no);
            if (!$r) flash(t('cset.err_round'), 'error');
            elseif ($a === 'round_save') {
                $tm = trim($_POST['time'] ?? '');
                if (!$validTime($tm)) flash(t('cset.err_time'), 'error');
                elseif ($r['active'] && $timeTaken($tm, $no)) flash(t('cset.err_time_taken'), 'error');
                else { $pdo->prepare('UPDATE event_rounds SET start_time = ? WHERE event_id = ' . ev() . ' AND round_no = ?')->execute([$tm . ':00', $no]); flash(t('cset.saved')); }
            } elseif ($a === 'round_lock') {
                $pdo->prepare('UPDATE event_rounds SET time_lock = 1 - time_lock WHERE event_id = ' . ev() . ' AND round_no = ?')->execute([$no]); flash(t('cset.saved'));
            } elseif ($a === 'round_delete') {
                if ($r['active'] && count(cash_rounds()) <= 1) flash(t('cset.err_last'), 'error');
                else {
                    $q = $pdo->prepare('SELECT COUNT(*) FROM cash_entries WHERE round_no = ? AND stall_id IN (SELECT id FROM stalls WHERE event_id = ' . ev() . ')'); $q->execute([$no]);
                    if ((int)$q->fetchColumn() > 0) {   // has history: keep it for the reports, only take it out of use
                        $pdo->prepare('UPDATE event_rounds SET is_active = 0 WHERE event_id = ' . ev() . ' AND round_no = ?')->execute([$no]); flash(t('cset.round_archived'));
                    } else { $pdo->prepare('DELETE FROM event_rounds WHERE event_id = ' . ev() . ' AND round_no = ?')->execute([$no]); flash(t('cset.round_deleted')); }
                }
            } elseif ($a === 'round_restore') {
                if ($timeTaken($r['time'], $no)) flash(t('cset.err_time_taken'), 'error');
                elseif (count(cash_rounds()) >= MAX_ROUNDS) flash(t('cset.err_max', ['n' => MAX_ROUNDS]), 'error');
                else { $pdo->prepare('UPDATE event_rounds SET is_active = 1 WHERE event_id = ' . ev() . ' AND round_no = ?')->execute([$no]); flash(t('cset.saved')); }
            }
        }
    } catch (PDOException $e) { flash(t('cset.err_sql'), 'error'); }
    redirect('super/settings_cash.php');
}

$active = cash_rounds(); $archived = array_filter(cash_rounds_all(), fn($r) => !$r['active']);
$usedNos = [];
if ($rndReady) foreach ($pdo->query('SELECT DISTINCT round_no FROM cash_entries WHERE stall_id IN (SELECT id FROM stalls WHERE event_id = ' . ev() . ')')->fetchAll(PDO::FETCH_COLUMN) as $n) $usedNos[(int)$n] = true;
render_header(t('set.cash'), 'settings');
?>
<?php settings_tabs('cash'); ?>
<h1 class="page-title"><?= e(t('set.cash')) ?></h1>
<?php if (!$setReady || !$rndReady): ?><div class="alert alert-error"><?= e(t('cset.err_sql')) ?></div><?php endif; ?>

<?php $crOn = cash_role_on(); ?>
<section class="card">
  <h2><?= e(t('cr.title')) ?></h2>
  <form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="role_toggle">
    <button class="sw <?= $crOn ? 'sw-on' : 'sw-off' ?>" <?= $setReady ? '' : 'disabled' ?> onclick="return confirm(<?= e(json_encode(t($crOn ? 'cr.confirm_off' : 'cr.confirm_on'), JSON_UNESCAPED_UNICODE)) ?>)"><i></i><span><?= e($crOn ? t('cset.on') : t('cset.off')) ?></span></button></form>
  <p class="muted small"><?= e(t($crOn ? 'cr.on_note' : 'cr.off_note')) ?></p>
</section>

<?php if ($crOn): ?>
<section class="card">
  <h2><?= e(t('cset.rounds_title')) ?></h2>
  <p class="muted small"><?= e(t('cset.rounds_note')) ?></p>
  <table class="rtable rounds-tbl">
    <thead><tr><th>#</th><th><?= e(t('cset.start_time')) ?></th><th><?= e(t('cset.time_lock')) ?></th><th><?= e(t('cset.actions')) ?></th></tr></thead>
    <tbody>
    <?php $pos = 0; foreach ($active as $no => $r): $pos++; ?>
      <tr>
        <td data-label="#"><b><?= $pos ?></b></td>
        <td data-label="<?= e(t('cset.start_time')) ?>">
          <form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="round_save"><input type="hidden" name="no" value="<?= $no ?>">
            <input type="time" name="time" value="<?= e($r['time']) ?>" required <?= $rndReady ? '' : 'disabled' ?>> <button class="btn btn-outline btn-sm" <?= $rndReady ? '' : 'disabled' ?>><?= e(t('common.save')) ?></button></form>
        </td>
        <td data-label="<?= e(t('cset.time_lock')) ?>">
          <form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="round_lock"><input type="hidden" name="no" value="<?= $no ?>">
            <button class="sw <?= $r['lock'] ? 'sw-on' : 'sw-off' ?>" <?= $rndReady ? '' : 'disabled' ?>><i></i><span><?= e($r['lock'] ? t('cset.on') : t('cset.off')) ?></span></button></form>
          <small class="muted"><?= e($r['lock'] ? t('cset.lock_on_hint') : t('cset.lock_off_hint')) ?></small>
        </td>
        <td data-label="<?= e(t('cset.actions')) ?>" class="actions">
          <form method="post" class="inline-form" onsubmit="return confirm(<?= e(json_encode(t(isset($usedNos[$no]) ? 'cset.confirm_archive' : 'cset.confirm_delete'), JSON_UNESCAPED_UNICODE)) ?>)">
            <?= csrf_field() ?><input type="hidden" name="action" value="round_delete"><input type="hidden" name="no" value="<?= $no ?>">
            <button class="btn btn-danger btn-sm" <?= $rndReady ? '' : 'disabled' ?>><?= e(t('menu.delete')) ?></button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>

  <h3 class="sub-title"><?= e(t('cset.add_round')) ?></h3>
  <form method="post" class="form-row">
    <?= csrf_field() ?><input type="hidden" name="action" value="round_add">
    <label class="field"><span><?= e(t('cset.start_time')) ?></span><input type="time" name="time" required <?= $rndReady ? '' : 'disabled' ?>></label>
    <label class="field chk"><span><?= e(t('cset.time_lock')) ?></span><label class="chk-inline"><input type="checkbox" name="lock" value="1" checked> <?= e(t('cset.on')) ?></label></label>
    <div class="field-actions"><button class="btn btn-primary" <?= $rndReady ? '' : 'disabled' ?>><?= e(t('cset.add_round')) ?></button></div>
  </form>

  <?php if ($archived): ?>
  <h3 class="sub-title"><?= e(t('cset.archived')) ?></h3>
  <p class="muted small"><?= e(t('cset.archived_note')) ?></p>
  <table class="rtable"><tbody>
    <?php foreach ($archived as $no => $r): ?>
      <tr class="row-off"><td data-label="<?= e(t('cset.start_time')) ?>"><b><?= e(round_time_label($r['time'])) ?></b></td>
        <td class="actions"><form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="round_restore"><input type="hidden" name="no" value="<?= $no ?>">
          <button class="btn btn-outline btn-sm"><?= e(t('cset.restore')) ?></button></form></td></tr>
    <?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>
</section>
<?php else: ?><p class="muted small"><?= e(t('cr.rounds_hidden')) ?></p><?php endif; ?>
<?php if (cash_role_on()): require_once __DIR__ . '/../includes/notify_rounds.php'; ?>
<section class="card">
  <h2>🔔 <?= e(t('rpn.title')) ?></h2>
  <p class="muted small"><?= e(t('rpn.note')) ?></p>
  <p class="mono small" style="word-break:break-all">* * * * * curl -s "<?= e((isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'YOUR-SITE') . url('cron_notify.php') . '?key=' . round_push_cron_key()) ?>" &gt; /dev/null</p>
</section>
<?php endif; ?>
<?php render_footer(); ?>
