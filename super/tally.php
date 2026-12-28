<?php
// Super admin: tally of the money. For every stall and date range:
//   (1) Cash Collection Report (the cash person's rounds + online entries)   vs   (2) money collected from the order takers by the stall admin   [vs the value of their orders]
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/cash.php';
require_once __DIR__ . '/../includes/user_collect.php';
require_once __DIR__ . '/../includes/direct.php';
require_once __DIR__ . '/../includes/tally_data.php';
require_once __DIR__ . '/../includes/report_ir.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['super_admin']);
$pdo = db(); $today = business_date();
$valid = fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d) && strtotime($d) !== false && date('Y-m-d', strtotime($d)) === $d;
$from = $valid($_GET['from'] ?? '') ? $_GET['from'] : $today;
$to   = $valid($_GET['to'] ?? '') ? $_GET['to'] : max($today, $from);
if ($to < $from) $to = $from;
$one = $valid($_GET['date'] ?? '') ? $_GET['date'] : '';
if ($one) { $from = $to = $one; }

$cat = cat_valid((string)($_GET['cat'] ?? '')) ? (string)$_GET['cat'] : '';   // '' = every category, ON or OFF
extract(tally_data($pdo, $from, $to, $cat));
$ex = (string)($_GET['export'] ?? '');
if ($ex === 'xlsx') ir_xlsx_download([mb_substr(t('nav.tally'), 0, 31) => ir_tally_tables($pdo, $from, $to, $cat)], 'cash-tally-' . ($from === $to ? $from : $from . '_to_' . $to) . '.xlsx');
if ($ex === 'pdf') ir_print_html(t('nav.tally'), ir_period($from, $to), ir_tally_tables($pdo, $from, $to, $cat), 'cash-tally_' . ($from === $to ? $from : $from . '_to_' . $to) . ($cat !== '' ? '_' . str_replace(',', '-', $cat) : ''));
// Which reports to look at: Orders / Stall admin (money collected from the Coupon Cashiers + direct) / Cash collection (the cash person). All = the full page below; fewer = only those and the differences between them.
$srcAll = $on ? ['o', 's', 'c'] : ['o', 's'];
$srcSel = array_values(array_intersect($srcAll, array_filter(explode(',', (string)($_GET['src'] ?? '')))));
if (!$srcSel) $srcSel = $srcAll;
$custom = count($srcSel) < count($srcAll);
$srcQ = $custom ? implode(',', $srcSel) : '';
$srcKeys = ['o' => ['oc', 'oo', 'tally.src_o'], 's' => ['cc', 'co', 'tally.src_s'], 'c' => ['rc', 'ro', 'tally.src_c']];
$srcPairs = [['o', 's', 'tally.pair_os'], ['s', 'c', 'tally.pair_sc'], ['o', 'c', 'tally.pair_oc']];   // difference = the later one minus the earlier one (collected - orders)
$exq = http_build_query(array_filter(['from' => $from, 'to' => $to, 'cat' => $cat], fn($v) => $v !== ''));
render_header(t('nav.tally'), 'tally');
?>
<div class="page-head"><h1 class="page-title"><?= e(t('nav.tally')) ?></h1>
  <?= export_bar([['Excel', url('super/tally.php') . '?' . $exq . '&export=xlsx'], ['PDF', url('super/tally.php') . '?' . $exq . '&export=pdf', true]]) ?></div>
