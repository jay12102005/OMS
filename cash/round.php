<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/cash_day.php';
require_login(['cash']);
$pdo = db();
$st = $pdo->prepare("SELECT * FROM stalls WHERE id = ? AND event_id = ? AND type = 'food' AND is_active = 1"); $st->execute([(int)($_GET['stall'] ?? 0), ev()]);
$stall = $st->fetch();
$n = (int)($_GET['r'] ?? 0);
if (!$stall || !cash_round($n)) redirect('cash/stalls.php?type=food');
$sid = (int)$stall['id']; $rd = cash_round($n);
[$date, $edit] = cash_work_date($sid, (string)($_GET['date'] ?? ''));
$dq = $edit ? '&date=' . $date : '';
$state = $edit ? 'open' : round_state($date, $n); [$ws, $we] = round_window($date, $n);
if ($state === 'upcoming') { flash(t('cash.starts_at', ['time' => date('g:i A', $ws)]), 'error'); redirect('cash/rounds.php?stall=' . $sid . $dq); }
$en = cash_entries_for($pdo, $sid, $date)[$n] ?? [];
$day = cash_day_row($pdo, $sid, $date);
render_header(round_label($n) . ' ' . t('cash.round'), 'cash');
?>
<div class="page-head"><h1 class="page-title"><?= e($stall['name']) ?> · <?= e(round_label($n)) ?> <?= e(t('cash.round')) ?></h1>
  <a class="btn btn-ghost btn-sm" href="<?= e(url('cash/rounds.php?stall=' . $sid . $dq)) ?>">← <?= e(t('common.back')) ?></a></div>
<?php if ($edit): ?>
  <div class="alert alert-success">✏️ <?= e(t('cd.edit_banner')) ?> · <?= e(fmt_date(strtotime($date))) ?></div>
<?php elseif ($state === 'open' && !$day): ?>
  <div class="alert alert-success"><?= e(t('cash.state_open')) ?><?= $rd['lock'] ? ' · ' . e(t('cash.closes_at', ['time' => date('g:i A', $we)])) : ' · ' . e(t('cash.any_time')) ?></div>
<?php else: ?>
  <div class="alert alert-error"><?= e($day ? t('cash.day_done') : t('cash.round_closed')) ?></div>
<?php endif; ?>
<div class="tiles tiles-3">
<?php foreach (cash_stall_cats($sid) as $c): $row = $en[$c] ?? null; $can = ($state === 'open' && !$day && !$row) || $edit; ?>
  <?php if (!$row && !$can): ?>
    <div class="tile tile-locked"><span class="tile-ico">⛔</span><b><?= e(cgrp_name($sid, $c)) ?></b><small><?= e(t('cash.missed')) ?></small></div>
  <?php else: ?>
    <a class="tile <?= $row ? 'tile-done' : 'tile-open' ?>" href="<?= e(url('cash/entry.php?stall=' . $sid . '&r=' . $n . '&cat=' . $c . $dq)) ?>">
      <span class="tile-ico"><?= $row ? '✅' : '💵' ?></span><b><?= e(cgrp_name($sid, $c)) ?></b>
      <small><?= $row ? e(t('cash.submitted')) : e(t('cash.pending_entry')) ?></small>
      <?php if ($row): ?><small class="tile-amt"><?= e(money($row['total'])) ?></small><?php endif; ?>
    </a>
  <?php endif; ?>
<?php endforeach; ?>
</div>
<?php render_footer(); ?>
