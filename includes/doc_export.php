<?php
/**
 * Excel (.xlsx) and PDF (print page) export of any page, from one list of "blocks".
 * Block kinds (key 'k'; a block without 'k' is a table):
 *   table      ['title' => , 'head' => [labels], 'rows' => [cells | ['c' => cells, 'b' => true]], 'align' => ['L'|'R' ...]]   (a float cell is money)
 *   stats      ['rows' => [[label, value], ...]]
 *   statement  ['title' => , 'stmt' => cash_statement(), 'note' => ]
 *   h          ['text' => ]      section heading
 *   text       ['text' => , 'b' => bool]
 * Use: if (($f = doc_requested()) !== '') doc_send($f, $title, $sub, $blocks, $fileBase);   (before render_header)   and   doc_bar('super/damage.php')  next to the page title.
 */
require_once __DIR__ . '/cash_statement.php';

function doc_requested(): string { $f = (string)($_GET['export'] ?? ''); if ($f === 'docx') $f = 'xlsx'; return in_array($f, ['xlsx', 'pdf'], true) ? $f : ''; }   // (an old Word link gives the Excel file)
function doc_url(string $path, string $fmt): string { $q = $_GET; $q['export'] = $fmt; return url($path) . '?' . http_build_query($q); }
function doc_bar(string $path): string { return export_bar([['Excel', doc_url($path, 'xlsx')], ['PDF', doc_url($path, 'pdf'), true]]); }
function doc_fmt($v): string { return is_float($v) ? money($v) : (string)$v; }
function doc_landscape(array $blocks): bool { foreach ($blocks as $b) if (($b['k'] ?? 'table') === 'table' && count($b['head'] ?? []) > 6) return true; return false; }

function doc_send(string $fmt, string $title, string $sub, array $blocks, string $base): void {
    $base = preg_replace('/[^A-Za-z0-9_.-]+/', '-', $base);
    if ($fmt === 'xlsx' || $fmt === 'docx') doc_xlsx_send($title, $sub, $blocks, $base . '.xlsx'); else doc_print_html($title, $sub, $blocks, $base);
    exit;
}

