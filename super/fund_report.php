<?php
// Super admin: Fund report (funds given to the stall admins and returned). Not linked to any other report.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/fund.php';
require_once __DIR__ . '/../includes/report_ir.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/petty_summary.php';
$me = require_login(['super_admin']);
$pdo = db(); $ready = fund_ready(); $today = business_date();
if ($ready) ps_export_handle($pdo);   // Excel / Word / PDF of the Petty Cash summary (only the filtered data)
$from = fund_valid_date($_GET['from'] ?? '') ? $_GET['from'] : $today; $to = fund_valid_date($_GET['to'] ?? '') ? $_GET['to'] : max($today, $from); if ($to < $from) $to = $from;
$one = fund_valid_date($_GET['date'] ?? '') ? $_GET['date'] : ''; if ($one) { $from = $to = $one; }
$admins = $ready ? fund_admins($pdo) : []; $byId = array_column($admins, null, 'id');
$sel = (int)($_GET['admin'] ?? 0); if (!isset($byId[$sel])) $sel = 0;
$grid = $ready ? fund_grid($pdo, $from, $to, $sel) : [];
$nr = $ready && fund_notes_ready(); $NG = array_fill_keys(FUND_DENOMS, 0); $NR = $NG;
$sum = []; $det = []; $T = ['acc' => 0.0, 'pend' => 0.0, 'got' => 0.0, 'tal' => 0, 'n' => 0];
foreach ($admins as $ad) {
    $i = (int)$ad['id']; if ($sel && $i !== $sel) continue; $by = $grid[$i] ?? []; if (!$by) continue;
    $s = ['ad' => $ad, 'acc' => 0.0, 'pend' => 0.0, 'got' => 0.0, 'tal' => 0, 'n' => 0];
    foreach ($by as $d => $x) {
        $st = fund_status($x['acc'], $x['got']); $s['acc'] += $x['acc']; $s['pend'] += $x['pend']; $s['got'] += (float)$x['got'];
        if ($st !== '') { $s['n']++; if ($st === 'tally') $s['tal']++; }
        foreach (FUND_DENOMS as $dn) { $NG[$dn] += (int)($x['accn'][$dn] ?? 0); $NR[$dn] += (int)($x['gotn'][$dn] ?? 0); }
        $det[] = ['d' => $d, 'ad' => $ad, 'x' => $x, 'st' => $st];
    }
    foreach (['acc', 'pend', 'got', 'tal', 'n'] as $k) $T[$k] += $s[$k];
    $sum[] = $s;
}
usort($det, fn($a, $b) => [$b['d'], $a['ad']['name']] <=> [$a['d'], $b['ad']['name']]);
$ex = (string)($_GET['export'] ?? '');
if ($ex !== '' && $ready) {   // Excel / PDF (print page): same two tables
    $tn = fn(string $s) => $s === 'tally' ? t('fund.tally') : ($s === 'nomatch' ? t('fund.nomatch') : ($s === 'wait' ? t('fund.wait_other') : '-'));
    $tabs = [
      ['title' => t('nav.fund_report') . ' - ' . ir_period($from, $to), 'head' => [t('fund.admin'), t('common.stall'), t('fund.pending'), t('fund.given'), t('fund.ret_fund'), t('fund.balance'), t('fund.status')], 'align' => ['L', 'L', 'R', 'R', 'R', 'R', 'L'],
       'rows' => array_merge(array_map(fn($s) => [$s['ad']['name'], (string)($s['ad']['stall_name'] ?? '-'), (float)$s['pend'], (float)$s['acc'], (float)$s['got'], (float)($s['acc'] - $s['got']), t('fund.tally_n', ['n' => $s['tal'], 'm' => $s['n']])], $sum),
                $sum ? [['c' => [t('common.total'), '', (float)$T['pend'], (float)$T['acc'], (float)$T['got'], (float)($T['acc'] - $T['got']), t('fund.tally_n', ['n' => $T['tal'], 'm' => $T['n']])], 'b' => true]] : [])],
      ['title' => t('fund.by_date'), 'head' => [t('th.date'), t('fund.admin'), t('fund.pending'), t('fund.given'), t('fund.notes_given'), t('fund.ret_fund'), t('fund.notes_back'), t('fund.status')], 'align' => ['L', 'L', 'R', 'R', 'L', 'R', 'L', 'L'],
       'rows' => array_map(fn($r) => [fmt_date(strtotime($r['d'])), $r['ad']['name'], (float)$r['x']['pend'], (float)$r['x']['acc'], fund_counts_text($r['x']['accn'] ?? []), (float)($r['x']['got'] ?? 0), fund_counts_text($r['x']['gotn'] ?? []), $tn($r['st'])], $det)],
      ['title' => t('fund.notes_summary'), 'head' => [t('fund.note'), t('fund.notes_given'), t('fund.notes_back')], 'align' => ['L', 'R', 'R'],
       'rows' => array_map(fn($dn) => [cur_home() . $dn, (int)$NG[$dn], (int)$NR[$dn]], FUND_DENOMS)],
    ];
    if ($ex === 'xlsx') ir_xlsx_download([mb_substr(t('nav.fund_report'), 0, 31) => $tabs], 'fund-report-' . ($from === $to ? $from : $from . '_to_' . $to) . '.xlsx');
    if ($ex === 'pdf') ir_print_html(t('nav.fund_report'), ir_period($from, $to), $tabs, 'fund-report_' . ($from === $to ? $from : $from . '_to_' . $to));
}
$qs = http_build_query(array_filter(['from' => $from, 'to' => $to, 'admin' => $sel ?: ''], fn($v) => $v !== ''));
render_header(t('nav.fund_report'), 'fundrep');
?>
<div class="page-head"><h1 class="page-title"><?= e(t('nav.fund_report')) ?></h1>
  <?= $ready ? export_bar([['Excel', url('super/fund_report.php') . '?' . $qs . '&export=xlsx'], ['PDF', url('super/fund_report.php') . '?' . $qs . '&export=pdf', true]]) : '' ?></div>
