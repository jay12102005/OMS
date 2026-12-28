<?php
// Profit / Loss report (Book): Excel download, or the print / PDF page (same format as the report on the page)
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/cash.php';
require_once __DIR__ . '/../includes/pl_report.php';
$me = require_login(['super_admin']);
if (!pl_ready()) redirect('super/index.php');
[$from, $to, $all] = pl_dates($_GET);
$mode = (($_GET['mode'] ?? '') === 'production') ? 'production' : 'sales'; $item = max(0, (int)($_GET['item'] ?? 0));
$allIt = !empty($_GET['allitems']);
$basis = (($_GET['basis'] ?? '') === 'actual') ? 'actual' : 'cost';
$d = pl_data(db(), $from, $to, $mode, $item, !$allIt, $basis);
$fmt = (string)($_GET['format'] ?? 'xlsx');
$tag = ($all ? 'all-dates' : ($from === $to ? $from : $from . '_to_' . $to)) . ($mode === 'production' ? '-production' : '') . ($basis === 'actual' ? '-actual' : '') . ($item > 0 ? '-item' . $item : '');
if ($fmt === 'xlsx') pl_xlsx($d, 'pustak-profit-loss-' . $tag . '.xlsx');
bk_hook('pl', $d);
$cur = fn($v) => number_format((float)$v, 2);
$land = !empty($d['show_stalls']) && count($d['stalls']) > 3;
?><!DOCTYPE html>
<html lang="<?= e(current_lang()) ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<?php $in0 = ''; if ($item > 0) { $iq = db()->prepare('SELECT name FROM items WHERE id = ?'); $iq->execute([$item]); $in0 = (string)$iq->fetchColumn(); } ?>
<?= pdf_title('Profit-Loss-Report_' . ($all ? 'All-dates' : ($from === $to ? 'Date_' . $from : 'Date-range_' . $from . '_to_' . $to)) . '_' . $mode . '_' . $basis . '-price' . ($allIt ? '_all-items' : '') . ($in0 !== '' ? '_' . $in0 : '')) ?>
<style>
@page{size:A4 <?= $land ? 'landscape' : 'portrait' ?>;margin:10mm}
body{margin:0;font:12px/1.4 system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans","Noto Sans Gujarati","Noto Sans Devanagari","Nirmala UI",sans-serif;color:#000;background:#fff}
.bar{background:#172a3a;color:#fff;padding:.6rem 1rem;display:flex;gap:.8rem;align-items:center}.bar span{flex:1}.bar button{font:inherit;font-weight:600;border:0;border-radius:6px;padding:.45rem .9rem;background:#0b6e5f;color:#fff;cursor:pointer}
.page{max-width:1100px;margin:0 auto;padding:1rem}
.pl-fmt{border-collapse:collapse;width:100%}.pl-fmt th,.pl-fmt td{border:1px solid #000;padding:3px 7px;text-align:center;color:#000;background:#fff}
.pl-fmt td.l{text-align:left;white-space:nowrap}.pl-fmt td.num{text-align:right;font-size:1.12em;font-weight:600}.pl-fmt td.r{text-align:right;font-weight:700}.pl-fmt tr.b td.num{font-weight:800}.pl-fmt .pl-ttl{font-size:14px}
.pl-fmt tr.pl-gap td{height:14px;padding:0}.pl-fmt tr.pl-f.b td{font-weight:800}
@media print{.bar{display:none}.page{padding:0;max-width:none}.pl-fmt{font-size:10.5px}}
</style></head><body>
<div class="bar"><span><?= e(t('exp.pdf_hint')) ?></span><button onclick="window.print()"><?= e(t('exp.print_btn')) ?></button></div>
<div class="page"><?php pl_render_sheet($d, $cur); ?></div>
<script>window.addEventListener('load',function(){setTimeout(function(){window.print();},400);});</script>
</body></html>
