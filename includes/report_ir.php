<?php
/**
 * The three money reports (Stall report, Cash report, Cash tally) as plain tables, so that one definition feeds the Excel file, the PDF and the print page.
 * Table: ['title' => string, 'head' => [labels], 'rows' => [cells | ['c' => cells, 'b' => true]], 'align' => ['L'|'R' ...]]
 * A cell is text, an int (a count) or a float (money).
 */
require_once __DIR__ . '/report.php';
require_once __DIR__ . '/cash_statement.php';
require_once __DIR__ . '/tally_data.php';

function ir_cell($c): string { return is_float($c) ? number_format($c, 2) : (string)$c; }

function ir_period(string $from, string $to): string { return fmt_date(strtotime($from)) . ($from === $to ? '' : ' - ' . fmt_date(strtotime($to))); }

/** period of a stock report from the address: a single date (?date=) replaces From / To; nothing = today. Returns [from, to, single date or ''] */
function ir_pick(): array {
    $v = function (string $k): string { $d = $_GET[$k] ?? ''; return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && date('Y-m-d', (int)strtotime($d)) === $d ? $d : ''; };
    if (($one = $v('date')) !== '') return [$one, $one, $one];
    $today = business_date(); $from = $v('from') ?: ($v('to') ?: $today); $to = $v('to') ?: max($today, $from);
    return [$from, max($from, $to), $from === $to ? $from : ''];
}
/** its filter card: Single date, or From + To (typing in one empties the other). $more = further fields */
function ir_filter(string $self, string $from, string $to, string $one, string $more = ''): void { ?>
<form method="get" class="card filters" id="irF">
  <label class="field"><span><?= e(t('rep.f_date')) ?></span><input type="date" name="date" value="<?= e($one) ?>"></label>
  <label class="field"><span><?= e(t('rep.from')) ?></span><input type="date" name="from" value="<?= e($one === '' ? $from : '') ?>"></label>
  <label class="field"><span><?= e(t('rep.to')) ?></span><input type="date" name="to" value="<?= e($one === '' ? $to : '') ?>"></label>
  <?= $more ?>
  <div class="field-actions"><button class="btn btn-primary"><?= e(t('common.apply')) ?></button><a class="btn btn-ghost" href="<?= e($self) ?>"><?= e(t('common.reset')) ?></a></div>
</form>
<script>document.getElementById('irF').addEventListener('input',function(e){var f=this.elements,n=e.target.name;if(!e.target.value)return;if(n==='date')f.from.value=f.to.value='';else if(n==='from'||n==='to')f.date.value='';});</script>
<?php }

