<?php
// Online collection: pick a stall -> pick a date.
//   Food stall: the stall admin's online figure (from the users + direct collection) comes in automatically; the cash person types HIS figure and it has to match, so nothing is typed twice.
//   If they differ, the cash person presses Edit - the stall admin can then correct his figure once. Book stall (no stall admin figure): the amount is typed twice, as before.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/cash.php';
require_once __DIR__ . '/../includes/direct.php';
require_once __DIR__ . '/../includes/collect_rules.php';
require_once __DIR__ . '/../includes/cash_day.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['cash']);
$pdo = db();
$st = $pdo->prepare('SELECT * FROM stalls WHERE id = ? AND event_id = ? AND is_active = 1'); $st->execute([(int)($_GET['stall'] ?? $_POST['stall'] ?? 0), ev()]);
$stall = $st->fetch();
if (!$stall) redirect('cash/stalls.php?type=food');
$sid = (int)$stall['id'];
$valid = fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d) && strtotime($d) !== false && date('Y-m-d', strtotime($d)) === $d;
$date = $valid($_GET['date'] ?? $_POST['date'] ?? '') ? ($_GET['date'] ?? $_POST['date']) : '';
$catOn = $stall['type'] === 'food' && online_cat_ready();   // online money is recorded per category (food stalls)
$cats = $catOn ? cash_stall_cats($sid) : [];
$cat = (string)($_GET['cat'] ?? $_POST['cat'] ?? ''); if (!in_array($cat, $cats, true)) $cat = '';
$self = 'cash/online.php?stall=' . $sid;

$isFood = $stall['type'] === 'food';
$auto = 0.0; $have = 0.0; $left = 0.0;   // stall admin's online figure (of the chosen category), already recorded by the cash person, still to record
$figs = [];   // category => [auto, have] for the category chips
if ($date && $isFood && (!$catOn || $cats)) {
    if ($catOn) foreach ($cats as $c) { $q = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM online_collections WHERE stall_id = ? AND entry_date = ? AND category IN (' . implode(',', array_fill(0, count(cgrp_cats($sid, $c)), '?')) . ')'); $q->execute(array_merge([$sid, $date], cgrp_cats($sid, $c))); $figs[$c] = [stall_collected($pdo, $sid, $date, $c)['online'], (float)$q->fetchColumn()]; }
    if ($catOn && $cat !== '') { [$auto, $have] = $figs[$cat]; }
    elseif (!$catOn) {
        $auto = stall_collected($pdo, $sid, $date)['online'];
        $q = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM online_collections WHERE stall_id = ? AND entry_date = ?'); $q->execute([$sid, $date]); $have = (float)$q->fetchColumn();
    }
    $left = round($auto - $have, 2);
}
$selNeeded = $isFood && $catOn && $cat === '';   // a food stall: pick the category first
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'unlock') { unlock_handle($me); redirect($self . ($date ? '&date=' . $date : '') . ($cat !== '' ? '&cat=' . $cat : '')); }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if ($isFood && $date) $_POST['amount'] = number_format(max(0, $left), 2, '.', '');   // the stall admin's figure is not typed: it is taken from the system
    $a = trim((string)($_POST['amount'] ?? '')); $b = trim((string)($_POST['amount2'] ?? ''));
    $okFmt = fn($v) => (bool)preg_match('/^\d{1,9}(\.\d{1,2})?$/', $v);
    if (!$date) flash(t('cash.err_online_date'), 'error');
    elseif ($selNeeded) flash(t('mc.err_pick_cat'), 'error');
    elseif ($isFood && $left <= 0) flash(t('mc.none_left'), 'error');
    elseif (!$okFmt($a) || (float)$a <= 0) flash(t('cash.err_online_amount'), 'error');
    elseif (!$okFmt($b) || abs((float)$a - (float)$b) > 0.001) flash(t('cash.online_mismatch'), 'error');
    else {
        if ($catOn) $pdo->prepare('INSERT INTO online_collections (stall_id, category, entry_date, amount, submitted_by) VALUES (?,?,?,?,?)')->execute([$sid, $cat, $date, number_format((float)$a, 2, '.', ''), $me['id']]);
        else $pdo->prepare('INSERT INTO online_collections (stall_id, entry_date, amount, submitted_by) VALUES (?,?,?,?)')->execute([$sid, $date, number_format((float)$a, 2, '.', ''), $me['id']]);
        flash(t('cash.online_added', ['amt' => money($a), 'date' => fmt_date(strtotime($date))]));
    }
    redirect($self . ($date ? '&date=' . $date : '') . ($cat !== '' ? '&cat=' . $cat : ''));
}