<?php if (!$ready): ?><div class="card"><p class="empty"><?= e(t('fund.not_ready')) ?></p></div><?php else: ?>
<?php ps_render($pdo, 'super/fund_report.php', true); ?>
<form method="get" class="card filters">
  <label class="field"><span><?= e(t('rep.f_date')) ?></span><input type="date" name="date" value="<?= e($one) ?>"></label>
  <label class="field"><span><?= e(t('rep.from')) ?></span><input type="date" name="from" value="<?= e($from) ?>"></label>
  <label class="field"><span><?= e(t('rep.to')) ?></span><input type="date" name="to" value="<?= e($to) ?>"></label>
  <label class="field"><span><?= e(t('fund.admin')) ?></span><select name="admin"><option value=""><?= e(t('common.all')) ?></option><?php foreach ($admins as $a): ?><option value="<?= (int)$a['id'] ?>" <?= $sel === (int)$a['id'] ? 'selected' : '' ?>><?= e($a['name']) ?> (<?= e($a['stall_name'] ?? '—') ?>)</option><?php endforeach; ?></select></label>
  <div class="field-actions"><button class="btn btn-primary"><?= e(t('common.apply')) ?></button><a class="btn btn-ghost" href="<?= e(url('super/fund_report.php')) ?>"><?= e(t('common.reset')) ?></a></div>
</form>
<div class="stats">
  <div class="stat stat-main"><span><?= e(t('fund.given')) ?></span><b><?= e(money($T['acc'])) ?></b></div>
  <div class="stat"><span><?= e(t('fund.ret_fund')) ?></span><b><?= e(money($T['got'])) ?></b></div>
  <div class="stat"><span><?= e(t('fund.balance')) ?></span><b><?= e(money($T['acc'] - $T['got'])) ?></b></div>
  <div class="stat"><span><?= e(t('fund.pending')) ?></span><b><?= e(money($T['pend'])) ?></b></div>
</div>
<section class="card">
  <h2><?= e(t('fund.by_admin')) ?></h2>
  <?php if (!$sum): ?><p class="empty"><?= e(t('fund.no_data')) ?></p><?php else: ?>
  <div class="st-wrap"><table class="rtable"><thead><tr><th><?= e(t('fund.admin')) ?></th><th class="num"><?= e(t('fund.pending')) ?></th><th class="num"><?= e(t('fund.given')) ?></th><th class="num"><?= e(t('fund.ret_fund')) ?></th><th class="num"><?= e(t('fund.balance')) ?></th><th><?= e(t('fund.status')) ?></th></tr></thead><tbody>
  <?php foreach ($sum as $s): ?>
    <tr><td data-label="<?= e(t('fund.admin')) ?>"><b><?= e($s['ad']['name']) ?></b><br><span class="muted small"><?= e($s['ad']['stall_name'] ?? '—') ?></span></td>
      <td data-label="<?= e(t('fund.pending')) ?>" class="num"><?= e(money($s['pend'])) ?></td><td data-label="<?= e(t('fund.given')) ?>" class="num"><?= e(money($s['acc'])) ?></td>