/** Cash tally of [from, to] (every category) */
function ir_tally_tables(PDO $pdo, string $from, string $to, string $cat = ''): array {
    $d = tally_data($pdo, $from, $to, $cat); $T = [];
    $diff = fn($a) => (float)$a;
    if (!$d['on']) {   // Cash Collection OFF: only the Coupon Cashiers' money against their orders
        $rows = [];
        foreach ($d['lines'] as $l) {
            $rows[] = [$l['s']['name'], t('pay.cash'), (float)$l['cc'], (float)$l['oc'], $diff($l['cc'] - $l['oc'])];
            $orows = $l['onc'] ?: ['' => ['c' => $l['co'], 'o' => $l['oo']]]; ksort($orows);
            foreach ($orows as $oc => $v) { $vc = (float)($v['c'] ?? 0); $vo = (float)($v['o'] ?? 0); $rows[] = ['', t('pay.online') . ($oc !== '' && cat_valid((string)$oc) ? ' (' . cgrp_name((int)$l['s']['id'], (string)$oc) . ')' : ''), $vc, $vo, $diff($vc - $vo)]; }
            $rows[] = ['c' => ['', t('common.total'), (float)($l['cc'] + $l['co']), (float)($l['oc'] + $l['oo']), $diff($l['cc'] + $l['co'] - $l['oc'] - $l['oo'])], 'b' => true];
        }
        $t = $d['T']; if ($rows) $rows[] = ['c' => [t('tally.grand'), '', (float)($t['cc'] + $t['co']), (float)($t['oc'] + $t['oo']), $diff($t['cc'] + $t['co'] - $t['oc'] - $t['oo'])], 'b' => true];
        $T[] = ['title' => t('tally.by_stall') . ' - ' . ir_period($from, $to), 'head' => [t('common.stall'), '', t('tally.users_col'), t('tally.orders_col'), t('uc.difference')], 'rows' => $rows, 'align' => ['L', 'L', 'R', 'R', 'R']];
        foreach ($d['cset'] as $c) {
            if (empty($d['cc_'][$c])) continue;
            foreach ([['pay.cash', 'uc', 'dc', 'oc'], ['pay.online', 'uo', 'do', 'oo']] as [$ml, $ku, $kd, $ko]) {
                $c1 = []; $S = [0, 0, 0];
                foreach ($d['cc_'][$c] as $i => $a) { $vu = (float)($a[$ku] ?? 0); $vd = (float)($a[$kd] ?? 0); $vo = (float)($a[$ko] ?? 0); $S[0] += $vu; $S[1] += $vd; $S[2] += $vo; $c1[] = [$d['sn'][$i] ?? (string)$i, $vu, $vd, $vo, $vu - $vo]; }
                $c1[] = ['c' => [t('common.total'), $S[0], $S[1], $S[2], $S[0] - $S[2]], 'b' => true];
                $T[] = ['title' => cgrp_name_any($c, array_keys($d['cc_'][$c] ?? [])) . ' - ' . t($ml), 'head' => [t('common.stall'), t('tally.users_col'), t('tally.direct_col'), t('tally.orders_col'), t('uc.difference')], 'rows' => $c1, 'align' => ['L', 'R', 'R', 'R', 'R']];
            }
        }
        $ur = [];
        foreach ($d['urows'] as $u) { $i = (int)$u['id']; $o = (float)(($d['uo'][$i]['cash'] ?? 0) + ($d['uo'][$i]['online'] ?? 0)); $c = (float)(($d['uc'][$i]['cash'] ?? 0) + ($d['uc'][$i]['online'] ?? 0));
            $ur[] = [$u['username'] . ' ' . $u['name'], (string)($u['stall_name'] ?? '-'), $o, $c, $c - $o, (int)($d['uc'][$i]['n'] ?? 0)]; }
        if ($ur) $T[] = ['title' => t('tally.by_user'), 'head' => [t('th.username'), t('common.stall'), t('uc.orders_amt'), t('uc.collected'), t('uc.difference'), t('uc.times')], 'rows' => $ur, 'align' => ['L', 'L', 'R', 'R', 'R', 'R']];
        return $T;
    }
    $rows = [];
    foreach ($d['lines'] as $l) {
        $rows[] = [$l['s']['name'], t('pay.cash'), (float)$l['rc'], (float)$l['cc'], $diff($l['rc'] - $l['cc']), (float)$l['oc']];
        $orows = $l['onc'] ?: ['' => ['r' => $l['ro'], 'c' => $l['co'], 'o' => $l['oo']]]; ksort($orows);
        foreach ($orows as $oc => $v) { $vr = (float)($v['r'] ?? 0); $vc = (float)($v['c'] ?? 0); $vo = (float)($v['o'] ?? 0);
            $rows[] = ['', t('pay.online') . ($oc !== '' && cat_valid((string)$oc) ? ' (' . cgrp_name((int)$l['s']['id'], (string)$oc) . ')' : ''), $vr, $vc, $diff($vr - $vc), $vo]; }
        $rows[] = ['c' => ['', t('common.total'), (float)($l['rc'] + $l['ro']), (float)($l['cc'] + $l['co']), $diff($l['rc'] + $l['ro'] - $l['cc'] - $l['co']), (float)($l['oc'] + $l['oo'])], 'b' => true];
    }
    $t = $d['T'];
    if ($rows) $rows[] = ['c' => [t('tally.grand'), '', (float)($t['rc'] + $t['ro']), (float)($t['cc'] + $t['co']), $diff($t['rc'] + $t['ro'] - $t['cc'] - $t['co']), (float)($t['oc'] + $t['oo'])], 'b' => true];
    $T[] = ['title' => t('tally.by_stall') . ' - ' . ir_period($from, $to), 'head' => [t('common.stall'), '', t('tally.report_col'), t('tally.users_col'), t('uc.difference'), t('tally.orders_col')], 'rows' => $rows, 'align' => ['L', 'L', 'R', 'R', 'R', 'R']];
    foreach ($d['cset'] as $c) {
        if (empty($d['cc_'][$c])) continue; $c1 = []; $c2 = []; $S = ['rc' => 0, 'uc' => 0, 'dc' => 0, 'oc' => 0, 'ro' => 0, 'co' => 0];
        foreach ($d['cc_'][$c] as $i => $a) {
            $rc = (float)($a['rc'] ?? 0); $uu = (float)($a['uc'] ?? 0); $dd = (float)($a['dc'] ?? 0); $oo = (float)($a['oc'] ?? 0); $ro = (float)($a['ro'] ?? 0); $co = (float)(($a['uo'] ?? 0) + ($a['do'] ?? 0));
            $S['rc'] += $rc; $S['uc'] += $uu; $S['dc'] += $dd; $S['oc'] += $oo; $S['ro'] += $ro; $S['co'] += $co; $nm = $d['sn'][$i] ?? (string)$i;
            $c1[] = [$nm, $rc, $uu, $dd, $uu + $dd, $rc - $uu - $dd, $oo]; $c2[] = [$nm, $ro, $co, $ro - $co];
        }
        $c1[] = ['c' => [t('common.total'), (float)$S['rc'], (float)$S['uc'], (float)$S['dc'], (float)($S['uc'] + $S['dc']), (float)($S['rc'] - $S['uc'] - $S['dc']), (float)$S['oc']], 'b' => true];
        $c2[] = ['c' => [t('common.total'), (float)$S['ro'], (float)$S['co'], (float)($S['ro'] - $S['co'])], 'b' => true];
        $nm = cgrp_name_any($c, array_keys($d['cc_'][$c] ?? []));
        $T[] = ['title' => $nm . ' - ' . t('pay.cash'), 'head' => [t('common.stall'), t('tally.report_col'), t('tally.users_col'), t('tally.direct_col'), t('uc.collected'), t('uc.difference'), t('tally.orders_col')], 'rows' => $c1, 'align' => ['L', 'R', 'R', 'R', 'R', 'R', 'R']];
        $T[] = ['title' => $nm . ' - ' . t('pay.online'), 'head' => [t('common.stall'), t('tally.online_rep'), t('tally.online_users'), t('uc.difference')], 'rows' => $c2, 'align' => ['L', 'R', 'R', 'R']];
    }
    $ur = [];
    foreach ($d['urows'] as $u) { $i = (int)$u['id']; $o = (float)(($d['uo'][$i]['cash'] ?? 0) + ($d['uo'][$i]['online'] ?? 0)); $c = (float)(($d['uc'][$i]['cash'] ?? 0) + ($d['uc'][$i]['online'] ?? 0));
        $ur[] = [$u['username'] . ' ' . $u['name'], (string)($u['stall_name'] ?? '-'), $o, $c, $c - $o, (int)($d['uc'][$i]['n'] ?? 0)]; }
    if ($ur) $T[] = ['title' => t('tally.by_user'), 'head' => [t('th.username'), t('common.stall'), t('uc.orders_amt'), t('uc.collected'), t('uc.difference'), t('uc.times')], 'rows' => $ur, 'align' => ['L', 'L', 'R', 'R', 'R', 'R']];
    return $T;
}