$entries = []; $dayTotal = 0.0;
if ($date) {
    $q = $pdo->prepare('SELECT * FROM online_collections WHERE stall_id = ? AND entry_date = ?' . ($catOn && $cat !== '' ? ' AND category = ' . $pdo->quote($cat) : '') . ' ORDER BY id'); $q->execute([$sid, $date]); $entries = $q->fetchAll();
    foreach ($entries as $r) $dayTotal += (float)$r['amount'];
}
render_header(t('cash.online_title'), 'cash');
?>
<div class="page-head"><h1 class="page-title"><?= e($stall['name']) ?> · <?= e(t('cash.online_title')) ?></h1>
  <a class="btn btn-ghost btn-sm" href="<?= e(url('cash/rounds.php?stall=' . $sid . ($date && cash_work_date($sid, $date)[1] ? '&date=' . $date : ''))) ?>">← <?= e(t('common.back')) ?></a></div>

<form method="get" class="card filters">
  <input type="hidden" name="stall" value="<?= $sid ?>">
  <label class="field"><span><?= e(t('cash.online_pick_date')) ?></span><input type="date" name="date" required value="<?= e($date) ?>"></label>
  <div class="field-actions"><button class="btn btn-primary"><?= e(t('cash.online_next')) ?></button></div>
</form>

<?php if ($date && $catOn): ?>
<section class="card">
  <h2><?= e(t('mc.pick_cat')) ?></h2>
  <nav class="cat-tabs">
  <?php foreach ($cats as $c): [$fa, $fh] = $figs[$c] ?? [0, 0]; $pend = round($fa - $fh, 2); ?>
    <a href="<?= e(url('cash/online.php?stall=' . $sid . '&date=' . $date . '&cat=' . $c)) ?>" class="<?= $cat === $c ? 'on' : '' ?> <?= cat_is_on($c) ? '' : 'off' ?>"><?= e(cgrp_name($sid, $c, true)) ?> <small><?= e(money($fh)) ?> / <?= e(money($fa)) ?></small><?= $pend > 0 ? ' <span class="badge b-amber">' . e(money($pend)) . '</span>' : '' ?></a>
  <?php endforeach; ?>
  </nav>
  <?php if ($selNeeded): ?><p class="muted small"><?= e(t('mc.pick_cat_hint')) ?></p><?php endif; ?>
</section>
<?php endif; ?>