<?= cat_chips(cat_all(), $cat, true, http_build_query(array_filter(['date' => $one, 'from' => $_GET['from'] ?? '', 'to' => $_GET['to'] ?? '', 'src' => $srcQ]))) ?>
<nav class="cat-tabs src-tabs" aria-label="<?= e(t('tally.src_title')) ?>"><span class="muted small"><?= e(t('tally.src_title')) ?>:</span>
  <?php foreach ($srcAll as $k): $isOn = in_array($k, $srcSel, true); $nx = $isOn ? array_values(array_diff($srcSel, [$k])) : array_values(array_intersect($srcAll, array_merge($srcSel, [$k]))); if (!$nx) $nx = $srcSel; if (count($nx) === count($srcAll)) $nx = [];
        $lnk = '?' . http_build_query(array_filter(['cat' => $cat, 'date' => $one, 'from' => $_GET['from'] ?? '', 'to' => $_GET['to'] ?? '', 'src' => implode(',', $nx)], fn($v) => $v !== '')); ?>
  <a href="<?= e($lnk) ?>" class="<?= $isOn ? 'on' : '' ?>"><?= $isOn ? '✔ ' : '' ?><?= e(t($srcKeys[$k][2])) ?></a>
  <?php endforeach; ?>
  <?php if ($custom): ?><a href="?<?= e(http_build_query(array_filter(['cat' => $cat, 'date' => $one, 'from' => $_GET['from'] ?? '', 'to' => $_GET['to'] ?? '']))) ?>"><?= e(t('tally.src_all')) ?></a><?php endif; ?>
</nav>
<?php if ($cat !== ''): ?><p class="muted small">ℹ️ <?= e(t('cat.online_note')) ?></p><?php endif; ?>
<form method="get" class="card filters"><input type="hidden" name="cat" value="<?= e($cat) ?>"><?php if ($custom): ?><input type="hidden" name="src" value="<?= e($srcQ) ?>"><?php endif; ?>
  <label class="field"><span><?= e(t('rep.f_date')) ?></span><input type="date" name="date" value="<?= e($one) ?>"></label>
  <label class="field"><span><?= e(t('rep.from')) ?></span><input type="date" name="from" value="<?= e($from) ?>"></label>
  <label class="field"><span><?= e(t('rep.to')) ?></span><input type="date" name="to" value="<?= e($to) ?>"></label>
  <div class="field-actions"><button class="btn btn-primary"><?= e(t('common.apply')) ?></button><a class="btn btn-ghost" href="<?= e(url('super/tally.php')) ?>"><?= e(t('common.reset')) ?></a></div>
</form>
<p class="muted small"><?= e(t($on ? 'tally.note' : 'tally.note_off')) ?> · <b><?= e(fmt_date(strtotime($from))) ?><?= $from === $to ? '' : ' – ' . e(fmt_date(strtotime($to))) ?></b></p>

<?php if ($custom):
  $pairs = array_values(array_filter($srcPairs, fn($p) => in_array($p[0], $srcSel, true) && in_array($p[1], $srcSel, true)));
  $sumOf = fn(array $x, string $k, string $m) => $m === 'c' ? (float)$x[$srcKeys[$k][0]] : ($m === 'o' ? (float)$x[$srcKeys[$k][1]] : (float)$x[$srcKeys[$k][0]] + (float)$x[$srcKeys[$k][1]]); ?>
<div class="stats">
  <?php foreach ($srcSel as $k): ?><div class="stat"><span><?= e(t($srcKeys[$k][2])) ?></span><b><?= e(money($sumOf($T, $k, 't'))) ?></b></div><?php endforeach; ?>
  <?php foreach ($pairs as [$a, $b, $lb]): ?><div class="stat stat-main"><span><?= e(t($lb)) ?></span><b><?= uc_diff_badge($sumOf($T, $b, 't') - $sumOf($T, $a, 't')) ?></b></div><?php endforeach; ?>