/** Dates (business days) that have data: 'stall' | 'cash' | 'tally' */
function ir_dates(PDO $pdo, string $kind): array {
    $e = (int)ev(); $h = (int)DAY_ROLLOVER_HOUR; $S = "SELECT id FROM stalls WHERE event_id = $e"; $q = [];
    $ord = "SELECT DATE(DATE_SUB(o.created_at, INTERVAL $h HOUR)) d FROM orders o WHERE o.stall_id IN ($S)";
    $del = "SELECT DATE(DATE_SUB(d.delivered_at, INTERVAL $h HOUR)) d FROM deliveries d JOIN order_items oi ON oi.id = d.order_item_id JOIN orders o ON o.id = oi.order_id WHERE o.stall_id IN ($S)";
    $cash = "SELECT entry_date d FROM cash_entries WHERE stall_id IN ($S) UNION SELECT entry_date FROM online_collections WHERE stall_id IN ($S)";
    if ($kind === 'stall') $q = [$ord, $del];
    elseif ($kind === 'cash') $q = [$cash];
    else { $q = [cash_role_on() ? $cash : $ord, $ord, "SELECT entry_date FROM user_collections WHERE stall_id IN ($S)"]; if (evb_table_exists('direct_collections')) $q[] = "SELECT entry_date FROM direct_collections WHERE stall_id IN ($S)"; }
    $out = [];
    foreach ($q as $sql) foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $d) if ($d) $out[$d] = true;
    $d = array_keys($out); sort($d); return $d;
}