<?php if ($date && !$selNeeded): ?>
<section class="card" id="onlineBox" data-date="<?= e(fmt_date(strtotime($date))) ?>">
  <h2><?= e(fmt_date(strtotime($date))) ?><?= $catOn && $cat !== '' ? ' · ' . e(cgrp_name($sid, $cat, true)) : '' ?></h2>
  <?php if ($isFood): ?>
  <div class="stats">
    <div class="stat"><span><?= e(t('mc.stall_total')) ?></span><b><?= e(money($auto)) ?></b></div>
    <div class="stat"><span><?= e(t('mc.recorded')) ?></span><b><?= e(money($have)) ?></b></div>
    <div class="stat stat-main"><span><?= e(t('mc.pending')) ?></span><b><?= e(money(max(0, $left))) ?></b></div>
  </div>
  <p class="muted small"><?= e(t($auto <= 0 ? 'mc.no_stall_fig' : ($left > 0 ? 'mc.type_yours' : 'mc.all_recorded'))) ?></p>
  <div class="unlock-row"><span class="muted small"><?= e(t('mc.edit_hint')) ?></span> <?php unlock_buttons($sid, $date, 'cash/online.php?stall=' . $sid . '&date=' . $date . ($cat !== '' ? '&cat=' . $cat : ''), $catOn ? ['online:' . $cat] : ['online']); ?></div>
  <?php endif; ?>
  <?php if (!$isFood || $left > 0): ?>
  <form method="post" id="onlineForm" autocomplete="off">
    <?= csrf_field() ?><input type="hidden" name="stall" value="<?= $sid ?>"><input type="hidden" name="date" value="<?= e($date) ?>"><input type="hidden" name="cat" value="<?= e($cat) ?>">
    <div class="form-row">
      <?php if ($isFood): ?>
      <label class="field"><span><?= e(t('mc.stall_fig')) ?> (<?= e(cur_sym()) ?>)</span><input id="oAmt" required readonly value="<?= e(number_format(max(0, $left), 2, '.', '')) ?>"></label>
      <label class="field"><span><?= e(t('mc.my_fig')) ?> (<?= e(cur_sym()) ?>)</span><input id="oAmt2" name="amount2" required inputmode="decimal" pattern="\d{1,9}(\.\d{1,2})?" placeholder="0.00" <?= $left > 0 ? '' : 'disabled' ?>></label>
      <?php else: ?>
      <label class="field"><span><?= e(t('cash.online_amount', ['cur' => cur_sym()])) ?></span><input id="oAmt" name="amount" required inputmode="decimal" pattern="\d{1,9}(\.\d{1,2})?" placeholder="0.00"></label>
      <label class="field"><span><?= e(t('cash.online_confirm')) ?></span><input id="oAmt2" name="amount2" required inputmode="decimal" pattern="\d{1,9}(\.\d{1,2})?" placeholder="0.00" disabled></label>
      <?php endif; ?>
    </div>
    <p id="oMsg" class="muted small"></p>
    <div class="field-actions"><button id="oBtn" class="btn btn-success btn-lg" disabled><?= e(t('cash.online_submit')) ?></button></div>
  </form>
  <?php endif; ?>
  <p class="muted small"><?= e(t($isFood ? 'mc.online_note' : 'cash.online_note')) ?></p>
</section>

<section class="card">
  <h2><?= e(t('cash.online_entries')) ?> · <?= e(money($dayTotal)) ?></h2>
  <?php if (!$entries): ?><p class="empty"><?= e(t('cash.online_no_entries')) ?></p><?php else: ?>
  <table class="rtable"><thead><tr><th>#</th><th><?= e(t('cash.online_added_at')) ?></th><th class="num"><?= e(t('th.amount')) ?></th></tr></thead><tbody>
  <?php foreach ($entries as $n => $r): ?>
    <tr><td data-label="#"><?= $n + 1 ?></td><td data-label="<?= e(t('cash.online_added_at')) ?>"><?= e(fmt_dt(strtotime($r['submitted_at']))) ?></td><td data-label="<?= e(t('th.amount')) ?>" class="num"><b><?= e(money($r['amount'])) ?></b></td></tr>
  <?php endforeach; ?></tbody>
  <tfoot><tr class="grand-row"><td colspan="2"><b><?= e(t('cash.online_total_day')) ?></b></td><td class="num"><b><?= e(money($dayTotal)) ?></b></td></tr></tfoot></table>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php render_footer(['online.js'], ['mismatch' => t('cash.online_mismatch'), 'match' => t('cash.online_match'), 'dlg' => t('cash.online_confirm_dlg')]); ?>