</div>
<section class="card">
  <h2><?= e(t('tally.by_stall')) ?></h2>
  <?php if (!$lines): ?><p class="empty"><?= e(t('tally.none')) ?></p><?php else: ?>
  <div class="st-wrap"><table class="rtable">
    <thead><tr><th><?= e(t('common.stall')) ?></th><th></th>
      <?php foreach ($srcSel as $k): ?><th class="num"><?= e(t($srcKeys[$k][2])) ?></th><?php endforeach; ?>
      <?php foreach ($pairs as [$a, $b, $lb]): ?><th><?= e(t($lb)) ?></th><?php endforeach; ?></tr></thead>
    <tbody>
    <?php foreach ($lines as $l): foreach (['c' => 'pay.cash', 'o' => 'pay.online', 't' => 'common.total'] as $m => $ml): ?>
      <tr<?= $m === 't' ? ' class="grand-row"' : '' ?>>
        <?php if ($m === 'c'): ?><td data-label="<?= e(t('common.stall')) ?>" rowspan="3"><b><?= e($l['s']['name']) ?></b></td><?php endif; ?>
        <td><?= $m === 't' ? '<b>' . e(t($ml)) . '</b>' : e(t($ml)) ?></td>
        <?php foreach ($srcSel as $k): ?><td data-label="<?= e(t($srcKeys[$k][2])) ?>" class="num"><?= $m === 't' ? '<b>' : '' ?><?= e(money($sumOf($l, $k, $m))) ?><?= $m === 't' ? '</b>' : '' ?></td><?php endforeach; ?>
        <?php foreach ($pairs as [$a, $b, $lb]): ?><td data-label="<?= e(t($lb)) ?>"><?= uc_diff_badge($sumOf($l, $b, $m) - $sumOf($l, $a, $m)) ?></td><?php endforeach; ?></tr>
    <?php endforeach; endforeach; ?>
    </tbody>
    <tfoot><tr class="grand-row"><td colspan="2"><b><?= e(t('tally.grand')) ?></b></td>
      <?php foreach ($srcSel as $k): ?><td class="num"><b><?= e(money($sumOf($T, $k, 't'))) ?></b></td><?php endforeach; ?>
      <?php foreach ($pairs as [$a, $b, $lb]): ?><td><?= uc_diff_badge($sumOf($T, $b, 't') - $sumOf($T, $a, 't')) ?></td><?php endforeach; ?></tr></tfoot>
  </table></div>
  <p class="muted small"><?= e(t('tally.src_note')) ?></p>
  <?php endif; ?>
</section>
<?php render_footer(); exit; endif; ?>

<?php if (!$on): ?>
<div class="stats">
  <div class="stat"><span><?= e(t('tally.users_total')) ?></span><b><?= e(money($T['cc'] + $T['co'])) ?></b></div>
  <div class="stat"><span><?= e(t('tally.orders_total')) ?></span><b><?= e(money($T['oc'] + $T['oo'])) ?></b></div>
  <div class="stat stat-main"><span><?= e(t('uc.difference')) ?></span><b><?= uc_diff_badge($T['cc'] + $T['co'] - $T['oc'] - $T['oo']) ?></b></div>
<?php else: ?>
<div class="stats">
  <div class="stat"><span><?= e(t('tally.report_total')) ?></span><b><?= e(money($T['rc'] + $T['ro'])) ?></b></div>
  <div class="stat"><span><?= e(t('tally.users_total')) ?></span><b><?= e(money($T['cc'] + $T['co'])) ?></b></div>
  <div class="stat stat-main"><span><?= e(t('uc.difference')) ?></span><b><?= uc_diff_badge($T['rc'] + $T['ro'] - $T['cc'] - $T['co']) ?></b></div>
  <div class="stat"><span><?= e(t('tally.orders_total')) ?></span><b><?= e(money($T['oc'] + $T['oo'])) ?></b></div>
<?php endif; ?>
</div>

