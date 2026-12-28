<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/report.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['stall_admin', 'super_admin']);
$stall = stall_ctx($me, true);

$R = report_data(db(), $_GET, (int)$stall['id'], 0);   // limit 0: the exports never list the individual orders
extract($R);   // from, to, pay, stat, q, sum, byPay, byItem, byDay, orders, pend, byUser, bySeller
$format = $_GET['format'] ?? 'pdf'; if ($format === 'docx') $format = 'xlsx';   // Word is not offered any more

$SR = seller_role_on();   // Serving OFF: no sold / pending / by-seller parts (the orders are the total)
$statusLabel = ['pending' => t('status.pending'), 'partial' => t('status.partial'), 'delivered' => t('status.delivered')];
$payLabel    = ['cash' => t('pay.cash'), 'online' => t('pay.online')];
$period      = $date ? fmt_date(strtotime($date)) : fmt_date(strtotime($from)) . ' – ' . fmt_date(strtotime($to));
$filters     = array_filter([
    $userName ? t('rep.f_user') . ': ' . $userName : '',
    $item !== '' ? t('rep.f_item') . ': ' . $item : '',
    $sellerName ? t('rep.f_seller') . ': ' . $sellerName : '',
    $pay  ? t('th.payment') . ': ' . $payLabel[$pay] : '',
    $stat ? t('th.delivery') . ': ' . $statusLabel[$stat] : '',
    $q !== '' ? t('exp.search') . ': ' . $q : '',
]);
$generated   = fmt_dt(time());


