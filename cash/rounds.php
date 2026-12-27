<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/direct.php';
require_once __DIR__ . '/../includes/collect_rules.php';
require_once __DIR__ . '/../includes/cash_day.php';
$me = require_login(['cash']);
$pdo = db(); $date = business_date();
$st = $pdo->prepare("SELECT * FROM stalls WHERE id = ? AND event_id = ? AND is_active = 1"); $st->execute([(int)($_GET['stall'] ?? 0), ev()]);
$stall = $st->fetch();
if (!$stall) redirect('cash/stalls.php?type=food');
$sid = (int)$stall['id'];
[$date, $editMode] = cash_work_date($sid, (string)($_GET['date'] ?? $_POST['date'] ?? ''));   // today, or a past day the super admin allowed to edit
$dq = $date !== business_date() || $editMode ? '&date=' . $date : '';
$isFood = $stall['type'] === 'food';   // a book stall only has the Online Collection option

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'unlock') { unlock_handle($me); redirect('cash/rounds.php?stall=' . $sid . $dq); }
if ($isFood && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'day') {
    csrf_verify();
    $err = cash_date_moved((string)($_POST['date'] ?? ''), $date) ? t('cd.err_moved') : cash_day_submit($pdo, $sid, $date, (int)$me['id']);   // any day with data can be submitted, empty rounds / categories do not matter; once (again after an edit permission)
    if ($err) flash($err, 'error'); else flash(t('cash.day_submitted'));
    redirect('cash/rounds.php?stall=' . $sid . ($err ? $dq : ''));
}

$en = cash_entries_for($pdo, $sid, $date);
$day = cash_day_row($pdo, $sid, $date);
$hasData = cash_day_has_data($pdo, $sid, $date); $stCats = cash_stall_cats($sid);
$grand = 0; foreach ($en as $r) foreach ($r as $x) $grand += (float)$x['total'];
render_header($stall['name'], 'cash');
?>
<div class="page-head"><h1 class="page-title"><?= e($stall['name']) ?></h1><a class="btn btn-ghost btn-sm" href="<?= e(url('cash/stalls.php?type=' . $stall['type'])) ?>">← <?= e(t('common.back')) ?></a></div>
<p class="muted"><?= e(t('cash.business_day')) ?>: <b><?= e(fmt_date(strtotime($date))) ?></b></p>
<?php if ($editMode): ?><div class="alert alert-success">✏️ <?= e(t('cd.edit_banner')) ?></div><?php endif; ?>
<?php render_cash_edit_days(array_filter(cash_edit_days($pdo, ev(), $sid), fn($r) => !$editMode || $r['entry_date'] !== $date)); ?>
<div class="tiles tiles-3">
<?php foreach ($isFood ? cash_rounds() : [] as $n => $rd):
    $lock = $rd['lock']; $state = $editMode ? 'open' : round_state($date, $n); $cnt = count(array_intersect_key($en[$n] ?? [], array_flip($stCats))); $total = 0; foreach ($en[$n] ?? [] as $x) $total += (float)$x['total'];
    $full = $stCats && $cnt === count($stCats); [$ws, $we] = round_window($date, $n);
    $open = ($state === 'open' && !$day) || $editMode; ?>
  <?php if ($state === 'upcoming' && !$cnt): ?>
    <div class="tile tile-locked"><span class="tile-ico">🔒</span><b><?= e(round_label($n)) ?> <?= e(t('cash.round')) ?></b><small><?= e(t('cash.starts_at', ['time' => date('g:i A', $ws)])) ?></small></div>
  <?php else: ?>
    <a class="tile <?= $open ? 'tile-open' : '' ?> <?= $full ? 'tile-done' : '' ?>" href="<?= e(url('cash/round.php?stall=' . $sid . '&r=' . $n . $dq)) ?>">
      <span class="tile-ico"><?= $full ? '✅' : ($open ? '🟢' : '⏱️') ?></span><b><?= e(round_label($n)) ?> <?= e(t('cash.round')) ?></b>
      <small><?= e(t('cash.state_' . $state)) ?> · <?= e(t('cash.progress', ['n' => $cnt, 'total' => count($stCats)])) ?></small>
      <?php if ($cnt): ?><small class="tile-amt"><?= e(money($total)) ?></small><?php endif; ?>
      <?php if ($state === 'open' && $lock): ?><small><?= e(t('cash.closes_at', ['time' => date('g:i A', $we)])) ?></small><?php endif; ?>
    </a>
  <?php endif; ?>
<?php endforeach; ?>
  <a class="tile tile-online" href="<?= e(url('cash/online.php?stall=' . $sid . $dq)) ?>"><span class="tile-ico">💳</span><b><?= e(t('cash.online_title')) ?></b><small><?= e(t('cash.online_sub')) ?></small></a>
</div>

<?php if ($isFood && unlock_ready()): $sc = stall_collected($pdo, $sid, $date); ?>
<section class="card">
  <h2><?= e(t('mc.stall_box')) ?> <span class="muted small">· <?= e(fmt_date(strtotime($date))) ?></span></h2>
  <div class="stats"><div class="stat"><span><?= e(t('pay.cash')) ?></span><b><?= e(money($sc['cash'])) ?></b></div><div class="stat"><span><?= e(t('pay.online')) ?></span><b><?= e(money($sc['online'])) ?></b></div></div>
  <div class="unlock-row"><span class="muted small"><?= e(t('mc.edit_hint')) ?></span> <?php unlock_buttons($sid, $date, 'cash/rounds.php?stall=' . $sid . $dq); ?></div>
</section>
<?php endif; ?>
<?php if ($isFood): ?>
<section class="card day-box">
  <h2><?= e(t('cash.day_total')) ?>: <?= e(money($grand)) ?></h2>
  <?php if ($day && !$editMode): ?>
    <p><span class="badge b-green">✔ <?= e(t('cash.day_done')) ?></span> <span class="muted small"><?= e(t('cash.day_done_at', ['at' => fmt_dt(strtotime($day['submitted_at']))])) ?></span><?= !empty($day['edit_count']) ? ' <span class="badge b-amber">' . e(t('cd.edited_n', ['n' => (int)$day['edit_count']])) . '</span>' : '' ?></p>
    <p class="muted small"><?= e(t('cd.locked_note')) ?></p>
  <?php elseif ($hasData): ?>
    <form method="post" onsubmit="return confirm(<?= e(json_encode(t('cash.confirm_day'), JSON_UNESCAPED_UNICODE)) ?>)">
      <?= csrf_field() ?><input type="hidden" name="action" value="day"><input type="hidden" name="date" value="<?= e($date) ?>">
      <button class="btn btn-success btn-lg"><?= e(t($editMode ? 'cd.submit_again' : 'cash.day_submit')) ?></button>
    </form>
    <p class="muted small"><?= e(t($editMode ? 'cd.edit_note' : 'cd.day_note')) ?></p>
  <?php else: ?>
    <p class="muted"><?= e(t('cash.day_waiting')) ?></p>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php render_footer(); ?>