<td data-label="<?= e(t('fund.ret_fund')) ?>" class="num"><?= e(money($s['got'])) ?></td>
      <td data-label="<?= e(t('fund.balance')) ?>" class="num"><?= e(money($s['acc'] - $s['got'])) ?></td><td data-label="<?= e(t('fund.status')) ?>"><?= e(t('fund.tally_n', ['n' => $s['tal'], 'm' => $s['n']])) ?></td></tr>
  <?php endforeach; ?></tbody>
  <tfoot><tr class="grand-row"><td><b><?= e(t('common.total')) ?></b></td><td class="num"><b><?= e(money($T['pend'])) ?></b></td><td class="num"><b><?= e(money($T['acc'])) ?></b></td><td class="num"><b><?= e(money($T['got'])) ?></b></td><td class="num"><b><?= e(money($T['acc'] - $T['got'])) ?></b></td><td><?= e(t('fund.tally_n', ['n' => $T['tal'], 'm' => $T['n']])) ?></td></tr></tfoot></table></div>
  <?php endif; ?>
</section>
<section class="card">
  <h2><?= e(t('fund.by_date')) ?></h2>
  <?php if (!$det): ?><p class="empty"><?= e(t('fund.no_data')) ?></p><?php else: ?>
  <div class="st-wrap"><table class="rtable"><thead><tr><th><?= e(t('th.date')) ?></th><th><?= e(t('fund.admin')) ?></th><th class="num"><?= e(t('fund.pending')) ?></th><th class="num"><?= e(t('fund.given')) ?></th><th class="num"><?= e(t('fund.ret_fund')) ?></th><th><?= e(t('fund.status')) ?></th></tr></thead><tbody>
  <?php foreach ($det as $r): $x = $r['x']; ?>
    <tr><td data-label="<?= e(t('th.date')) ?>"><?= e(fmt_date(strtotime($r['d']))) ?></td><td data-label="<?= e(t('fund.admin')) ?>"><?= e($r['ad']['name']) ?></td>
      <td data-label="<?= e(t('fund.pending')) ?>" class="num"><?= $x['pend'] > 0 ? e(money($x['pend'])) : '—' ?></td><td data-label="<?= e(t('fund.given')) ?>" class="num"><?= $x['acc'] > 0 ? e(money($x['acc'])) . fund_chips($x['accn'] ?? []) : '—' ?></td>
      <td data-label="<?= e(t('fund.ret_fund')) ?>" class="num"><?= $x['got'] !== null ? e(money($x['got'])) . fund_chips($x['gotn'] ?? []) : '—' ?></td>
      <td data-label="<?= e(t('fund.status')) ?>"><?= fund_badge($r['st']) ?></td></tr>
  <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
  <p class="muted small"><?= e(t('fund.tally_amount_note')) ?></p>
</section>
<?php if ($nr && $det): ?>
<section class="card">
  <h2><?= e(t('fund.notes_summary')) ?></h2>
  <div class="st-wrap"><table class="rtable"><thead><tr><th><?= e(t('fund.note')) ?></th><th class="num"><?= e(t('fund.notes_given')) ?></th><th class="num"><?= e(t('fund.notes_back')) ?></th></tr></thead><tbody>
  <?php foreach (FUND_DENOMS as $dn): ?><tr><td data-label="<?= e(t('fund.note')) ?>"><b><?= e(cur_home() . $dn) ?></b></td><td data-label="<?= e(t('fund.notes_given')) ?>" class="num"><?= (int)$NG[$dn] ?></td><td data-label="<?= e(t('fund.notes_back')) ?>" class="num"><?= (int)$NR[$dn] ?></td></tr><?php endforeach; ?></tbody>
  <tfoot><tr class="grand-row"><td><b><?= e(t('common.total')) ?></b></td><td class="num"><b><?= e(money(fund_counts_total($NG))) ?></b></td><td class="num"><b><?= e(money(fund_counts_total($NR))) ?></b></td></tr></tfoot></table></div>
</section>
<?php endif; ?>
<?php endif; render_footer(); ?>