/* ---------------------------------------------  outputs  --------------------------------------------- */
/** Excel: $sheets = [sheet name => [tables]]. Returns the path of a temp .xlsx (caller deletes it). */
function ir_xlsx(array $sheets): string {
    if (!class_exists('ZipArchive')) return '';
    $x = fn($v) => htmlspecialchars(preg_replace('/[^\P{C}\n]/u', '', (string)$v), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $col = function (int $i): string { $s = ''; for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s; return $s; };
    $files = []; $wb = ''; $rel = ''; $ct = ''; $used = []; $n = 0;
    foreach ($sheets as $name => $tables) {
        $n++; $r = 0; $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><cols><col min="1" max="1" width="42" customWidth="1"/><col min="2" max="10" width="17" customWidth="1"/></cols><sheetData>';
        $cell = function ($ci, $ri, $v, $st) use ($x, $col) {
            if ($v === '' || $v === null) return '';
            $ref = $col($ci) . $ri;
            if (is_float($v)) return '<c r="' . $ref . '" s="' . ($st === 2 ? 5 : 4) . '"><v>' . $v . '</v></c>';
            if (is_int($v)) return '<c r="' . $ref . '" s="' . ($st === 2 ? 2 : 0) . '"><v>' . $v . '</v></c>';
            return '<c r="' . $ref . '" t="inlineStr" s="' . $st . '"><is><t xml:space="preserve">' . $x($v) . '</t></is></c>';
        };
        if ($tables && is_book()) { $r++; $xml .= '<row r="' . $r . '">' . $cell(0, $r, report_brand(), 3) . '</row>'; }   // the store name on top
        foreach ($tables as $t) {
            $r++; $xml .= '<row r="' . $r . '">' . $cell(0, $r, $t['title'], 3) . '</row>';
            $r++; $xml .= '<row r="' . $r . '">'; foreach ($t['head'] as $i => $h) $xml .= '<c r="' . $col($i) . $r . '" t="inlineStr" s="1"><is><t xml:space="preserve">' . $x($h) . '</t></is></c>'; $xml .= '</row>';
            foreach ($t['rows'] as $row) { $b = !empty($row['b']); $cells = $row['c'] ?? $row; $r++; $xml .= '<row r="' . $r . '">'; foreach (array_values($cells) as $i => $v) $xml .= $cell($i, $r, $v, $b ? 2 : 0); $xml .= '</row>'; }
            $r++;
        }
        if (!$tables) { $r++; $xml .= '<row r="1"><c r="A1" t="inlineStr"><is><t>-</t></is></c></row>'; }
        $xml .= '</sheetData></worksheet>';
        $nm = mb_substr(trim(preg_replace('/[\[\]:*?\/\\\\]/u', ' ', (string)$name)), 0, 31) ?: 'Sheet' . $n;
        while (in_array(mb_strtolower($nm), $used, true)) $nm = mb_substr($nm, 0, 27) . ' ' . $n;
        $used[] = mb_strtolower($nm);
        $files["xl/worksheets/sheet$n.xml"] = $xml;
        $wb .= '<sheet name="' . $x($nm) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
        $rel .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
        $ct .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
    }
    $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts>'
        . '<fonts count="4"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="13"/><color rgb="FF0B6E5F"/><name val="Calibri"/></font></fonts>'
        . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF0B6E5F"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="6"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/><xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="164" fontId="2" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    $tmp = tempnam(sys_get_temp_dir(), 'irx'); $zip = new ZipArchive(); $zip->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' . $ct . '</Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $wb . '</sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rel . '<Relationship Id="rId' . ($n + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $zip->addFromString('xl/styles.xml', $styles);
    foreach ($files as $fn => $xml) $zip->addFromString($fn, $xml);
    $zip->close(); return $tmp;
}
/** PDF (Latin text only): $sections = [section heading => [tables]] */
function ir_pdf(string $docTitle, array $sections): string {
    require_once __DIR__ . '/pdf_simple.php';
    $pdf = new SimplePdf(report_brand(), $docTitle . ' - ' . date('d-m-Y H:i'));
    $pdf->heading($docTitle, 16);
    foreach ($sections as $sec => $tables) {
        $pdf->heading((string)$sec, 13);
        if (!$tables) { $pdf->line('-'); continue; }
        foreach ($tables as $t) {
            $pdf->heading($t['title'], 10.5); $n = count($t['head']); $w = array_merge([$n > 2 ? 3 : 4], array_fill(0, $n - 1, $n > 2 ? 1.4 : 2));
            if ($n >= 6 && ($t['align'][1] ?? 'R') === 'L') $w[1] = 1.6;
            $rows = $t['rows'] ? array_map(function ($r) { $c = $r['c'] ?? $r; $c = array_map('ir_cell', $c); return isset($r['c']) ? ['c' => $c, 'b' => !empty($r['b'])] : $c; }, $t['rows']) : [array_fill(0, $n, '-')];
            $pdf->table($t['head'], $rows, $w, $t['align']);
        }
    }
    return $pdf->output();
}
/** Print-ready page (the browser's "Save as PDF" handles every script, also Gujarati / Hindi) */
function ir_print_html(string $title, string $sub, array $tables, string $base = ''): void {   // $base = the name of the PDF
    bk_hook('doc', [$title, $sub, array_map(fn($tb) => $tb + ['k' => 'table'], $tables)]);
    $land = false;   // always A4 portrait
    $wide = false; foreach ($tables as $tb) if (count($tb['head']) > 6) $wide = true;   // many columns: smaller text so that they fit the portrait width
    $W = $land ? '297mm' : '210mm';
    ?><!DOCTYPE html><html lang="<?= e(current_lang()) ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><?= pdf_title($base !== '' ? $base : $title) ?>
<style>@page{size:A4 <?= $land ? 'landscape' : 'portrait' ?>;margin:10mm}*{box-sizing:border-box}
body{margin:0;background:#dfe5e9;font:11px/1.4 system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans","Noto Sans Gujarati","Noto Sans Devanagari","Nirmala UI","Shruti","Mangal",sans-serif;color:#172a3a}
.bar{position:sticky;top:0;z-index:5;background:#172a3a;color:#fff;padding:.6rem 1rem;display:flex;gap:.8rem;align-items:center;flex-wrap:wrap}.bar span{flex:1;font-size:13px}.bar button{font:inherit;font-weight:600;border:0;border-radius:6px;padding:.45rem .9rem;cursor:pointer}.bar .p{background:#0b6e5f;color:#fff}.bar .c{background:transparent;color:#fff;border:1px solid #fff5}
.page{width:<?= $W ?>;max-width:100%;margin:14px auto;background:#fff;padding:10mm;box-shadow:0 2px 12px rgba(0,0,0,.18);min-height:<?= $land ? '210mm' : '297mm' ?>}
h1{font-size:18px;margin:0}h2{font-size:13px;margin:16px 0 5px;color:#0b6e5f}.sub{color:#5f7080;margin:2px 0}table{width:100%;border-collapse:collapse;margin-bottom:4px}th{background:#0b6e5f;color:#fff;text-align:left;padding:4px <?= $wide ? '3px' : '6px' ?>;font-size:<?= $wide ? '9' : '10.5' ?>px}td{font-size:<?= $wide ? '9.5' : '11' ?>px;padding:4px <?= $wide ? '3px' : '6px' ?>;border-bottom:1px solid #d5dde2;vertical-align:top;overflow-wrap:anywhere;white-space:pre-wrap}tr{break-inside:avoid}thead{display:table-header-group}.r{text-align:right}td.r{font-size:<?= $wide ? '10.6' : '12.3' ?>px;font-weight:600;color:#000}tr.b td{font-weight:700;background:#f1f6f4}tr.b td.r{font-weight:800}.small{font-size:10px;color:#5f7080}
@media print{body{background:#fff}.bar{display:none}.page{width:auto;max-width:none;margin:0;padding:0;box-shadow:none;min-height:0}th,tr.b td{-webkit-print-color-adjust:exact;print-color-adjust:exact}}</style></head><body>
<div class="bar"><span><?= e(t('exp.pdf_hint')) ?></span><button class="p" onclick="window.print()"><?= e(t('exp.print_btn')) ?></button><button class="c" onclick="window.close()"><?= e(t('common.close')) ?></button></div>
<div class="page"><h1><?= e(report_brand()) ?></h1><div class="sub"><b><?= e($title) ?></b></div><div class="sub"><?= e($sub) ?> &nbsp;|&nbsp; <?= e(t('exp.generated')) ?>: <?= e(fmt_dt(time())) ?></div>
<?php if (!$tables): ?><p class="small"><?= e(t('tally.none')) ?></p><?php endif; ?>
<?php foreach ($tables as $tb): ?><h2><?= e($tb['title']) ?></h2><table><thead><tr><?php foreach ($tb['head'] as $i => $h): ?><th class="<?= ($tb['align'][$i] ?? 'L') === 'R' ? 'r' : '' ?>"><?= e($h) ?></th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($tb['rows'] as $row): $c = $row['c'] ?? $row; ?><tr class="<?= !empty($row['b']) ? 'b' : '' ?>"><?php foreach (array_values($c) as $i => $v): ?><td class="<?= ($tb['align'][$i] ?? 'L') === 'R' ? 'r' : '' ?>"><?= e(is_float($v) ? money($v) : (string)$v) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
</tbody></table><?php endforeach; ?></div>
<script>window.addEventListener('load', function(){ setTimeout(function(){ window.print(); }, 400); });</script></body></html><?php
    exit;
}
/** Sends a temp xlsx as a download */
function ir_xlsx_download(array $sheets, string $filename): void {
    $p = ir_xlsx($sheets); if ($p === '') { http_response_code(500); exit(t('exp.err_zip')); }
    bk_xlsx_hook($p);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'); header('Content-Disposition: attachment; filename="' . $filename . '"'); header('Content-Length: ' . filesize($p));
    readfile($p); unlink($p); exit;
}

/** Backup reports of an event: for Stall report, Cash report and Cash tally -> one Excel + one PDF each, with the whole date range first and then every date that has data.
 *  Returns [filename => [mime, bytes]] (English text; the PDF has Latin text only). */
function ir_backup_files(int $eid, string $slug): array {
    $GLOBALS['__ev_override'] = $eid; $GLOBALS['__lang_force'] = 'en'; $pdo = db(); $out = [];
    $xm = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    try {
        $kinds = ['tally' => ['Cash tally', fn($f, $t) => ir_tally_tables($pdo, $f, $t)]];   // (Stall report, Cash report, Profit/Loss, Fund report: includes/backup_fmt.php, in the real page formats)
        foreach ($kinds as $k => [$label, $fn]) {
            $dates = ir_dates($pdo, $k); $sheets = []; $secs = [];
            if ($dates) { $all = 'All dates ' . date('d-m', strtotime($dates[0])) . ' to ' . date('d-m', strtotime(end($dates))); $tb = $fn($dates[0], end($dates)); $sheets[$all] = $tb; $secs['Whole range: ' . ir_period($dates[0], end($dates))] = $tb;
                foreach ($dates as $d) { $tb = $fn($d, $d); $sheets[date('d-m-Y', strtotime($d))] = $tb; $secs['Date: ' . fmt_date(strtotime($d))] = $tb; } }
            else { $sheets['No data'] = []; $secs['No data'] = []; }
            $p = ir_xlsx($sheets); if ($p !== '') { $out["$k-report-$slug.xlsx"] = [$xm, file_get_contents($p)]; @unlink($p); }
            $out["$k-report-$slug.pdf"] = ['application/pdf', ir_pdf($label . ' - ' . ev_name(), $secs)];
        }
    } finally { unset($GLOBALS['__ev_override'], $GLOBALS['__lang_force']); }
    return $out;
}

/** Packs [filename => [mime, bytes]] into one zip attachment: ['name.zip' => ['application/zip', bytes]]. Falls back to the plain files when ZipArchive is missing. */
function ir_zip_attach(string $zipName, array $files): array {
    if (!class_exists('ZipArchive')) return $files;
    $tmp = tempnam(sys_get_temp_dir(), 'irz'); $z = new ZipArchive();
    if ($z->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) return $files;
    foreach ($files as $n => [$m, $b]) $z->addFromString($n, $b);
    $z->close(); $d = file_get_contents($tmp); @unlink($tmp);
    return [$zipName => ['application/zip', $d]];
}
