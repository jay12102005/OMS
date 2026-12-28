<?php
// Raw Material Godown Admin: Reports. Every raw material with its opening, inward, outward and closing quantity, grouped by its scale (kg, litre, pieces); no prices (the Stock report has them)
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/mfg_report.php';
require_login(['mgodown']);
$pdo = db(); $ok = mfg_stock_ready(); $title = t('mgr.title'); $cols = ['open', 'in', 'out', 'close'];
[$from, $to, $one] = ir_pick(); $scale = in_array($_GET['scale'] ?? '', BOM_UNITS, true) ? $_GET['scale'] : '';
$by = []; if ($ok) { $all = msr_rows($pdo, $from, $to); foreach (BOM_UNITS as $u) if ($scale === '' || $scale === $u) { $l = array_filter($all, fn($r) => $r['ukey'] === $u); if ($l) $by[$u] = $l; } }
$sum = fn(array $l, string $k): float => round(array_sum(array_column($l, $k)), 3);   // only pieces of the same scale are added up
$ex = (string)($_GET['export'] ?? '');
if ($ok && ($ex === 'xlsx' || $ex === 'pdf')) {
    $tb = [];
    foreach ($by as $u => $l) {
        $v = fn($n) => $ex === 'xlsx' ? (float)$n : mfg_q($n); $out = [];
        foreach ($l as $r) $out[] = array_merge([$r['code'], $r['name'], $r['unit']], array_map(fn($k) => $v($r[$k]), $cols));
        $out[] = ['c' => array_merge(['', t('common.total'), bom_unit($u)], array_map(fn($k) => $v($sum($l, $k)), $cols)), 'b' => true];
        $tb[] = ['title' => $title . ' - ' . bom_unit($u) . ' - ' . ir_period($from, $to), 'head' => array_merge([t('msr.code'), t('th.item'), t('msr.unit')], array_map(fn($k) => t('msr.' . $k), $cols)), 'align' => ['L', 'L', 'L', 'R', 'R', 'R', 'R'], 'rows' => $out];
    }
    if (!$tb) $tb[] = ['title' => $title . ' - ' . ir_period($from, $to), 'head' => [t('th.item')], 'align' => ['L'], 'rows' => [[t('mfg.none')]]];
    $file = 'raw-material-report' . ($scale !== '' ? '-' . $scale : '') . '_' . ($from === $to ? $from : $from . '_to_' . $to);
    if ($ex === 'xlsx') ir_xlsx_download([mb_substr($title, 0, 31) => $tb], $file . '.xlsx');
    ir_print_html($title, ir_period($from, $to), $tb, $file);
}
$self = url('mgodown/reports.php'); $qs = http_build_query(['from' => $from, 'to' => $to, 'scale' => $scale]); render_header(t('gsr.menu'), 'mgr'); ?>
<div class="page-head"><h1 class="page-title"><?= e($title) ?> <span class="muted small">· <?= e(ir_period($from, $to)) ?></span></h1>
  <?= $ok ? export_bar([['Excel', $self . '?' . $qs . '&export=xlsx'], ['PDF', $self . '?' . $qs . '&export=pdf', true]]) : '' ?></div>
<?php if (!$ok): ?><div class="alert alert-error"><?= e(t('rms.err_sql')) ?></div><?php render_footer(); return; endif;
$opt = ''; foreach (BOM_UNITS as $u) $opt .= '<option value="' . $u . '"' . ($scale === $u ? ' selected' : '') . '>' . e(bom_unit($u)) . '</option>';
ir_filter($self, $from, $to, $one, '<label class="field"><span>' . e(t('msr.unit')) . '</span><select name="scale"><option value="">' . e(t('common.all')) . '</option>' . $opt . '</select></label>'); ?>
<section class="card"><p class="muted small"><?= e(t('mgr.note')) ?></p>
  <?php if (!$by): ?><p class="empty"><?= e(t('mfg.none')) ?></p><?php endif; $n = fn($v) => abs((float)$v) < 0.0005 ? '<span class="muted">0</span>' : e(mfg_q($v)); ?>
  <?php foreach ($by as $u => $l): ?>
  <h2 class="mgr-h"><?= e(t('msr.unit')) ?>: <?= e(bom_unit($u)) ?> <span class="muted">(<?= count($l) ?>)</span></h2>
  <div class="st-wrap"><table class="rtable mf-full mgr-t"><thead><tr><th><?= e(t('th.item')) ?></th><th><?= e(t('msr.unit')) ?></th><?php foreach ($cols as $k): ?><th class="num"><?= e(t('msr.' . $k)) ?></th><?php endforeach; ?></tr></thead><tbody>
  <?php foreach ($l as $r): ?><tr><td data-label="<?= e(t('th.item')) ?>"><span><span class="badge b-blue mono"><?= e($r['code']) ?></span> <b><?= e($r['name']) ?></b></span></td>
    <td data-label="<?= e(t('msr.unit')) ?>"><span><?= e($r['unit']) ?><?php if ($r['conv'] !== ''): ?> <span class="muted small">(<?= e($r['conv']) ?>)</span><?php endif; ?></span></td>
    <?php foreach ($cols as $k): ?><td data-label="<?= e(t('msr.' . $k)) ?>" class="num"><?= $k === 'close' ? '<b>' . $n($r[$k]) . '</b>' : $n($r[$k]) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody>
  <tfoot><tr class="grand-row"><td><b><?= e(t('common.total')) ?></b></td><td data-label="<?= e(t('msr.unit')) ?>"><b><?= e(bom_unit($u)) ?></b></td><?php foreach ($cols as $k): ?><td data-label="<?= e(t('msr.' . $k)) ?>" class="num"><b><?= e(mfg_q($sum($l, $k))) ?></b></td><?php endforeach; ?></tr></tfoot></table></div>
  <?php endforeach; ?>
</section>
<?php render_footer(); ?>