/* =====================================================  EXCEL (.xlsx)  ===================================================== */
/** One sheet: the title lines, then every block one below the other (headings bold, totals bold, money cells are numbers). */
function doc_xlsx_send(string $title, string $sub, array $blocks, string $filename): void {
    if (!class_exists('ZipArchive')) { http_response_code(500); exit(t('exp.err_zip')); }
    $rows = [];   // each row: list of [value, style]  (style 0 normal, 1 bold, 2 bold + fill, 3 money, 4 bold money)
    $S = fn($v, $st = 0) => [$v, $st];
    $rows[] = [$S(report_brand(), 1)]; $rows[] = [$S($title, 1)]; $rows[] = [$S(($sub !== '' ? $sub . '   |   ' : '') . t('exp.generated') . ': ' . fmt_dt(time()))]; $rows[] = [];
    $cell = fn($v, $bold = false) => is_float($v) ? [$v, $bold ? 4 : 3] : (is_int($v) ? [$v, $bold ? 4 : 3] : [(string)$v, $bold ? 1 : 0]);
    foreach ($blocks as $b) {
        switch ($b['k'] ?? 'table') {
            case 'h': $rows[] = [$S($b['text'], 1)]; break;
            case 'text': $rows[] = [$S($b['text'], !empty($b['b']) ? 1 : 0)]; $rows[] = []; break;
            case 'stats': foreach ($b['rows'] as $i => $r) $rows[] = [$S($r[0], $i ? 0 : 2), $S($r[1], $i ? 0 : 2)]; $rows[] = []; break;
            case 'statement':
                if (!empty($b['title'])) $rows[] = [$S($b['title'], 1)];
                foreach ($b['stmt']['rows'] as $r) { $bold = in_array($r['t'], ['title', 'grand', 'total'], true); $rows[] = [$S(str_repeat('   ', (int)($r['lvl'] ?? 0)) . (string)($r['label'] ?? '') . (!empty($r['sub']) ? ' (' . $r['sub'] . ')' : ''), $bold ? 1 : 0), isset($r['amount']) ? [(float)$r['amount'], $bold ? 4 : 3] : $S('')]; }
                if (!empty($b['note'])) $rows[] = [$S($b['note'])];
                $rows[] = []; break;
            default:
                if (!empty($b['title'])) $rows[] = [$S($b['title'], 1)];
                if (!empty($b['head'])) $rows[] = array_map(fn($h) => $S((string)$h, 2), $b['head']);
                foreach ($b['rows'] ?? [] as $r) { $bold = is_array($r) && isset($r['c']); $cells = $bold ? $r['c'] : $r; $line = []; foreach ($cells as $v) $line[] = $cell($v, $bold && !empty($r['b'])); $rows[] = $line; }
                $rows[] = [];
        }
    }
    $col = function (int $i): string { $n = ''; for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $n = chr(65 + ($i - 1) % 26) . $n; return $n; };
    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0" showGridLines="1"/></sheetViews><cols><col min="1" max="1" width="34" customWidth="1"/><col min="2" max="12" width="18" customWidth="1"/></cols><sheetData>';
    foreach ($rows as $ri => $r) {
        $sheet .= '<row r="' . ($ri + 1) . '">';
        foreach ($r as $ci => [$v, $st]) {
            $ref = $col($ci) . ($ri + 1);
            if (is_float($v) || is_int($v)) $sheet .= '<c r="' . $ref . '" s="' . $st . '"><v>' . $v . '</v></c>';
            elseif ($v === '') $sheet .= '<c r="' . $ref . '" s="' . $st . '"/>';
            else $sheet .= '<c r="' . $ref . '" s="' . $st . '" t="inlineStr"><is><t xml:space="preserve">' . doc_x($v) . '</t></is></c>';
        }
        $sheet .= '</row>';
    }
    $sheet .= '</sheetData></worksheet>';
    $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFE8EEF7"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="5"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="164" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyNumberFormat="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    $tmp = tempnam(sys_get_temp_dir(), 'oxl'); $zip = new ZipArchive(); $zip->open($tmp, ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="' . doc_x(mb_substr(preg_replace('/[\[\]\\\\\/?*:]/u', ' ', $title) ?: 'Report', 0, 28)) . '" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheet); $zip->addFromString('xl/styles.xml', $styles); $zip->close();
    bk_xlsx_hook($tmp);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'); header('Content-Disposition: attachment; filename="' . $filename . '"'); header('Content-Length: ' . filesize($tmp));
    readfile($tmp); @unlink($tmp); exit;
}

/* =====================================================  XML text===================================================== */
function doc_x($s): string { return htmlspecialchars(preg_replace('/[^\P{C}\n]/u', '', (string)$s), ENT_XML1 | ENT_QUOTES, 'UTF-8'); }

