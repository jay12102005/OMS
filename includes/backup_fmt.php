<?php
/**
 * Event backup: the REAL report formats. The report pages (Cash report, Stall report, Profit/Loss, Cash tally, Fund report, Petty Cash summary) are run
 * inside the backup in "capture mode": the page does its normal work (same code, same numbers, same layout) and, instead of sending the download, hands
 * its Excel file / its page blocks over (see bk_hook in bootstrap.php). So the backup files look exactly like the page exports.
 * Every report: one Excel (one sheet for the whole date range + one sheet per date) and one PDF (the same sections).
 */
require_once __DIR__ . '/report_ir.php';
require_once __DIR__ . '/doc_export.php';
require_once __DIR__ . '/pdf_simple.php';
require_once __DIR__ . '/cash_statement.php';
require_once __DIR__ . '/sales_matrix.php';
require_once __DIR__ . '/pl_report.php';
require_once __DIR__ . '/fund.php';
require_once __DIR__ . '/petty_summary.php';

/** Runs a report page (path relative to the app root) with the given GET parameters; returns what it exported, or null */
function bk_run(string $script, array $get): ?BkCaptured {
    $oldG = $_GET; $oldP = $_POST; $oldM = $_SERVER['REQUEST_METHOD'] ?? null; $res = null;
    $_GET = $get; $_POST = []; $_SERVER['REQUEST_METHOD'] = 'GET'; $GLOBALS['__bk_capture'] = true;
    $GLOBALS['__bk_me'] = ['id' => 0, 'name' => 'Backup', 'username' => 'backup', 'role' => 'super_admin', 'stall_id' => null, 'slot' => '', 'event_id' => (int)ev(), 'via_main' => true];
    $lvl = ob_get_level(); ob_start();
    try { (function () use ($script) { include __DIR__ . '/../' . $script; })(); }
    catch (BkCaptured $c) { $res = $c; }
    catch (Throwable $e) { error_log('[OMS backup ' . $script . '] ' . $e->getMessage()); }
    finally { while (ob_get_level() > $lvl) ob_end_clean(); $_GET = $oldG; $_POST = $oldP; if ($oldM !== null) $_SERVER['REQUEST_METHOD'] = $oldM; unset($GLOBALS['__bk_capture'], $GLOBALS['__bk_me']); }
    return ($res && $res->kind !== 'redirect') ? $res : null;
}