/* =====================================================  WORD (.docx)  ===================================================== */
if ($format === 'docx') {
    if (!class_exists('ZipArchive')) { http_response_code(500); exit(t('exp.err_zip')); }

    $x = fn($s) => htmlspecialchars(preg_replace('/[^\P{C}\n]/u', '', (string)$s), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $para = function (string $text, array $o = []) use ($x): string {
        $runs = [];
        foreach (explode("\n", $text) as $k => $line) {
            $rpr = '<w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Nirmala UI"/>' . (!empty($o['b']) ? '<w:b/><w:bCs/>' : '') . (!empty($o['color']) ? '<w:color w:val="' . $o['color'] . '"/>' : '') . '<w:sz w:val="' . ($o['sz'] ?? 19) . '"/><w:szCs w:val="' . ($o['sz'] ?? 19) . '"/>';
            $runs[] = '<w:r><w:rPr>' . $rpr . '</w:rPr>' . ($k ? '<w:br/>' : '') . '<w:t xml:space="preserve">' . $x($line) . '</w:t></w:r>';
        }
        return '<w:p><w:pPr><w:spacing w:before="' . ($o['before'] ?? 0) . '" w:after="' . ($o['after'] ?? 40) . '"/><w:jc w:val="' . ($o['jc'] ?? 'left') . '"/></w:pPr>' . implode('', $runs) . '</w:p>';
    };
    // $head: header labels, $rows: array of arrays, $w: column widths (twips), $al: 'left'|'right' per column
    $table = function (array $head, array $rows, array $w, array $al) use ($para): string {
        $cell = function ($t, $i, $isHead) use ($w, $al, $para) {
            $shd = $isHead ? '<w:shd w:val="clear" w:color="auto" w:fill="0B6E5F"/>' : '';
            $p = $para((string)$t, ['b' => $isHead, 'color' => $isHead ? 'FFFFFF' : null, 'sz' => 18, 'jc' => $al[$i]]);
            return '<w:tc><w:tcPr><w:tcW w:w="' . $w[$i] . '" w:type="dxa"/>' . $shd . '</w:tcPr>' . $p . '</w:tc>';
        };
        $b = fn($n) => '<w:' . $n . ' w:val="single" w:sz="4" w:space="0" w:color="BFC9CF"/>';
        $xml = '<w:tbl><w:tblPr><w:tblW w:w="' . array_sum($w) . '" w:type="dxa"/><w:tblBorders>' . $b('top') . $b('left') . $b('bottom') . $b('right') . $b('insideH') . $b('insideV')
             . '</w:tblBorders><w:tblLayout w:type="fixed"/><w:tblCellMar><w:left w:w="80" w:type="dxa"/><w:right w:w="80" w:type="dxa"/></w:tblCellMar></w:tblPr><w:tblGrid>'
             . implode('', array_map(fn($c) => '<w:gridCol w:w="' . $c . '"/>', $w)) . '</w:tblGrid>';
        $xml .= '<w:tr><w:trPr><w:tblHeader/></w:trPr>' . implode('', array_map(fn($t, $i) => $cell($t, $i, true), $head, array_keys($head))) . '</w:tr>';
        foreach ($rows as $r) $xml .= '<w:tr><w:trPr><w:cantSplit/></w:trPr>' . implode('', array_map(fn($t, $i) => $cell($t, $i, false), $r, array_keys($r))) . '</w:tr>';
        return $xml . '</w:tbl>';
    };
    $h = fn($t) => $para($t, ['b' => true, 'sz' => 26, 'color' => '0B6E5F', 'before' => 280, 'after' => 100]);

    $body  = $para(report_brand(), ['b' => true, 'sz' => 36, 'color' => '172A3A', 'after' => 20]);
    $body .= $para(t('rep.heading') . ' — ' . $stall['name'], ['b' => true, 'sz' => 26, 'after' => 20]);
    $body .= $para(t('exp.period') . ': ' . $period . ($filters ? '   |   ' . implode(', ', $filters) : ''), ['sz' => 19, 'color' => '5F7080', 'after' => 0]);
    $body .= $para(t('exp.generated') . ': ' . $generated, ['sz' => 17, 'color' => '5F7080', 'after' => 60]);

    $body .= $h(t('exp.summary'));
    $body .= $table([t('exp.details'), t('exp.value')], [
        [t('rep.total_orders'), (string)(int)$sum['c']], [t('rep.total_sales'), money($sum['amt'])], [t('exp.items_sold_qty'), (string)(int)$sum['q']],
        ...(wt_on() ? [[t('rep.total_weight'), weight_fmt($sum['w'])]] : []),
        ...($SR ? [[t('dash.sold_amt'), money($pend['samt']) . '  (' . t('rep.n_items', ['n' => (int)$pend['sq']]) . ')'],
        [t('dash.pending_amt'), money($pend['pamt']) . '  (' . t('rep.pending_orders', ['n' => (int)$pend['po'], 'q' => (int)$pend['pq']]) . ')']] : []),
        [t('pay.cash'), money($byPay['cash']['amt'] ?? 0) . '  (' . t('rep.n_orders', ['n' => (int)($byPay['cash']['c'] ?? 0)]) . ')'],
        [t('pay.online'), money($byPay['online']['amt'] ?? 0) . '  (' . t('rep.n_orders', ['n' => (int)($byPay['online']['c'] ?? 0)]) . ')'],
    ], [4500, 4500], ['left', 'right']);

    $body .= $h(t('rep.by_user'));
    $body .= $byUser ? $table([t('role.user'), t('th.orders'), t('pay.cash'), t('pay.online'), t('th.amount')],
        array_map(fn($r) => [$r['n'], (string)(int)$r['c'], money($r['cash']), money($r['online']), money($r['amt'])], $byUser), [4000, 1500, 2500, 2500, 2800], ['left', 'right', 'right', 'right', 'right'])
        : $para(t('rep.no_sales'));

    if ($SR) $body .= $h(t('rep.by_seller'));
    if ($SR) $body .= $bySeller ? $table([t('role.seller'), t('th.orders'), t('rep.items_sold'), t('th.other_qty'), t('th.amount')],
        array_map(fn($r) => [$r['n'], (string)(int)$r['c'], (string)(int)$r['q'], (string)(int)$r['oq'], money($r['amt'])], $bySeller), [4500, 1500, 2000, 2500, 2500], ['left', 'right', 'right', 'right', 'right'])
        : $para(t('rep.no_sales'));

    $body .= $h(t('rep.item_wise'));
    $body .= $byItem ? ($SR ? $table([t('th.item'), t('th.ordered'), t('th.amount'), t('th.delivered'), t('th.sold_amt'), t('th.pending')],
        array_map(fn($r) => [$r['n'], (string)(int)$r['q'], money($r['amt']), (string)(int)$r['sq'], money($r['samt']), (string)(int)$r['pq']], $byItem), [5000, 1500, 2300, 1500, 2300, 1500], ['left', 'right', 'right', 'right', 'right', 'right'])
        : $table([t('th.item'), t('th.ordered'), t('th.amount')], array_map(fn($r) => [$r['n'], (string)(int)$r['q'], money($r['amt'])], $byItem), [6500, 2500, 3500], ['left', 'right', 'right']))
        : $para(t('rep.no_sales'));

    $body .= $h(t('rep.day_wise'));
    $body .= $byDay ? $table([t('th.date'), t('th.orders'), t('th.amount')],
        array_map(fn($r) => [fmt_date(strtotime($r['d'])), (string)(int)$r['c'], money($r['amt'])], $byDay), [4000, 2000, 3500], ['left', 'right', 'right'])
        : $para(t('rep.no_sales'));

    $sect = '<w:sectPr><w:pgSz w:w="16838" w:h="11906" w:orient="landscape"/><w:pgMar w:top="720" w:right="720" w:bottom="720" w:left="720" w:header="360" w:footer="360" w:gutter="0"/></w:sectPr>';
    $doc = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>' . $body . $sect . '</w:body></w:document>';

    $tmp = tempnam(sys_get_temp_dir(), 'rpt');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
    $zip->addFromString('word/document.xml', $doc);
    $zip->close();

    $name = 'sales-report-stall' . (int)$stall['id'] . '-' . ($date ?: $from . '_to_' . $to) . '.docx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp); unlink($tmp);
    exit;
}

/* =====================================================  EXCEL (.xlsx)  ===================================================== */
if ($format === 'xlsx') {
    if (!class_exists('ZipArchive')) { http_response_code(500); exit(t('exp.err_zip')); }
    $x = fn($v) => htmlspecialchars(preg_replace('/[^\P{C}\n]/u', '', (string)$v), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $col = function (int $i): string { $s = ''; for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s; return $s; };
    // cell = string | int/float (a number) | ['v' => value, 's' => style]; styles: 1 header, 2 bold, 3 title, 4 money, 5 integer
    $sheetXml = function (array $rows, array $widths) use ($x, $col): string {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"/></sheetViews><cols>';
        foreach ($widths as $i => $w) $xml .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . $w . '" customWidth="1"/>';
        $xml .= '</cols><sheetData>';
        foreach ($rows as $ri => $row) {
            $xml .= '<row r="' . ($ri + 1) . '">';
            foreach ($row as $ci => $c) {
                $st = 0; if (is_array($c)) { $st = $c['s'] ?? 0; $c = $c['v']; }
                $ref = $col($ci) . ($ri + 1);
                if ($c === '' || $c === null) continue;
                if (is_int($c) || is_float($c)) $xml .= '<c r="' . $ref . '"' . ($st ? ' s="' . $st . '"' : '') . '><v>' . $c . '</v></c>';
                else $xml .= '<c r="' . $ref . '" t="inlineStr"' . ($st ? ' s="' . $st . '"' : '') . '><is><t xml:space="preserve">' . $x($c) . '</t></is></c>';
            }
            $xml .= '</row>';
        }
        return $xml . '</sheetData></worksheet>';
    };
    $H  = fn(array $labels) => array_map(fn($l) => ['v' => $l, 's' => 1], $labels);
    $M  = fn($v) => ['v' => (float)$v, 's' => 4];
    $N  = fn($v) => ['v' => (int)$v, 's' => 5];
    $title = [[['v' => report_brand() . ' — ' . $stall['name'], 's' => 3]], [['v' => t('rep.heading'), 's' => 2]],
              [t('exp.period') . ': ' . $period . ($filters ? '   |   ' . implode(', ', $filters) : '')], [t('exp.generated') . ': ' . $generated], []];

    $sheets = [];
    $sheets[t('exp.summary')] = [array_merge($title, [
        $H([t('exp.details'), t('exp.value')]),
        [t('rep.total_orders'), $N($sum['c'])], [t('rep.total_sales'), $M($sum['amt'])], [t('exp.items_sold_qty'), $N($sum['q'])], ...(wt_on() ? [[t('rep.total_weight'), weight_fmt($sum['w'])]] : []),
        ...($SR ? [[t('dash.sold_amt'), $M($pend['samt'])], [t('exp.sold_qty'), $N($pend['sq'])],
        [t('dash.pending_amt'), $M($pend['pamt'])], [t('exp.pending_qty'), $N($pend['pq'])], [t('exp.pending_orders'), $N($pend['po'])]] : []),
        [t('pay.cash') . ' (' . t('rep.n_orders', ['n' => (int)($byPay['cash']['c'] ?? 0)]) . ')', $M($byPay['cash']['amt'] ?? 0)],
        [t('pay.online') . ' (' . t('rep.n_orders', ['n' => (int)($byPay['online']['c'] ?? 0)]) . ')', $M($byPay['online']['amt'] ?? 0)],
    ]), [38, 24]];
    $sheets[t('rep.by_user')] = [array_merge($title, [$H([t('role.user'), t('th.orders'), t('pay.cash'), t('pay.online'), t('th.amount')])],
        array_map(fn($r) => [$r['n'], $N($r['c']), $M($r['cash']), $M($r['online']), $M($r['amt'])], $byUser)), [28, 10, 16, 16, 16]];
    if ($SR) $sheets[t('rep.by_seller')] = [array_merge($title, [$H([t('role.seller'), t('th.orders'), t('rep.items_sold'), t('th.other_qty'), t('th.amount')])],
        array_map(fn($r) => [$r['n'], $N($r['c']), $N($r['q']), $N($r['oq']), $M($r['amt'])], $bySeller)), [28, 10, 14, 22, 16]];
    $sheets[t('rep.item_wise')] = $SR ? [array_merge($title, [$H([t('th.item'), t('th.ordered'), t('th.amount'), t('th.delivered'), t('th.sold_amt'), ...(wt_on() ? [t('th.weight')] : [])])],
        array_map(fn($r) => [$r['n'], $N($r['q']), $M($r['amt']), $N($r['sq']), $M($r['samt']), $N($r['pq']), ...(wt_on() ? [weight_fmt($r['w'])] : [])], $byItem)), [32, 10, 14, 12, 14, 12, 14]]
        : [array_merge($title, [$H([t('th.item'), t('th.ordered'), t('th.amount'), ...(wt_on() ? [t('th.weight')] : [])])],
        array_map(fn($r) => [$r['n'], $N($r['q']), $M($r['amt']), ...(wt_on() ? [weight_fmt($r['w'])] : [])], $byItem)), [32, 10, 14, 14]];
    $sheets[t('rep.day_wise')] = [array_merge($title, [$H([t('th.date'), t('th.orders'), t('th.amount')])],
        array_map(fn($r) => [fmt_date(strtotime($r['d'])), $N($r['c']), $M($r['amt'])], $byDay)), [20, 10, 16]];

    $files = []; $wbSheets = ''; $wbRels = ''; $ct = ''; $used = []; $n = 0;
    foreach ($sheets as $name => [$rows, $widths]) {
        $n++;
        $nm = mb_substr(trim(preg_replace('/[\[\]:*?\/\\\\]/u', ' ', $name)), 0, 31) ?: 'Sheet' . $n;
        while (in_array(mb_strtolower($nm), $used, true)) $nm = mb_substr($nm, 0, 28) . ' ' . $n;
        $used[] = mb_strtolower($nm);
        $files['xl/worksheets/sheet' . $n . '.xml'] = $sheetXml($rows, $widths);
        $wbSheets .= '<sheet name="' . $x($nm) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
        $wbRels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
        $ct .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
    }
    $wbRels .= '<Relationship Id="rId' . ($n + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
    $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts>'
        . '<fonts count="4"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="14"/><color rgb="FF0B6E5F"/><name val="Calibri"/></font></fonts>'
        . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF0B6E5F"/><bgColor indexed="64"/></patternFill></fill></fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="6"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
        . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        . '<xf numFmtId="1" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';

    $tmp = tempnam(sys_get_temp_dir(), 'rpt');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' . $ct . '</Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $wbSheets . '</sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $wbRels . '</Relationships>');
    $zip->addFromString('xl/styles.xml', $styles);
    foreach ($files as $fn => $xml) $zip->addFromString($fn, $xml);
    $zip->close();

    $name = 'sales-report-stall' . (int)$stall['id'] . '-' . ($date ?: $from . '_to_' . $to) . '.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp); unlink($tmp);
    exit;
}

/* ============================  PDF  (print-ready page: use "Save as PDF" in the browser) ============================ */
?><!DOCTYPE html>
<html lang="<?= e(current_lang()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?= pdf_title('Stall-Report_' . $stall['name'] . '_' . ($date ?: $from . '_to_' . $to) . ($filters ? '_' . implode('_', $filters) : '')) ?>
<style>
  @page{size:A4 portrait;margin:10mm}
  *{box-sizing:border-box}
  body{margin:0;font:12px/1.4 system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans","Noto Sans Gujarati","Noto Sans Devanagari","Nirmala UI","Shruti","Mangal",sans-serif;color:#172a3a;background:#fff}
  .bar{position:sticky;top:0;background:#172a3a;color:#fff;padding:.6rem 1rem;display:flex;gap:.8rem;align-items:center;flex-wrap:wrap}
  .bar span{flex:1;font-size:13px}.bar button{font:inherit;font-weight:600;border:0;border-radius:6px;padding:.45rem .9rem;cursor:pointer}
  .bar .p{background:#0b6e5f;color:#fff}.bar .c{background:transparent;color:#fff;border:1px solid #fff5}
  body{background:#dfe5e9}
  .page{width:210mm;max-width:100%;margin:14px auto;padding:10mm;background:#fff;box-shadow:0 2px 12px rgba(0,0,0,.18);min-height:297mm}
  h1{font-size:20px;margin:0}h2{font-size:14px;margin:18px 0 6px;color:#0b6e5f}
  .sub{color:#5f7080;margin:2px 0}
  table{width:100%;border-collapse:collapse;margin-bottom:4px}
  th{background:#0b6e5f;color:#fff;text-align:left;padding:5px 7px;font-size:11px}
  td{padding:5px 7px;border-bottom:1px solid #d5dde2;vertical-align:top}
  tr{break-inside:avoid}thead{display:table-header-group}
  .r{text-align:right}td.r{font-size:1.12em;font-weight:600;color:#000}.mono{font-family:ui-monospace,Menlo,Consolas,monospace;font-weight:700}
  .cards{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin-top:10px}
  .cards div{border:1px solid #d5dde2;border-radius:6px;padding:6px 9px}.cards span{display:block;color:#5f7080;font-size:10.5px}.cards b{font-size:15.5px;font-weight:800;color:#000}
  .small{font-size:10.5px;color:#5f7080}
  @media print{body{background:#fff}.bar{display:none}.page{width:auto;max-width:none;margin:0;padding:0;box-shadow:none;min-height:0}th{-webkit-print-color-adjust:exact;print-color-adjust:exact}}
</style>
</head>
<body>
<div class="bar"><span><?= e(t('exp.pdf_hint')) ?></span>
  <button class="p" onclick="window.print()"><?= e(t('exp.print_btn')) ?></button><button class="c" onclick="window.close()"><?= e(t('common.close')) ?></button></div>
<div class="page">
  <h1><?= e(report_brand()) ?> — <?= e($stall['name']) ?></h1>
  <div class="sub"><b><?= e(t('rep.heading')) ?></b></div>
  <div class="sub"><?= e(t('exp.period')) ?>: <?= e($period) ?><?= $filters ? ' &nbsp;|&nbsp; ' . e(implode(', ', $filters)) : '' ?></div>
  <div class="sub small"><?= e(t('exp.generated')) ?>: <?= e($generated) ?></div>

  <div class="cards">
    <div><span><?= e(t('rep.total_orders')) ?></span><b><?= (int)$sum['c'] ?></b></div>
    <div><span><?= e(t('rep.total_sales')) ?></span><b><?= e(money($sum['amt'])) ?></b></div>
    <div><span><?= e(t('rep.items_sold')) ?></span><b><?= (int)$sum['q'] ?></b></div>
    <?php if (wt_on()): ?><div><span><?= e(t('rep.total_weight')) ?></span><b><?= e(weight_fmt($sum['w'])) ?></b></div><?php endif; ?>
    <?php if ($SR): ?><div><span><?= e(t('dash.sold_amt')) ?></span><b><?= e(money($pend['samt'])) ?></b></div>
    <div><span><?= e(t('dash.pending_amt')) ?></span><b><?= e(money($pend['pamt'])) ?></b></div><?php endif; ?>
    <div><span><?= e(t('pay.cash')) ?> (<?= (int)($byPay['cash']['c'] ?? 0) ?>)</span><b><?= e(money($byPay['cash']['amt'] ?? 0)) ?></b></div>
    <div><span><?= e(t('pay.online')) ?> (<?= (int)($byPay['online']['c'] ?? 0) ?>)</span><b><?= e(money($byPay['online']['amt'] ?? 0)) ?></b></div>
  </div>

  <h2><?= e(t('rep.by_user')) ?></h2>
  <?php if ($byUser): ?>
  <table><thead><tr><th><?= e(t('role.user')) ?></th><th class="r"><?= e(t('th.orders')) ?></th><th class="r"><?= e(t('pay.cash')) ?></th><th class="r"><?= e(t('pay.online')) ?></th><th class="r"><?= e(t('th.amount')) ?></th></tr></thead><tbody>
    <?php foreach ($byUser as $r): ?><tr><td><?= e($r['n']) ?></td><td class="r"><?= (int)$r['c'] ?></td><td class="r"><?= e(money($r['cash'])) ?></td><td class="r"><?= e(money($r['online'])) ?></td><td class="r"><?= e(money($r['amt'])) ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <?php else: ?><p class="small"><?= e(t('rep.no_sales')) ?></p><?php endif; ?>

  <?php if ($SR): ?><h2><?= e(t('rep.by_seller')) ?></h2>
  <?php if ($bySeller): ?>
  <table><thead><tr><th><?= e(t('role.seller')) ?></th><th class="r"><?= e(t('th.orders')) ?></th><th class="r"><?= e(t('rep.items_sold')) ?></th><th class="r"><?= e(t('th.other_qty')) ?></th><th class="r"><?= e(t('th.amount')) ?></th></tr></thead><tbody>
    <?php foreach ($bySeller as $r): ?><tr><td><?= e($r['n']) ?></td><td class="r"><?= (int)$r['c'] ?></td><td class="r"><?= (int)$r['q'] ?></td><td class="r"><?= (int)$r['oq'] ?></td><td class="r"><?= e(money($r['amt'])) ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <?php else: ?><p class="small"><?= e(t('rep.no_sales')) ?></p><?php endif; endif; ?>

  <h2><?= e(t('rep.item_wise')) ?></h2>
  <?php if ($byItem): ?>
  <table><thead><tr><th><?= e(t('th.item')) ?></th><th class="r"><?= e(t('th.ordered')) ?></th><th class="r"><?= e(t('th.amount')) ?></th><?php if ($SR): ?><th class="r"><?= e(t('th.delivered')) ?></th><th class="r"><?= e(t('th.sold_amt')) ?></th><th class="r"><?= e(t('th.pending')) ?></th><?php endif; ?></tr></thead><tbody>
    <?php foreach ($byItem as $r): ?><tr><td><?= e($r['n']) ?></td><td class="r"><?= (int)$r['q'] ?></td><td class="r"><?= e(money($r['amt'])) ?></td><?php if ($SR): ?><td class="r"><?= (int)$r['sq'] ?></td><td class="r"><?= e(money($r['samt'])) ?></td><td class="r"><?= (int)$r['pq'] ?></td><?php endif; ?></tr><?php endforeach; ?>
  </tbody></table>
  <?php else: ?><p class="small"><?= e(t('rep.no_sales')) ?></p><?php endif; ?>

  <h2><?= e(t('rep.day_wise')) ?></h2>
  <?php if ($byDay): ?>
  <table><thead><tr><th><?= e(t('th.date')) ?></th><th class="r"><?= e(t('th.orders')) ?></th><th class="r"><?= e(t('th.amount')) ?></th></tr></thead><tbody>
    <?php foreach ($byDay as $r): ?><tr><td><?= e(fmt_date(strtotime($r['d']))) ?></td><td class="r"><?= (int)$r['c'] ?></td><td class="r"><?= e(money($r['amt'])) ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <?php else: ?><p class="small"><?= e(t('rep.no_sales')) ?></p><?php endif; ?>

</div>
<script>window.addEventListener('load', function(){ setTimeout(function(){ window.print(); }, 400); });</script>
</body>
</html>