<?php if (!$on): ?>
<section class="card">
  <h2><?= e(t('tally.by_stall')) ?></h2>
  <?php if (!$lines): ?><p class="empty"><?= e(t('tally.none')) ?></p><?php else: ?>
  <div class="st-wrap"><table class="rtable">
    <thead><tr><th><?= e(t('common.stall')) ?></th><th></th><th class="num"><?= e(t('tally.users_col')) ?></th><th class="num"><?= e(t('tally.orders_col')) ?></th><th><?= e(t('uc.difference')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($lines as $l): $orows = $l['onc'] ?: ['' => ['c' => $l['co'], 'o' => $l['oo']]]; ksort($orows); ?>
      <tr><td data-label="<?= e(t('common.stall')) ?>" rowspan="<?= 2 + count($orows) ?>"><b><?= e($l['s']['name']) ?></b></td>
        <td><?= e(t('pay.cash')) ?></td><td data-label="<?= e(t('tally.users_col')) ?>" class="num"><?= e(money($l['cc'])) ?></td><td data-label="<?= e(t('tally.orders_col')) ?>" class="num"><?= e(money($l['oc'])) ?></td><td data-label="<?= e(t('uc.difference')) ?>"><?= uc_diff_badge($l['cc'] - $l['oc']) ?></td></tr>
      <?php foreach ($orows as $oc => $v): $vc = $v['c'] ?? 0; $vo = $v['o'] ?? 0; ?>
      <tr><td><?= e(t('pay.online')) ?><?= $oc !== '' && cat_valid((string)$oc) ? ' (' . e(cgrp_name((int)$l['s']['id'], (string)$oc)) . ')' : '' ?></td><td data-label="<?= e(t('tally.users_col')) ?>" class="num"><?= e(money($vc)) ?></td><td data-label="<?= e(t('tally.orders_col')) ?>" class="num"><?= e(money($vo)) ?></td><td data-label="<?= e(t('uc.difference')) ?>"><?= uc_diff_badge($vc - $vo) ?></td></tr>
      <?php endforeach; ?>
      <tr class="grand-row"><td><b><?= e(t('common.total')) ?></b></td><td class="num"><b><?= e(money($l['cc'] + $l['co'])) ?></b></td><td class="num"><b><?= e(money($l['oc'] + $l['oo'])) ?></b></td><td><?= uc_diff_badge($l['cc'] + $l['co'] - $l['oc'] - $l['oo']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr class="grand-row"><td colspan="2"><b><?= e(t('tally.grand')) ?></b></td><td class="num"><b><?= e(money($T['cc'] + $T['co'])) ?></b></td><td class="num"><b><?= e(money($T['oc'] + $T['oo'])) ?></b></td><td><?= uc_diff_badge($T['cc'] + $T['co'] - $T['oc'] - $T['oo']) ?></td></tr></tfoot>
  </table></div>
  <p class="muted small"><?= e(t('tally.diff_note_off')) ?></p>
  <?php endif; ?>
</section>
<?php else: ?>
<section class="card">
  <h2><?= e(t('tally.by_stall')) ?></h2>
  <?php if (!$lines): ?><p class="empty"><?= e(t('tally.none')) ?></p><?php else: ?>
  <div class="st-wrap"><table class="rtable">
    <thead><tr><th><?= e(t('common.stall')) ?></th><th></th><th class="num"><?= e(t('tally.report_col')) ?></th><th class="num"><?= e(t('tally.users_col')) ?></th><th><?= e(t('uc.difference')) ?></th><th class="num"><?= e(t('tally.orders_col')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($lines as $l): ?>
      <tr><td data-label="<?= e(t('common.stall')) ?>" rowspan="<?= 2 + max(1, count($l['onc'])) ?>"><b><?= e($l['s']['name']) ?></b></td>
        <td data-label=""><?= e(t('pay.cash')) ?></td><td data-label="<?= e(t('tally.report_col')) ?>" class="num"><?= e(money($l['rc'])) ?></td><td data-label="<?= e(t('tally.users_col')) ?>" class="num"><?= e(money($l['cc'])) ?></td><td data-label="<?= e(t('uc.difference')) ?>"><?= uc_diff_badge($l['rc'] - $l['cc']) ?></td><td data-label="<?= e(t('tally.orders_col')) ?>" class="num"><?= e(money($l['oc'])) ?></td></tr>
      <?php $orows = $l['onc'] ?: ['' => ['r' => $l['ro'], 'c' => $l['co'], 'o' => $l['oo']]]; ksort($orows); foreach ($orows as $oc => $v): $vr = $v['r'] ?? 0; $vc = $v['c'] ?? 0; $vo = $v['o'] ?? 0; ?>
      <tr><td data-label=""><?= e(t('pay.online')) ?><?= $oc !== '' && cat_valid((string)$oc) ? ' (' . e(cgrp_name((int)$l['s']['id'], (string)$oc)) . ')' : '' ?></td><td data-label="<?= e(t('tally.report_col')) ?>" class="num"><?= e(money($vr)) ?></td><td data-label="<?= e(t('tally.users_col')) ?>" class="num"><?= e(money($vc)) ?></td><td data-label="<?= e(t('uc.difference')) ?>"><?= uc_diff_badge($vr - $vc) ?></td><td data-label="<?= e(t('tally.orders_col')) ?>" class="num"><?= e(money($vo)) ?></td></tr>
      <?php endforeach; ?>
      <tr class="grand-row"><td><b><?= e(t('common.total')) ?></b></td><td class="num" data-label="<?= e(t('tally.report_col')) ?>"><b><?= e(money($l['rc'] + $l['ro'])) ?></b></td><td class="num" data-label="<?= e(t('tally.users_col')) ?>"><b><?= e(money($l['cc'] + $l['co'])) ?></b></td><td data-label="<?= e(t('uc.difference')) ?>"><?= uc_diff_badge($l['rc'] + $l['ro'] - $l['cc'] - $l['co']) ?></td><td class="num" data-label="<?= e(t('tally.orders_col')) ?>"><b><?= e(money($l['oc'] + $l['oo'])) ?></b></td></tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr class="grand-row"><td colspan="2"><b><?= e(t('tally.grand')) ?></b></td><td class="num" data-label="<?= e(t('tally.report_col')) ?>"><b><?= e(money($T['rc'] + $T['ro'])) ?></b></td><td class="num" data-label="<?= e(t('tally.users_col')) ?>"><b><?= e(money($T['cc'] + $T['co'])) ?></b></td><td data-label="<?= e(t('uc.difference')) ?>"><?= uc_diff_badge($T['rc'] + $T['ro'] - $T['cc'] - $T['co']) ?></td><td class="num" data-label="<?= e(t('tally.orders_col')) ?>"><b><?= e(money($T['oc'] + $T['oo'])) ?></b></td></tr></tfoot>
  </table></div>
  <p class="muted small"><?= e(t('tally.diff_note')) ?></p>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php /* (the category-wise data comes from tally_data) */ ?>
<h2 class="sec-title"><?= e(t('tally.cat_title')) ?></h2>
<p class="muted small"><?= e(t($on ? 'tally.cat_note' : 'tally.cat_note_off')) ?></p>
<?php $anyCat = false; foreach ($cset as $c): if (empty($cc_[$c])) continue; $anyCat = true; $CT = ['rc' => 0, 'uc' => 0, 'dc' => 0, 'oc' => 0, 'ro' => 0, 'co' => 0]; ?>
<?php if (!$on): $K = ['u' => 0, 'd' => 0, 'o' => 0, 'ou' => 0, 'od' => 0, 'oo' => 0]; foreach ($cc_[$c] as $a) { $K['u'] += $a['uc'] ?? 0; $K['d'] += $a['dc'] ?? 0; $K['o'] += $a['oc'] ?? 0; $K['ou'] += $a['uo'] ?? 0; $K['od'] += $a['do'] ?? 0; $K['oo'] += $a['oo'] ?? 0; } ?>
<section class="card">
  <h2><?= e(cgrp_name_any($c, array_keys($cc_[$c] ?? []), true)) ?> <span class="badge <?= cat_is_on($c) ? 'b-green' : 'b-grey' ?>"><?= e(cat_is_on($c) ? t('cset.on') : t('cset.off')) ?></span></h2>
  <?php foreach ([['pay.cash', 'uc', 'dc', 'oc', 'u', 'd', 'o'], ['pay.online', 'uo', 'do', 'oo', 'ou', 'od', 'oo']] as [$ml, $ku, $kd, $ko, $su, $sd, $so]): ?>
  <h3 class="sub-title"><?= e(t($ml)) ?></h3>
  <div class="st-wrap"><table class="rtable">
    <thead><tr><th><?= e(t('common.stall')) ?></th><th class="num"><?= e(t('tally.users_col')) ?></th><th class="num"><?= e(t('tally.direct_col')) ?></th><th class="num"><?= e(t('tally.orders_col')) ?></th><th><?= e(t('uc.difference')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($cc_[$c] as $i => $a): $vu = $a[$ku] ?? 0; $vd = $a[$kd] ?? 0; $vo = $a[$ko] ?? 0; ?>
      <tr><td data-label="<?= e(t('common.stall')) ?>"><b><?= e(($sn[$i] ?? $i) . (count(cgrp_cats((int)$i, (string)$c)) > 1 ? " · " . cgrp_name((int)$i, (string)$c) : "")) ?></b></td><td data-label="<?= e(t('tally.users_col')) ?>" class="num"><?= e(money($vu)) ?></td><td data-label="<?= e(t('tally.direct_col')) ?>" class="num"><?= e(money($vd)) ?></td><td data-label="<?= e(t('tally.orders_col')) ?>" class="num"><?= e(money($vo)) ?></td><td data-label="<?= e(t('uc.difference')) ?>"><?= uc_diff_badge($vu - $vo) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr class="grand-row"><td><b><?= e(t('common.total')) ?></b></td><td class="num"><b><?= e(money($K[$su])) ?></b></td><td class="num"><b><?= e(money($K[$sd])) ?></b></td><td class="num"><b><?= e(money($K[$so])) ?></b></td><td><?= uc_diff_badge($K[$su] - $K[$so]) ?></td></tr></tfoot>
  </table></div>
  <?php endforeach; ?>
</section>
<?php continue; endif; ?>
<section class="card">
  <h2><?= e(cgrp_name_any($c, array_keys($cc_[$c] ?? []), true)) ?> <span class="badge <?= cat_is_on($c) ? 'b-green' : 'b-grey' ?>"><?= e(cat_is_on($c) ? t('cset.on') : t('cset.off')) ?></span></h2>
  <div class="st-wrap"><table class="rtable">
    <thead><tr><th><?= e(t('common.stall')) ?></th><th class="num"><?= e(t('tally.report_col')) ?></th><th class="num"><?= e(t('tally.users_col')) ?></th><th class="num"><?= e(t('tally.direct_col')) ?></th><th class="num"><?= e(t('uc.collected')) ?></th><th><?= e(t('uc.difference')) ?></th><th class="num"><?= e(t('tally.orders_col')) ?></th><th class="num"><?= e(t('tally.online_rep')) ?></th><th class="num"><?= e(t('tally.online_users')) ?></th><th><?= e(t('uc.difference')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($cc_[$c] as $i => $a): $rc = $a['rc'] ?? 0; $uu = $a['uc'] ?? 0; $dd = $a['dc'] ?? 0; $oo = $a['oc'] ?? 0; $ro = $a['ro'] ?? 0; $co = ($a['uo'] ?? 0) + ($a['do'] ?? 0); $CT['ro'] += $ro; $CT['co'] += $co; $CT['rc'] += $rc; $CT['uc'] += $uu; $CT['dc'] += $dd; $CT['oc'] += $oo; ?>
      <tr><td data-label="<?= e(t('common.stall')) ?>"><b><?= e(($sn[$i] ?? $i) . (count(cgrp_cats((int)$i, (string)$c)) > 1 ? " · " . cgrp_name((int)$i, (string)$c) : "")) ?></b></td><td data-label="<?= e(t('tally.report_col')) ?>" class="num"><?= e(money($rc)) ?></td><td data-label="<?= e(t('tally.users_col')) ?>" class="num"><?= e(money($uu)) ?></td><td data-label="<?= e(t('tally.direct_col')) ?>" class="num"><?= e(money($dd)) ?></td>
        <td data-label="<?= e(t('uc.collected')) ?>" class="num"><?= e(money($uu + $dd)) ?></td><td data-label="<?= e(t('uc.difference')) ?>"><?= uc_diff_badge($rc - $uu - $dd) ?></td><td data-label="<?= e(t('tally.orders_col')) ?>" class="num"><?= e(money($oo)) ?></td>
        <td data-label="<?= e(t('tally.online_rep')) ?>" class="num"><?= e(money($ro)) ?></td><td data-label="<?= e(t('tally.online_users')) ?>" class="num"><?= e(money($co)) ?></td><td data-label="<?= e(t('uc.difference')) ?>"><?= uc_diff_badge($ro - $co) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr class="grand-row"><td><b><?= e(t('common.total')) ?></b></td><td class="num"><b><?= e(money($CT['rc'])) ?></b></td><td class="num"><b><?= e(money($CT['uc'])) ?></b></td><td class="num"><b><?= e(money($CT['dc'])) ?></b></td><td class="num"><b><?= e(money($CT['uc'] + $CT['dc'])) ?></b></td><td><?= uc_diff_badge($CT['rc'] - $CT['uc'] - $CT['dc']) ?></td><td class="num"><b><?= e(money($CT['oc'])) ?></b></td><td class="num"><b><?= e(money($CT['ro'])) ?></b></td><td class="num"><b><?= e(money($CT['co'])) ?></b></td><td><?= uc_diff_badge($CT['ro'] - $CT['co']) ?></td></tr></tfoot>
  </table></div>
</section>
<?php endforeach; if (!$anyCat): ?><p class="empty"><?= e(t('tally.none')) ?></p><?php endif; ?>

<section class="card">
  <h2><?= e(t('tally.by_user')) ?></h2>
  <?php if (!$urows): ?><p class="empty"><?= e(t('tally.none')) ?></p><?php else: ?>
  <table class="rtable">
    <thead><tr><th><?= e(t('th.username')) ?></th><th><?= e(t('common.stall')) ?></th><th class="num"><?= e(t('uc.orders_amt')) ?></th><th class="num"><?= e(t('uc.collected')) ?></th><th><?= e(t('uc.difference')) ?></th><th class="num"><?= e(t('uc.times')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($urows as $u): $i = (int)$u['id']; $o = ($uo[$i]['cash'] ?? 0) + ($uo[$i]['online'] ?? 0); $c = ($uc[$i]['cash'] ?? 0) + ($uc[$i]['online'] ?? 0); ?>
      <tr><td data-label="<?= e(t('th.username')) ?>"><b><?= e($u['username']) ?></b> <span class="muted small"><?= e($u['name']) ?></span></td><td data-label="<?= e(t('common.stall')) ?>"><?= e($u['stall_name'] ?? '—') ?></td>
        <td data-label="<?= e(t('uc.orders_amt')) ?>" class="num"><?= e(money($o)) ?></td><td data-label="<?= e(t('uc.collected')) ?>" class="num"><?= e(money($c)) ?></td>
        <td data-label="<?= e(t('uc.difference')) ?>"><?= uc_diff_badge($c - $o) ?></td><td data-label="<?= e(t('uc.times')) ?>" class="num"><?= (int)($uc[$i]['n'] ?? 0) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="muted small"><?= e(t('uc.diff_note')) ?></p>
  <?php endif; ?>
</section>
<?php render_footer(); ?>
