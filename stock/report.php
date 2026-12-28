<?php
// Godown Admin: Reports. Every item with its opening, inward, outward and closing quantity (no prices: the cost price is only for the super admin)
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/report_ir.php';
require_login(['stock']);
$pdo = db(); $ok = wh_log_ready(); $today = business_date(); $title = t('gsr.title');
$vd = fn($d): bool => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && date('Y-m-d', (int)strtotime($d)) === $d;
$from = $vd($_GET['from'] ?? '') ? $_GET['from'] : $today; $to = $vd($_GET['to'] ?? '') ? $_GET['to'] : max($today, $from); if ($to < $from) $to = $from;
$rows = $ok ? wh_report($pdo, $from, $to) : []; $start = $ok ? wh_log_from($pdo) : null; $cols = ['open', 'in', 'out', 'close']; $sum = []; foreach ($cols as $k) $sum[$k] = array_sum(array_column($rows, $k));
$ex = (string)($_GET['export'] ?? '');
if ($ok && ($ex === 'xlsx' || $ex === 'pdf')) {
    $out = []; foreach ($rows as $r) $out[] = array_merge([trim((string)($r['barcode'] ?? '')), $r['name']], array_map(fn($k) => (int)$r[$k], $cols));
    if ($out) $out[] = ['c' => array_merge(['', t('common.total')], array_map(fn($k) => (int)$sum[$k], $cols)), 'b' => true];
    $tb = [['title' => $title . ' - ' . ir_period($from, $to), 'head' => array_merge([t('msr.code'), t('th.item')], array_map(fn($k) => t('msr.' . $k), $cols)), 'align' => ['L', 'L', 'R', 'R', 'R', 'R'], 'rows' => $out]];
    $file = 'godown-stock_' . ($from === $to ? $from : $from . '_to_' . $to);
    if ($ex === 'xlsx') ir_xlsx_download([mb_substr($title, 0, 31) => $tb], $file . '.xlsx');
    ir_print_html($title, ir_period($from, $to), $tb, $file);
}
$qs = http_build_query(['from' => $from, 'to' => $to]); $self = url('stock/report.php'); render_header(t('gsr.menu'), 'gsr'); ?>
<div class="page-head"><h1 class="page-title"><?= e($title) ?> <span class="muted small">· <?= e(ir_period($from, $to)) ?></span></h1>
  <?= $ok ? export_bar([['Excel', $self . '?' . $qs . '&export=xlsx'], ['PDF', $self . '?' . $qs . '&export=pdf', true]]) : '' ?></div>
<?php if (!$ok): ?><div class="alert alert-error"><?= e(t('gsr.err_sql')) ?></div><?php render_footer(); return; endif; ?>
<form method="get" class="card filters">
  <label class="field"><span><?= e(t('rep.from')) ?></span><input type="date" name="from" value="<?= e($from) ?>"></label>
  <label class="field"><span><?= e(t('rep.to')) ?></span><input type="date" name="to" value="<?= e($to) ?>"></label>
  <div class="field-actions"><button class="btn btn-primary"><?= e(t('common.apply')) ?></button><a class="btn btn-ghost" href="<?= e($self) ?>"><?= e(t('common.reset')) ?></a></div>
</form>
<section class="card"><p class="muted small"><?= e(t('gsr.note')) ?></p>
  <?php if ($start !== null && $from <= $start): ?><p class="alert alert-info">ℹ️ <?= e(t('gsr.from', ['d' => date('d M Y', strtotime($start))])) ?></p><?php endif; ?>
  <?php if (!$rows): ?><p class="empty"><?= e(t('items.empty')) ?></p><?php else: $n = fn($v) => (int)$v === 0 ? '<span class="muted">0</span>' : number_format((int)$v); ?>
  <div class="st-wrap"><table class="rtable mf-full"><thead><tr><th><?= e(t('th.item')) ?></th><?php foreach ($cols as $k): ?><th class="num"><?= e(t('msr.' . $k)) ?></th><?php endforeach; ?></tr></thead><tbody>
  <?php foreach ($rows as $r): $c = trim((string)($r['barcode'] ?? '')); ?><tr><td data-label="<?= e(t('th.item')) ?>"><span><?= $c !== '' ? '<span class="badge b-blue mono">' . e($c) . '</span> ' : '' ?><b><?= e($r['name']) ?></b></span></td><?php foreach ($cols as $k): ?><td data-label="<?= e(t('msr.' . $k)) ?>" class="num"><?= $k === 'close' ? '<b>' . $n($r[$k]) . '</b>' : $n($r[$k]) ?></td><?php endforeach; ?></tr>
  <?php endforeach; ?></tbody>
  <tfoot><tr class="grand-row"><td><b><?= e(t('common.total')) ?></b></td><?php foreach ($cols as $k): ?><td data-label="<?= e(t('msr.' . $k)) ?>" class="num"><b><?= number_format($sum[$k]) ?></b></td><?php endforeach; ?></tr></tfoot></table></div><?php endif; ?>
</section>
<?php render_footer(); ?>
