<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/report.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['stall_admin', 'super_admin']);
require_once __DIR__ . '/../includes/sales_matrix.php';
require_once __DIR__ . '/../includes/cash_statement.php';
require_once __DIR__ . '/../includes/refund.php';
require_once __DIR__ . '/../includes/direct.php';
require_once __DIR__ . '/../includes/user_collect.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/item_report.php';
// Super admin: default = ALL stalls (sales sheet); picking one stall shows that stall with the detailed tables too. Stall admin: always only his own stall.
$allMode = false;
if ($me['role'] === 'super_admin') {
    if (isset($_GET['stall'])) { $_SESSION['rep_all'] = ($_GET['stall'] === 'all'); if ($_GET['stall'] === 'all') unset($_GET['stall']); }
    $allMode = $_SESSION['rep_all'] ?? true;
}
$stall = stall_ctx($me, true);
$pdo = db();
[$mFrom, $mTo] = matrix_dates($_GET);
$mIds = $allMode ? array_map('intval', $pdo->query("SELECT id FROM stalls WHERE event_id = " . ev() . " AND type = 'food' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)) : [(int)$stall['id']];
$mCat = matrix_cat($_GET);   // '' = every category that is ON
$rawCat = cat_valid((string)($_GET['cat'] ?? '')) ? (string)$_GET['cat'] : '';
$offHere = array_values(array_filter(cat_all(), function ($c) use ($mIds) { foreach ($mIds as $x) if (stall_cat_ok($x, $c) && !stall_cat_cash_on($x, $c)) return true; return false; }));   // categories that are OFF (direct collection) in the stall(s) of this report
$onNames = implode(', ', array_map('cat_name', $allMode ? cash_cats_on() : stall_cats_on((int)$stall['id'])));
$dView = $rawCat !== '' && in_array($rawCat, $offHere, true) && !($allMode ? cat_is_on($rawCat) : cat_is_on($rawCat, (int)$stall['id']));   // a direct-collection category (OFF) is picked: no items, only the totals
if (!$allMode && $rawCat === '' && direct_only((int)$stall['id'])) $dView = true;   // every category of this stall is direct: nothing to list
$dCat = $dView ? $rawCat : '';
$dRows = ($offHere && ($dView || $rawCat === '')) ? direct_summary($pdo, $mIds, $mFrom, $mTo, $dCat) : [];   // All view: the direct categories are added under the sales sheet
$itemOpts = item_options($pdo, $rawCat);
$itemSel = item_pick($pdo, $_GET['item'] ?? ''); $srcSel = matrix_src($_GET); $ctSel = matrix_ctype($_GET);
$viewSel = matrix_view($_GET);
$matrix = sales_matrix($pdo, $mIds, $mFrom, $mTo, matrix_mode($_GET), $mCat, (int)($itemSel['id'] ?? 0), $srcSel, $ctSel);
$mxQuery = http_build_query(array_filter(['date' => $_GET['date'] ?? '', 'from' => $_GET['from'] ?? '', 'to' => $_GET['to'] ?? '', 'cat' => $mCat, 'item' => (int)($itemSel['id'] ?? 0), 'src' => $srcSel === 'godown' ? 'godown' : '', 'ctype' => $ctSel === 'all' ? '' : $ctSel, 'view' => $viewSel, 'stall' => $allMode ? '' : (int)$stall['id']], fn($v) => $v !== ''));
$mxUrl = fn(string $f) => url('stall/matrix_export.php?' . $mxQuery . ($mxQuery ? '&' : '') . 'format=' . $f);
if ($allMode) {   // all stalls: the sales sheet only (the detailed tables below are per stall)
    render_header(t('rep.title'), 'orders');
    render_stall_bar($me, $stall, 'orders', true, true);
    ?>
<div class="page-head"><h1 class="page-title"><?= e(t('rep.heading')) ?></h1>
  <?= export_bar([[t('exp.excel_s'), $mxUrl('xlsx')], [t('exp.pdf_s'), $mxUrl('pdf'), true]]) ?></div>
<?= cat_chips(cat_all(), $rawCat, true, http_build_query(array_filter(['stall' => 'all', 'date' => $_GET['date'] ?? '', 'from' => $_GET['from'] ?? '', 'to' => $_GET['to'] ?? '']))) ?>
<?= matrix_view_chips($viewSel, http_build_query(array_filter(['stall' => 'all', 'cat' => $rawCat, 'date' => $_GET['date'] ?? '', 'from' => $_GET['from'] ?? '', 'to' => $_GET['to'] ?? '', 'item' => $_GET['item'] ?? ''], fn($v) => $v !== ''))) ?>
<?php if (!empty($matrix['combined'])): ?><div class="alert alert-info cat-note">ℹ️ <?= e(t('rep.combined_note', ['cats' => $matrix['combined']])) ?></div><?php endif; ?>
<form method="get" class="card filters">
  <input type="hidden" name="stall" value="all"><input type="hidden" name="cat" value="<?= e($rawCat) ?>"><input type="hidden" name="view" value="<?= e($viewSel) ?>">
  <label class="field"><span><?= e(t('rep.f_date')) ?></span><input type="date" name="date" value="<?= e($_GET['date'] ?? '') ?>"></label>
  <label class="field"><span><?= e(t('rep.from')) ?></span><input type="date" name="from" value="<?= e($mFrom) ?>"></label>
  <label class="field"><span><?= e(t('rep.to')) ?></span><input type="date" name="to" value="<?= e($mTo) ?>"></label>
  <?= item_filter_field($itemOpts, (int)($itemSel['id'] ?? 0), $srcSel, $ctSel) ?>
  <div class="field-actions"><button class="btn btn-primary"><?= e(t('common.apply')) ?></button><a class="btn btn-ghost" href="<?= e(url('stall/orders.php?stall=all')) ?>"><?= e(t('common.reset')) ?></a></div>
</form>
<?php if ($dView): render_direct_summary($dRows, matrix_period($matrix)); else: ?>
<section class="card">
  <div class="st-head"><h2><?= e(t('mx.title')) ?> <span class="muted small">· <?= e(matrix_period($matrix)) ?></span></h2></div>
  <?php if ($viewSel === 'unsold' || $viewSel === 'susp') render_flow_view($pdo, $matrix, $mIds, $viewSel, (int)($itemSel['id'] ?? 0)); else render_sales_matrix($matrix, $viewSel === 'sold'); ?>
</section>
<?php if ($dRows) render_direct_summary($dRows, matrix_period($matrix)); ?>
<?php render_free_coupons(free_coupon_report($pdo, $mIds, $mFrom, $mTo)); ?>
<section class="card">
  <h2><?= e(t('rf.report_title')) ?> <span class="muted small">· <?= e(matrix_period($matrix)) ?></span></h2>
  <?php render_refunds_table(refunds_list($pdo, $mIds, $mFrom, $mTo, 0, $mCat), true); ?>
</section>
<?php endif; ?>
<?php if (audit_ready() && !$dView) render_audit_report(audit_fetch($pdo, $mIds, $mFrom, $mTo)); ?>
<p class="muted small"><?= e(t('mx.pick_stall')) ?></p>
<p class="muted small"><?= e(t('rep.bday_note', ['time' => day_start_label()])) ?></p>
<?php if ($offHere && !$dView): ?><div class="alert alert-info cat-note">ℹ️ <?= e(t('cset.counted_diff', ['cats' => $onNames ?: '—'])) ?></div><?php endif; ?>
<?php render_footer(); exit; }

$sid = (int)$stall['id'];
// ---- cash collected by THIS stall, per business date (same period as the sales sheet) ----
$w = 'stall_id = ? AND entry_date BETWEEN ? AND ?'; $cp = [$sid, $mFrom, $mTo];
$days = [];   // date => ['r' => [round => amount], 'on' => online, 'done' => bool]
$q = $pdo->prepare("SELECT entry_date, round_no, SUM(total) s FROM cash_entries WHERE $w GROUP BY entry_date, round_no"); $q->execute($cp);
foreach ($q->fetchAll() as $r) $days[$r['entry_date']]['r'][(int)$r['round_no']] = (float)$r['s'];
$q = $pdo->prepare("SELECT entry_date, " . (online_cat_ready() ? "COALESCE(category, '')" : "''") . " cat, SUM(amount) s FROM online_collections WHERE $w GROUP BY entry_date, cat"); $q->execute($cp);
foreach ($q->fetchAll() as $r) { $days[$r['entry_date']]['on'] = ($days[$r['entry_date']]['on'] ?? 0.0) + (float)$r['s']; $days[$r['entry_date']]['onc'][(string)$r['cat']] = (float)$r['s']; }   // online money by category
$q = $pdo->prepare("SELECT entry_date FROM cash_days WHERE $w"); $q->execute($cp);
foreach ($q->fetchAll() as $r) $days[$r['entry_date']]['done'] = true;
krsort($days);
$rounds = cash_rounds_for_report($pdo, $mFrom, $mTo, $sid); $tCash = 0.0; $tOn = 0.0; $tOnC = []; $tRound = array_fill_keys(array_keys($rounds), 0.0);
foreach ($days as $d) { foreach (($d['r'] ?? []) as $n => $a) { $tRound[$n] = ($tRound[$n] ?? 0.0) + $a; $tCash += $a; } $tOn += $d['on'] ?? 0.0; foreach (($d['onc'] ?? []) as $oc => $oa) $tOnC[(string)$oc] = ($tOnC[(string)$oc] ?? 0.0) + $oa; }
$stmt = cash_statement($pdo, $mFrom, $mTo, $sid);
if (cash_role_on() && ($_GET['cash_export'] ?? '') === 'xlsx') cash_statement_xlsx($stmt, 'cash-collection-stall' . $sid . '-' . ($mFrom === $mTo ? $mFrom : $mFrom . '_to_' . $mTo) . '.xlsx');
$cashXlsx = url('stall/orders.php?' . http_build_query(array_filter(['stall' => $me['role'] === 'super_admin' ? $sid : '', 'date' => $_GET['date'] ?? '', 'from' => $_GET['from'] ?? '', 'to' => $_GET['to'] ?? '', 'cash_export' => 'xlsx'], fn($v) => $v !== '')));

render_header(t('rep.title'), 'orders');
render_stall_bar($me, $stall, 'orders', true, false);
?>
<div class="page-head"><h1 class="page-title"><?= e(t('rep.heading')) ?></h1>
  <?= export_bar(array_merge([[t('exp.excel_s'), $mxUrl('xlsx')], [t('exp.pdf_s'), $mxUrl('pdf'), true]], cash_role_on() ? [[t('exp.cash_excel'), $cashXlsx]] : [])) ?></div>
<?= cat_chips(array_values(array_unique(array_merge(stall_cats_seen($sid), array_intersect($offHere, stall_cats($sid))))), $rawCat, true, http_build_query(array_filter(['stall' => $me['role'] === 'super_admin' ? $sid : '', 'date' => $_GET['date'] ?? '', 'from' => $_GET['from'] ?? '', 'to' => $_GET['to'] ?? '']))) ?>
<?= matrix_view_chips($viewSel, http_build_query(array_filter(['stall' => $me['role'] === 'super_admin' ? $sid : '', 'cat' => $rawCat, 'date' => $_GET['date'] ?? '', 'from' => $_GET['from'] ?? '', 'to' => $_GET['to'] ?? '', 'item' => $_GET['item'] ?? ''], fn($v) => $v !== ''))) ?>
<?php if (!empty($matrix['combined'])): ?><div class="alert alert-info cat-note">ℹ️ <?= e(t('rep.combined_note', ['cats' => $matrix['combined']])) ?></div><?php endif; ?>
<form method="get" class="card filters">
  <input type="hidden" name="stall" value="<?= $sid ?>"><input type="hidden" name="cat" value="<?= e($rawCat) ?>"><input type="hidden" name="view" value="<?= e($viewSel) ?>">
  <label class="field"><span><?= e(t('rep.f_date')) ?></span><input type="date" name="date" value="<?= e($_GET['date'] ?? '') ?>"></label>
  <label class="field"><span><?= e(t('rep.from')) ?></span><input type="date" name="from" value="<?= e($mFrom) ?>"></label>
  <label class="field"><span><?= e(t('rep.to')) ?></span><input type="date" name="to" value="<?= e($mTo) ?>"></label>
  <?= item_filter_field($itemOpts, (int)($itemSel['id'] ?? 0), $srcSel, $ctSel) ?>
  <div class="field-actions"><button class="btn btn-primary"><?= e(t('common.apply')) ?></button><a class="btn btn-ghost" href="<?= e(url('stall/orders.php' . ($me['role'] === 'super_admin' ? '?stall=' . $sid : ''))) ?>"><?= e(t('common.reset')) ?></a></div>
</form>
<p class="muted small"><?= e(t('rep.bday_note', ['time' => day_start_label()])) ?></p>
<?php if ($offHere && !$dView): ?><div class="alert alert-info cat-note">ℹ️ <?= e(t('cset.counted_diff', ['cats' => $onNames ?: '—'])) ?></div><?php endif; ?>

<?php if ($dView): render_direct_summary($dRows, matrix_period($matrix)); else: ?>
<section class="card">
  <div class="st-head"><h2><?= e(t('mx.title')) ?> <span class="muted small">· <?= e(matrix_period($matrix)) ?></span></h2></div>
  <?php if ($viewSel === 'unsold' || $viewSel === 'susp') render_flow_view($pdo, $matrix, $mIds, $viewSel, (int)($itemSel['id'] ?? 0)); else render_sales_matrix($matrix, $viewSel === 'sold'); ?>
</section>
<?php if ($dRows) render_direct_summary($dRows, matrix_period($matrix)); ?>
<?php render_free_coupons(free_coupon_report($pdo, $mIds, $mFrom, $mTo)); ?>

<section class="card">
  <h2><?= e(t('rf.report_title')) ?> <span class="muted small">· <?= e(matrix_period($matrix)) ?></span></h2>
  <?php render_refunds_table(refunds_list($pdo, $mIds, $mFrom, $mTo, 0, $mCat)); ?>
</section>
<?php endif; ?>
<?php if (cash_role_on()): ?>
<h2 class="sec-title"><?= e(t('nav.cash_report')) ?> <span class="muted small">· <?= e(fmt_date(strtotime($mFrom))) ?><?= $mFrom === $mTo ? '' : ' – ' . e(fmt_date(strtotime($mTo))) ?></span></h2>
<div class="stats">
  <div class="stat stat-main"><span><?= e(t('cash.all_total')) ?></span><b><?= e(money($tCash + $tOn)) ?></b></div>
  <div class="stat"><span><?= e(t('cash.grand_total')) ?></span><b><?= e(money($tCash)) ?></b></div>
  <div class="stat"><span><?= e(t('cash.online_total')) ?></span><b><?= e(money($tOn)) ?></b></div>
  <?php if (count($tOnC) > 1 || (string)array_key_first($tOnC) !== '') echo online_cat_stats($tOnC, [], (int)$sid); ?>
</div>
<section class="card">
  <h2><?= e(t('cash.datewise')) ?></h2>
  <?php if (!$days): ?><p class="empty"><?= e(t('cash.none_period')) ?></p><?php else: ?>
  <table class="rtable">
    <thead><tr><th><?= e(t('th.date')) ?></th>
      <?php $pos = 0; foreach ($rounds as $n => $_rd): $pos++; ?><th class="num"><?= e(t('cash.round')) ?> <?= $pos ?> <span class="muted small">(<?= e(round_label($n)) ?>)</span></th><?php endforeach; ?>
      <th class="num"><?= e(t('cash.online_total')) ?></th><th class="num"><?= e(t('common.total')) ?></th><th><?= e(t('th.status')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($days as $date => $d): $dc = array_sum($d['r'] ?? []); $don = $d['on'] ?? 0.0; ?>
      <tr><td data-label="<?= e(t('th.date')) ?>"><b><?= e(fmt_date(strtotime($date))) ?></b></td>
        <?php $pos = 0; foreach ($rounds as $n => $_rd): $pos++; ?><td data-label="<?= e(t('cash.round')) ?> <?= $pos ?>" class="num"><?= isset($d['r'][$n]) ? e(money($d['r'][$n])) : '<span class="muted">—</span>' ?></td><?php endforeach; ?>
        <td data-label="<?= e(t('cash.online_total')) ?>" class="num"><?= $don > 0 ? e(money($don)) : '<span class="muted">—</span>' ?><?php foreach (($d['onc'] ?? []) as $oc => $oa): if ($oc !== '' && cat_valid($oc) && count($d['onc']) > 0): ?><div class="muted small"><?= e(t('pay.online')) ?> (<?= e(cgrp_name($sid, (string)$oc)) ?>) <?= e(money($oa)) ?></div><?php endif; endforeach; ?></td>
        <td data-label="<?= e(t('common.total')) ?>" class="num"><b><?= e(money($dc + $don)) ?></b></td>
        <td data-label="<?= e(t('th.status')) ?>"><?php if (!empty($d['done'])): ?><span class="badge b-green">✔ <?= e(t('cash.day_done')) ?></span><?php elseif (!empty($d['r'])): ?><span class="badge b-amber"><?= e(t('cash.day_not_submitted')) ?></span><?php else: ?><span class="muted">—</span><?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr class="grand-row"><td><b><?= e(t('common.total')) ?></b></td>
      <?php foreach ($rounds as $n => $_rd): ?><td class="num"><b><?= e(money($tRound[$n])) ?></b></td><?php endforeach; ?>
      <td class="num"><b><?= e(money($tOn)) ?></b></td><td class="num"><b><?= e(money($tCash + $tOn)) ?></b></td><td></td></tr></tfoot>
  </table>
  <?php endif; ?>
</section>
<section class="card">
  <div class="st-head"><h2><?= e(t('cash.st_title')) ?></h2></div>
  <?php render_cash_statement($stmt); ?>
  <p class="muted small"><?= e(t('cash.st_note')) ?></p>
</section>
<?php endif; ?>
<?php if (audit_ready() && !$dView) render_audit_report(audit_fetch($pdo, $mIds, $mFrom, $mTo)); ?>
<?php render_footer(); ?>