/* =====================================================  PDF (print-ready page: "Save as PDF" of the browser, every script works)  ===================================================== */
function doc_print_html(string $title, string $sub, array $blocks, string $base = ''): void {
    bk_hook('doc', [$title, $sub, $blocks]);
    $land = doc_landscape($blocks); $brand = is_book() ? '#0b6e5f' : '#1d4f91'; ?><!DOCTYPE html><html lang="<?= e(current_lang()) ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><?= pdf_title($base !== '' ? $base : $title) ?>
<style>@page{size:A4 <?= $land ? 'landscape' : 'portrait' ?>;margin:10mm}*{box-sizing:border-box}
body{margin:0;background:#dfe5e9;font:11px/1.4 system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans","Noto Sans Gujarati","Noto Sans Devanagari","Nirmala UI","Shruti","Mangal",sans-serif;color:#172a3a}
.bar{position:sticky;top:0;z-index:5;background:#172a3a;color:#fff;padding:.6rem 1rem;display:flex;gap:.8rem;align-items:center;flex-wrap:wrap}.bar span{flex:1;font-size:13px}.bar button{font:inherit;font-weight:600;border:0;border-radius:6px;padding:.45rem .9rem;cursor:pointer}.bar .p{background:<?= $brand ?>;color:#fff}.bar .c{background:transparent;color:#fff;border:1px solid #fff5}
.page{width:<?= $land ? '297mm' : '210mm' ?>;max-width:100%;margin:14px auto;background:#fff;padding:10mm;box-shadow:0 2px 12px rgba(0,0,0,.18);min-height:<?= $land ? '210mm' : '297mm' ?>}
h1{font-size:18px;margin:0}h2{font-size:13px;margin:16px 0 5px;color:<?= $brand ?>}.sub{color:#5f7080;margin:2px 0}.small{font-size:10px;color:#5f7080}
table{width:100%;border-collapse:collapse;margin-bottom:4px}th{background:<?= $brand ?>;color:#fff;text-align:left;padding:4px 6px;font-size:10.5px}td{padding:4px 6px;border-bottom:1px solid #d5dde2;vertical-align:top}
tr{break-inside:avoid}thead{display:table-header-group}.r{text-align:right}td.r{font-size:1.12em;font-weight:600;color:#000}tr.b td{font-weight:700;background:#eef3f6}tr.b td.r{font-weight:800}
.cards{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin:8px 0}.cards div{border:1px solid #d5dde2;border-radius:6px;padding:5px 9px}.cards span{display:block;color:#5f7080;font-size:10px}.cards b{font-size:14.5px;font-weight:800;color:#000}.cards .main{background:#eef3f6}
.statement td{border:1px solid #d5dde2;padding:3px 5px;white-space:nowrap}.statement .c-ind{width:14px}.statement .c-amt{width:80px}.statement .amt{text-align:right;font-size:1.12em;font-weight:600;color:#000}.statement tr.b .amt{font-weight:800}.statement .lab{font-weight:800}
.statement .st-title td{font-weight:800;font-size:12px;background:#e8eef7}.statement .st-period td{border:0;color:#5f7080;font-size:10px}.statement .st-stall td{font-weight:800;background:#eef3f6}.statement .st-round td{font-weight:700}.statement .st-cat td:not(.amt){padding-left:8px}.statement .st-blank td{border:0;padding:2px}.muted{color:#5f7080}
@media print{body{background:#fff}.bar{display:none}.page{width:auto;max-width:none;margin:0;padding:0;box-shadow:none;min-height:0}th,tr.b td,.statement td,.cards div{-webkit-print-color-adjust:exact;print-color-adjust:exact}}</style></head><body>
<div class="bar"><span><?= e(t('exp.pdf_hint')) ?></span><button class="p" onclick="window.print()"><?= e(t('exp.print_btn')) ?></button><button class="c" onclick="window.close()"><?= e(t('common.close')) ?></button></div>
<div class="page"><h1><?= e(report_brand()) ?></h1><div class="sub"><b><?= e($title) ?></b></div><div class="sub"><?= e($sub) ?><?= $sub !== '' ? ' &nbsp;|&nbsp; ' : '' ?><?= e(t('exp.generated')) ?>: <?= e(fmt_dt(time())) ?></div>
<?php foreach ($blocks as $b): switch ($b['k'] ?? 'table'):
  case 'h': ?><h2><?= e($b['text']) ?></h2><?php break;
  case 'text': ?><p style="margin:4px 0"><?= !empty($b['b']) ? '<b>' . e($b['text']) . '</b>' : e($b['text']) ?></p><?php break;
  case 'stats': ?><div class="cards"><?php foreach ($b['rows'] as $i => $r): ?><div class="<?= $i ? '' : 'main' ?>"><span><?= e($r[0]) ?></span><b><?= e($r[1]) ?></b></div><?php endforeach; ?></div><?php break;
  case 'statement': if (!empty($b['title'])): ?><h2><?= e($b['title']) ?></h2><?php endif; render_cash_statement($b['stmt']); if (!empty($b['note'])): ?><p class="small"><?= e($b['note']) ?></p><?php endif; break;
  default: $al = $b['align'] ?? []; if (!empty($b['title'])): ?><h2><?= e($b['title']) ?></h2><?php endif; ?>
<table><thead><tr><?php foreach ($b['head'] as $i => $hd): ?><th class="<?= ($al[$i] ?? 'L') === 'R' ? 'r' : '' ?>"><?= e($hd) ?></th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($b['rows'] ?: [array_fill(0, count($b['head']), '-')] as $row): $c = $row['c'] ?? $row; ?><tr class="<?= !empty($row['b']) ? 'b' : '' ?>"><?php foreach (array_values($c) as $i => $v): ?><td class="<?= ($al[$i] ?? 'L') === 'R' ? 'r' : '' ?>"><?= e(doc_fmt($v)) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
</tbody></table>
<?php endswitch; endforeach; ?></div>
<script>window.addEventListener('load', function(){ setTimeout(function(){ window.print(); }, 400); });</script></body></html><?php
    exit;
}
