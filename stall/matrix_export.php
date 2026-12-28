<?php
// Sales report (item x stall sheet): Excel download or a print-ready page (use "Save as PDF" in the browser)
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/sales_matrix.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['stall_admin', 'super_admin']);
$pdo = db();
[$from, $to] = matrix_dates($_GET);
if ($me['role'] === 'stall_admin') $ids = [(int)$me['stall_id']];
else {
    $sel = is_string($_GET['stall'] ?? null) ? array_values(array_unique(array_filter(array_map('intval', explode(',', $_GET['stall']))))) : [];   // one or several stalls: 9,10
    $ids = $sel ?: array_map('intval', $pdo->query("SELECT id FROM stalls WHERE event_id = " . ev() . " AND type = 'food' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
}
$chk = $pdo->prepare("SELECT id FROM stalls WHERE event_id = " . ev() . " AND type = 'food' AND id IN (" . implode(',', array_fill(0, max(1, count($ids)), '?')) . ')'); $chk->execute($ids ?: [0]);
$ids = array_map('intval', $chk->fetchAll(PDO::FETCH_COLUMN));
$m = sales_matrix($pdo, $ids, $from, $to, matrix_mode($_GET), matrix_cat($_GET), matrix_item($_GET), matrix_src($_GET), matrix_ctype($_GET));
$m['half'] = matrix_half($_GET);   // super admin: only the sold counts
$vw = $m['half'] ? '' : matrix_view($_GET); $mix = $vw !== '' && $vw !== 'sold' ? matrix_mix($pdo, $m, $ids, $vw, matrix_item($_GET)) : null;   // Unsold / Suspected, or several view keys (Sold + Suspected): the same table as on the page
$tag = ($from === $to ? $from : $from . '_to_' . $to) . (count($ids) === 1 ? '-stall' . $ids[0] : (!empty($sel) ? '-stalls-' . implode('-', $ids) : '-all-stalls')) . (matrix_cat($_GET) !== '' ? '-' . str_replace(',', '-', matrix_cat($_GET)) : '');
if ($mix && ($_GET['format'] ?? 'xlsx') === 'xlsx') matrix_mix_xlsx($mix, $m, 'sales-report-' . str_replace(',', '-', $vw) . '-' . $tag . '.xlsx');
if (($_GET['format'] ?? 'xlsx') === 'xlsx') sales_matrix_xlsx($m, 'sales-report-' . ($m['half'] ? 'half-' : '') . $tag . '.xlsx');
bk_hook('matrix', $m);
// the name of the PDF: every choice of the filter is in it
$nm = [is_book() ? 'Book-Sales-Report' : 'Food-Sales-Report', $m['half'] ? 'Half' : 'Full', $from !== $to ? 'Date-range_' . $from . '_to_' . $to : 'Date_' . $from];
$sn = array_column($pdo->query('SELECT name FROM stalls WHERE id IN (' . implode(',', $ids ?: [0]) . ') ORDER BY id')->fetchAll(), 'name');
$nm[] = $me['role'] === 'super_admin' && empty($sel) ? 'All-stalls' : (count($sn) > 4 ? count($sn) . '-stalls' : implode('-', $sn));
if ($vw !== '') $nm[] = str_replace(['susp', ','], ['suspected', '-'], $vw);
if (matrix_cat($_GET) !== '') $nm[] = str_replace(',', '-', matrix_cat($_GET));
if (matrix_src($_GET) === 'godown') $nm[] = 'godown';
if (($ct0 = matrix_ctype($_GET)) !== 'all') $nm[] = ['combo' => 'in-combo', 'nocombo' => 'without-combo', 'split' => 'combo-wise'][$ct0] ?? substr($ct0, 2);
if ($it0 = matrix_item($_GET)) { $iq = $pdo->prepare('SELECT name FROM items WHERE id = ?'); $iq->execute([$it0]); $nm[] = (string)$iq->fetchColumn(); }
?><!DOCTYPE html>
<html lang="<?= e(current_lang()) ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<?= pdf_title(implode('_', $nm)) ?>
<style>
@page{size:A4 <?= ($mix && count($mix['kinds']) > 1) || count($mix['slots'] ?? []) > 7 || count($m['stalls']) + count($m['split'] ?? []) > 7 ? 'landscape' : 'portrait' ?>;margin:10mm}
body{margin:0;font:12px/1.4 system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans","Noto Sans Gujarati","Noto Sans Devanagari","Nirmala UI",sans-serif;color:#172a3a}
.bar{background:#172a3a;color:#fff;padding:.6rem 1rem;display:flex;gap:.8rem;align-items:center}.bar span{flex:1}.bar button{font:inherit;font-weight:600;border:0;border-radius:6px;padding:.45rem .9rem;background:#0b6e5f;color:#fff;cursor:pointer}
.page{max-width:1100px;margin:0 auto;padding:1rem}h1{font-size:18px;margin:0 0 .2rem}.muted{color:#5b6b78}
table.matrix{border-collapse:collapse;width:100%;margin-top:.6rem}.matrix th,.matrix td{border:1px solid #172a3a;padding:3px 7px}.matrix th{background:#eef3f6;text-align:center}
.matrix .l{text-align:left}.matrix .num{text-align:right;font-size:1.12em;font-weight:600;color:#000}.matrix .r{text-align:right;font-weight:700}.matrix tr.b td{font-weight:800}.matrix tr.b td.num{font-weight:800}.matrix tr.gap td{border:0;padding:5px}.matrix th.st,.matrix td.st{font-weight:800;background:#eef3f6}
.matrix th.sp,.matrix td.sp{background:#fff3dc}.matrix th.un,.matrix td.un{background:#e8f1fb}table.mx-mix{font-size:9px}.mx-mix th,.mx-mix td{padding:2px 3px}table.mx-lines{width:auto;margin-left:auto}
@media print{.bar{display:none}.page{padding:0;max-width:none}.matrix{font-size:10.5px}.matrix th,.matrix td{padding:2px 4px}table.mx-mix{font-size:7.3px}.mx-mix th,.mx-mix td{padding:1px 2px}}
</style></head><body>
<div class="bar"><span><?= e(t('rep.heading')) ?></span><button onclick="window.print()"><?= e(t('exp.print_btn')) ?></button></div>
<div class="page"><h1><?= e(report_brand()) ?> — <?= e(t('rep.heading')) ?></h1>
<div class="muted"><?= e(t('exp.period')) ?>: <?= e(matrix_period($m)) ?><?= ($cl = matrix_ct_label($m)) !== '' ? ' · ' . e(t('ct.label') . ': ' . $cl) : '' ?> · <?= e(t('exp.generated')) ?>: <?= e(fmt_dt(now_ts())) ?></div>
<?php if ($m['half']) render_half_matrix($m); elseif ($mix) render_matrix_mix($mix); else render_sales_matrix($m); ?></div></body></html>