/** Several one-sheet Excel files (same generator = same styles) -> one workbook: [sheet name => xlsx bytes] */
function bk_xlsx_merge(array $named): string {
    if (!$named || !class_exists('ZipArchive')) return '';
    $sheets = []; $styles = ''; $used = [];
    foreach ($named as $name => $bytes) {
        $tmp = tempnam(sys_get_temp_dir(), 'bkm'); file_put_contents($tmp, $bytes); $z = new ZipArchive();
        if ($z->open($tmp) !== true) { @unlink($tmp); continue; }
        $xml = $z->getFromName('xl/worksheets/sheet1.xml'); if ($styles === '') $styles = (string)$z->getFromName('xl/styles.xml'); $z->close(); @unlink($tmp);
        if (!$xml) continue;
        $nm = mb_substr(trim(preg_replace('/[\[\]:*?\/\\\\]+/', '-', (string)$name)), 0, 31) ?: 'Sheet'; $base = $nm; $k = 1;
        while (isset($used[strtolower($nm)])) $nm = mb_substr($base, 0, 28) . ' ' . (++$k);
        $used[strtolower($nm)] = true; $sheets[$nm] = $xml;
    }
    if (!$sheets) return '';
    $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
    $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
    $rel = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    $i = 0; foreach ($sheets as $nm => $xml) { $i++;
        $ct .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $wb .= '<sheet name="' . htmlspecialchars($nm, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '" sheetId="' . $i . '" r:id="rId' . $i . '"/>';
        $rel .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>'; }
    $rel .= '<Relationship Id="rId' . ($i + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
    $tmp = tempnam(sys_get_temp_dir(), 'bkx'); $z = new ZipArchive(); $z->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE);
    $z->addFromString('[Content_Types].xml', $ct . '</Types>');
    $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $z->addFromString('xl/workbook.xml', $wb . '</sheets></workbook>'); $z->addFromString('xl/_rels/workbook.xml.rels', $rel); $z->addFromString('xl/styles.xml', $styles);
    $i = 0; foreach ($sheets as $xml) $z->addFromString('xl/worksheets/sheet' . (++$i) . '.xml', $xml);
    $z->close(); $b = (string)file_get_contents($tmp); @unlink($tmp); return $b;
}

/* ---- page blocks -> PDF ---- */
function bk_matrix_block(array $m): array {
    $head = [t('th.item')]; $align = ['L']; foreach ($m['stalls'] as $s) { $head[] = $s['full'] ?? $s['name']; $align[] = 'R'; }
    if (!$m['stalls']) { $head[] = ''; $align[] = 'R'; }
    foreach ($m['split'] ?? [] as $cn) { $head[] = $cn; $align[] = 'R'; }
    foreach ([t(($m['src'] ?? '') === 'godown' ? 'if.godown_out' : 'mx.total_sales'), t('th.rate'), t('th.amount')] as $h) { $head[] = $h; $align[] = 'R'; }
    $n = count($head); $rows = [];
    foreach ($m['items'] as $it) {
        $r = [$it['name']];
        foreach ($m['stalls'] as $s) { $v = (int)$it['per'][$s['id']]; $r[] = ($v || ($m['mode'] ?? '') !== 'range') ? $v : ''; }
        if (!$m['stalls']) $r[] = '';
        foreach ($m['split'] ?? [] as $ck => $_) $r[] = (int)($it['cb'][$ck] ?? 0);
        $r[] = (int)$it['qty']; $r[] = matrix_num((float)$it['rate']); $r[] = matrix_num((float)$it['amt']); $rows[] = $r;
    }
    $sumRow = function (string $lab, string $val, bool $b) use ($n, &$rows) { $r = array_fill(0, $n, ''); $r[0] = $lab; $r[$n - 1] = $val; $rows[] = ['c' => $r, 'b' => $b]; };
    if (!empty($m['cnt'])) {   // Book: every column with its own total count
        [$per, $all, $cb] = matrix_half_totals($m); $rows[] = ['c' => array_merge([t('mx.tot_qty')], array_values($per) ?: [''], array_values($cb), [$all, '', '']), 'b' => true];
        foreach (matrix_amount_rows($m) as [$lab, $per, $cb, $tot]) $rows[] = ['c' => array_merge([$lab], array_map('matrix_num', array_values($per)) ?: [''], array_map('matrix_num', array_values($cb)), ['', '', matrix_num($tot)]), 'b' => true];
    } elseif (($m['mode'] ?? '') === 'range') {
        $r = array_fill(0, $n, ''); $r[0] = t('common.total'); foreach ($m['stalls'] as $i => $s) $r[1 + $i] = matrix_num((float)($m['daytot'][$s['id']] ?? 0));
        $r[$n - 3] = matrix_num((float)$m['sub']); $rows[] = ['c' => $r, 'b' => true];
    }
    foreach (matrix_summary_lines($m) as [$lab, $val, $bold]) $sumRow((string)$lab, matrix_num((float)$val), (bool)$bold);
    if (seller_role_on() && empty($m['filtered'])) { $sumRow(t('mx.unsold'), matrix_num((float)$m['unsold']), true); $sumRow(t('mx.unsold_pack'), matrix_num((float)($m['unsold_pack'] ?? 0)), false); }
    return ['k' => 'table', 'title' => report_brand() . ' - ' . t('rep.heading') . ' - ' . matrix_period($m), 'head' => $head, 'rows' => $rows, 'align' => $align];
}
function bk_pl_block(array $d): array {
    $cur = fn($v) => number_format((float)$v, 2); $showSt = !empty($d['show_stalls']); $prod = ($d['mode'] ?? 'sales') === 'production';
    $head = [t('th.item')]; $align = ['L']; if ($showSt) foreach ($d['stalls'] as $s) { $head[] = $s['name']; $align[] = 'R'; }
    foreach ([$prod ? t('pl.total_prod') : t('pl.total_sales'), (($d['basis'] ?? 'cost') === 'actual' ? t('pl.actual_amt') : t('pl.cost')), t('pl.sales'), t('pl.rate'), t('th.amount')] as $h) { $head[] = $h; $align[] = 'R'; }
    $n = count($head); $rows = []; $tr = fn($v) => rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
    foreach ($d['items'] as $i) {
        $q = (int)$i['qty']; $r = [$i['name']];
        if ($showSt) foreach ($d['stalls'] as $s) { $c = (int)$i['per'][(int)$s['id']]; $r[] = $c ?: ''; }
        $r[] = $q; $r[] = ($q > 0 && $i['cost_set']) ? $tr($i['cost']) : ''; $r[] = $q > 0 ? $tr($i['unit']) : ''; $r[] = $cur($q > 0 ? $i['rate'] : 0); $r[] = $cur($i['amount']); $rows[] = $r;
    }
    $f = function (string $lab, string $val, bool $b = false) use ($n, &$rows) { $r = array_fill(0, $n, ''); $r[0] = $lab; $r[$n - 1] = $val; $rows[] = ['c' => $r, 'b' => $b]; };
    $f(t('mx.sub_total'), $cur($d['sub']), true); $f(t('pl.sponsor_line'), $cur($d['sponsor'])); if ($d['has_pred']) $f(t('pl.pred_line'), $cur($d['pred'])); $f(t('pl.total_pm'), $cur($d['total']), true);
    if (!$prod) {
        foreach ($d['disc'] as $x) $f($x['name'] === '' ? t('pl.item_disc') : t('pl.special_disc', ['name' => $x['name']]), '-' . $cur($x['amt']));
        $f(t('pl.direct_line'), ($d['direct_total'] > 0 ? '-' : '') . $cur($d['direct_total'])); $f(t('pl.direct_coupons'), ($d['cdirect_total'] > 0 ? '-' : '') . $cur($d['cdirect_total']));
        $f(t('pl.grand'), $cur($d['grand']), true);
        if (empty($d['item_id'])) { $f(t('pl.indirect_gives'), $cur($d['gives_total'])); $f(t('pl.indirect_coupons'), $cur($d['coupons_total'])); }
    }
    return ['k' => 'table', 'title' => t('pl.sheet_title') . ' - ' . ($prod ? 'Production' : 'Sales'), 'head' => $head, 'rows' => $rows, 'align' => $align];
}
/** the blocks of a captured page: [title, sub, blocks] */
function bk_blocks(BkCaptured $c): array {
    if ($c->kind === 'doc') return $c->data;
    if ($c->kind === 'matrix') return ['', '', [bk_matrix_block($c->data)]];
    if ($c->kind === 'pl') return ['', '', [bk_pl_block($c->data)]];
    return ['', '', []];
}
/** a long text as several lines of the page width */
function bk_lines(SimplePdf $pdf, string $s, float $size = 9, bool $bold = false): void {
    $words = preg_split('/\s+/', trim(SimplePdf::clean($s))); $cur = '';
    foreach ($words as $w) { $try = $cur === '' ? $w : $cur . ' ' . $w; if ($cur !== '' && $pdf->width($try, $size) > 505) { $pdf->line($cur, $size); $cur = $w; } else $cur = $try; }
    if ($cur !== '') $pdf->line($cur, $size);
}
function bk_render_blocks(SimplePdf $pdf, array $blocks): void {
    foreach ($blocks as $b) {
        switch ($b['k'] ?? 'table') {
            case 'h': $pdf->heading((string)$b['text'], 11); break;
            case 'text': bk_lines($pdf, (string)$b['text'], !empty($b['b']) ? 10 : 9); $pdf->gap(3); break;
            case 'stats': foreach ($b['rows'] as $i => $r) $pdf->cells([[2, (string)$r[0], 'L', !$i], [300, doc_fmt($r[1]), 'R', !$i]], (bool)!$i); $pdf->gap(8); break;
            case 'statement':   // the staircase of the real Cash report: columns A,B (indent) C (name) D..G (amounts), right edges 290 / 365 / 440 / 515
                if (!empty($b['title'])) $pdf->heading((string)$b['title'], 10.5);
                $T = t('common.total'); $D = 290; $E = 365; $F = 440; $G = 515;
                foreach ($b['stmt']['rows'] as $r) switch ($r['t']) {
                    case 'title': $pdf->cells([[0, (string)$r['label'], 'L', true], [$F, $T, 'R', true], [$G, money((float)$r['amount']), 'R', true]], true, 10); break;
                    case 'period': $pdf->cells([[0, (string)$r['label'], 'L']], false, 8); break;
                    case 'stall': $pdf->cells([[0, (string)$r['label'], 'L', true], [$E, $T, 'R', true], [$F, money((float)$r['amount']), 'R', true]], true); break;
                    case 'round': $pdf->cells([[14, $r['label'] . ($r['sub'] !== '' ? ' (' . $r['sub'] . ')' : ''), 'L', true], [$D, $T, 'R', true], [$E, money((float)$r['amount']), 'R', true]]); break;
                    case 'cat': $pdf->cells([[isset($r['lvl']) ? 14 : 28, (string)$r['label'], 'L'], [$D, money((float)$r['amount']), 'R']]); break;
                    default: $pdf->gap(5);
                }
                if (!empty($b['note'])) bk_lines($pdf, (string)$b['note'], 7.5);
                $pdf->gap(6); break;
            default:
                if (!empty($b['title'])) $pdf->heading((string)$b['title'], 10.5);
                $n = count($b['head']); $w = $n === 2 ? [2, 1] : array_merge([2.2], array_fill(0, $n - 1, 1));
                $rows = array_map(function ($r) { $c = array_map('doc_fmt', array_values($r['c'] ?? $r)); return isset($r['c']) ? ['c' => $c, 'b' => !empty($r['b'])] : $c; }, $b['rows'] ?: [array_fill(0, $n, '-')]);
                $pdf->table($b['head'], $rows, $w, $b['align'] ?? array_fill(0, $n, 'L'));
        }
    }
}
/** one PDF of several sections: [section title => captured page] */
function bk_pdf(string $docTitle, array $parts): string {
    $pdf = new SimplePdf(report_brand(), $docTitle . ' - ' . date('d-m-Y H:i')); $pdf->heading($docTitle, 16);
    foreach ($parts as $sec => $c) {
        $pdf->heading((string)$sec, 13);
        if (!$c) { $pdf->line('-'); continue; }
        [$title, $sub, $blocks] = bk_blocks($c);
        if ($sub !== '') $pdf->line($sub, 8);
        bk_render_blocks($pdf, $blocks);
    }
    return $pdf->output();
}

/**
 * One report in the backup: Excel + PDF with the whole date range first, then every date.
 * $script/$fmtKey: the page and its export parameter name; $get: fixed parameters; $dates: dates with data; $modes: [label => extra GET] (e.g. Profit/Loss: Sales + Production)
 */
function bk_format_report(string $label, string $file, string $script, string $fmtKey, array $get, array $dates, array $modes = ['' => []], string $fromKey = 'from', string $toKey = 'to'): array {
    $xm = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    $periods = [];
    if ($dates) { $periods['All dates'] = [$dates[0], end($dates), 'Whole range: ' . ir_period($dates[0], end($dates))];
        foreach ($dates as $d) $periods[date('d-m-Y', strtotime($d))] = [$d, $d, 'Date: ' . fmt_date(strtotime($d))]; }
    $x = []; $p = [];
    foreach ($periods as $name => [$f, $t, $sec]) foreach ($modes as $ml => $extra) {
        $g = array_merge($get, $extra, [$fromKey => $f, $toKey => $t]);
        $cx = bk_run($script, $g + [$fmtKey => 'xlsx']); if ($cx && $cx->kind === 'xlsx') $x[trim($name . ' ' . $ml)] = $cx->data;
        $cp = bk_run($script, $g + [$fmtKey => 'pdf']); if ($cp) $p[trim($sec . ($ml !== '' ? ' - ' . $ml : ''))] = $cp;
    }
    $out = [];
    if ($x) { $b = bk_xlsx_merge($x); if ($b !== '') $out["$file.xlsx"] = [$xm, $b]; }
    $out["$file.pdf"] = ['application/pdf', bk_pdf($label . ' - ' . ev_name(), $p)];
    return $out;
}

/** The report files of an event section in the real page formats (call with the event id; English text) */
function bk_format_files(int $eid, string $slug): array {
    $GLOBALS['__ev_override'] = $eid; $GLOBALS['__lang_force'] = 'en'; $pdo = db(); $out = [];
    try {
        $dc = ir_dates($pdo, 'cash'); $ds = ir_dates($pdo, 'stall');
        if (cash_role_on()) $out += bk_format_report('Cash report', "cash-report-$slug", 'cash/report.php', 'export', [], $dc);
        $out += bk_format_report('Stall report', "stall-report-$slug", 'stall/matrix_export.php', 'format', [], $ds);
        if (pl_ready()) $out += bk_format_report('Profit and Loss', "profit-loss-$slug", 'super/pl_export.php', 'format', [], $ds, ['Sales' => ['mode' => 'sales'], 'Production' => ['mode' => 'production']]);
        if (fund_ready()) {
            $fd = []; foreach (fund_grid($pdo, '2000-01-01', '2099-12-31', 0) as $by) foreach ($by as $d => $_) $fd[$d] = true; $fd = array_keys($fd); sort($fd);
            $out += bk_format_report('Fund report', "fund-report-datewise-$slug", 'super/fund_report.php', 'export', [], $fd);
            $out += bk_format_report('Petty Cash summary', "petty-cash-summary-datewise-$slug", 'super/fund_report.php', 'ps_export', [], ir_dates($pdo, 'tally'), ['' => []], 'ps_from', 'ps_to');
        }
    } finally { unset($GLOBALS['__ev_override'], $GLOBALS['__lang_force']); }
    return $out;
}
