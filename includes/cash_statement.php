<?php
/**
 * Cash Collection Report as one statement:
 *   title (grand total) > stall (stall total) > round (round total) > category amounts.
 * Online collection is shown as the last line of the LAST round (it has no round of its own) and is included in that round's total.
 * A stall without cash rounds (book stall) shows only its Online line.
 * Returns ['rows' => [...], 'grand' => float]. Row: ['t' => title|stall|round|cat|blank, 'label' => string, 'sub' => string, 'amount' => float|null]
 */
const STATEMENT_CAT_KEY = ['nasta' => 'cash.st_garam', 'namkeen' => 'cash.st_namkin', 'ice' => 'cash.st_ice'];   // Garam Item, Namkin, Ice Cream & Cold Drinks (the categories you create show their own name)
function statement_cat_label(string $c, int $sid = 0): string {
    if ($sid > 0 && count($m = cgrp_cats($sid, $c)) > 1) return implode(' + ', array_map(fn($x) => statement_cat_label($x), $m));   // a group of Scan & Delivery categories
    return cat_name($c); }   // always the name of the category itself (the same name as on every other page)

function cash_statement(PDO $pdo, string $from, string $to, int $onlyStall = 0): array {
    $w = 'entry_date BETWEEN ? AND ?'; $p = [$from, $to];
    $w .= ' AND stall_id IN (SELECT id FROM stalls WHERE event_id = ' . (int)ev() . ')';   // this event only
    $cash = [];   // stall => round => category => amount
    $st = $pdo->prepare("SELECT stall_id, round_no, category, SUM(total) s FROM cash_entries WHERE $w GROUP BY stall_id, round_no, category"); $st->execute($p);
    foreach ($st->fetchAll() as $r) { $k = cgrp_key((int)$r['stall_id'], (string)$r['category']); $cash[(int)$r['stall_id']][(int)$r['round_no']][$k] = ($cash[(int)$r['stall_id']][(int)$r['round_no']][$k] ?? 0.0) + (float)$r['s']; }
    $online = [];
    $oc = online_cat_ready();   // online money by category (legacy rows without a category are one plain "Online" line)
    $st = $pdo->prepare("SELECT stall_id, " . ($oc ? "COALESCE(category, '')" : "''") . " cat, SUM(amount) s FROM online_collections WHERE $w GROUP BY stall_id, cat"); $st->execute($p);
    foreach ($st->fetchAll() as $r) { $k = (string)$r['cat'] === '' ? '' : cgrp_key((int)$r['stall_id'], (string)$r['cat']); $online[(int)$r['stall_id']][$k] = ($online[(int)$r['stall_id']][$k] ?? 0.0) + (float)$r['s']; }

    $stalls = $pdo->query('SELECT id, name, type FROM stalls WHERE event_id = ' . ev() . ' ORDER BY type, id')->fetchAll();
    $rounds = cash_rounds_for_report($pdo, $from, $to, $onlyStall); $lastNo = $rounds ? array_key_last($rounds) : 0;
    $rows = []; $grand = 0.0; $blocks = [];
    foreach ($stalls as $s) {
        $sid = (int)$s['id'];
        if ($onlyStall && $sid !== $onlyStall) continue;
        $showRounds = $s['type'] === 'food' || !empty($cash[$sid]);
        $onBy = $online[$sid] ?? []; $on = array_sum($onBy); $sTotal = 0.0; $b = [['t' => 'stall', 'label' => $s['name'], 'sub' => '', 'amount' => 0.0]];
        if ($showRounds) {
            $pos = 0;
            $sCats = array_values(array_filter(cat_all(), function ($c) use ($sid, $cash) { if (stall_cat_ok($sid, $c) && in_array($c, cash_stall_cats($sid), true)) return true; foreach ($cash[$sid] ?? [] as $r) if (isset($r[$c])) return true; return false; }));   // the stall's categories + any that has data
            foreach ($rounds as $n => $_rd) { $pos++;
                $rt = 0.0; $lines = [];
                foreach ($sCats as $c) { $a = $cash[$sid][$n][$c] ?? 0.0; $rt += $a; $lines[] = ['t' => 'cat', 'label' => statement_cat_label($c, $sid), 'sub' => '', 'amount' => $a]; }
                if ($n === $lastNo) { $rt += $on;
                    foreach ($sCats as $c) $lines[] = ['t' => 'cat', 'label' => t('cash.st_online') . ' (' . statement_cat_label($c, $sid) . ')', 'sub' => '', 'amount' => $onBy[$c] ?? 0.0];
                    if (!empty($onBy[''])) $lines[] = ['t' => 'cat', 'label' => t('cash.st_online'), 'sub' => '', 'amount' => $onBy['']];
                    foreach ($onBy as $c => $a) if ($c !== '' && !in_array($c, $sCats, true)) $lines[] = ['t' => 'cat', 'label' => t('cash.st_online') . ' (' . statement_cat_label($c, $sid) . ')', 'sub' => '', 'amount' => $a]; }
                $b[] = ['t' => 'round', 'label' => t('cash.round') . ' - ' . $pos, 'sub' => round_label($n), 'amount' => $rt];
                foreach ($lines as $l) $b[] = $l;
                $b[] = ['t' => 'blank'];
                $sTotal += $rt;
            }
        } else {
            foreach ($onBy as $c => $a) $b[] = ['t' => 'cat', 'label' => t('cash.st_online') . ($c !== '' ? ' (' . statement_cat_label((string)$c) . ')' : ''), 'sub' => '', 'amount' => $a, 'lvl' => 1];
            if (!$onBy) $b[] = ['t' => 'cat', 'label' => t('cash.st_online'), 'sub' => '', 'amount' => 0.0, 'lvl' => 1];
            $b[] = ['t' => 'blank'];
            $sTotal += $on;
        }
        $b[0]['amount'] = $sTotal; $grand += $sTotal;
        $blocks[] = $b;
    }
    $rows[] = ['t' => 'title', 'label' => t('cash.st_title'), 'sub' => '', 'amount' => $grand];
    $rows[] = ['t' => 'period', 'label' => t('exp.period') . ': ' . fmt_date(strtotime($from)) . ($from === $to ? '' : ' – ' . fmt_date(strtotime($to)))];
    $rows[] = ['t' => 'blank'];
    foreach ($blocks as $b) foreach ($b as $r) $rows[] = $r;
    return ['rows' => $rows, 'grand' => $grand];
}

/** Excel (.xlsx) of the statement: the same staircase layout (amount columns D..G) */
function cash_statement_xlsx(array $st, string $filename): void {
    if (!class_exists('ZipArchive')) { http_response_code(500); exit(t('exp.err_zip')); }
    $x = fn($v) => htmlspecialchars(preg_replace('/[^\P{C}\n]/u', '', (string)$v), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $cell = function (string $ref, $v, int $s = 0) use ($x): string {
        if ($v === '' || $v === null) return '';
        if (is_float($v) || is_int($v)) return '<c r="' . $ref . '" s="' . $s . '"><v>' . $v . '</v></c>';
        return '<c r="' . $ref . '" s="' . $s . '" t="inlineStr"><is><t xml:space="preserve">' . $x($v) . '</t></is></c>';
    };
    // columns: A,B,C = names (3 levels), D = category amounts / "Total" label of a round, E = round total / "Total" label of a stall, F = stall total / "Total" label of the title, G = grand total
    // styles: 0 normal, 1 bold, 2 money, 3 money bold, 4 title, 5 italic
    $data = ''; $r = 0; $T = t('common.total');
    foreach ($st['rows'] as $row) {
        $r++; $c = '';
        switch ($row['t']) {
            case 'title':  $c = $cell("A$r", book_title($row['label']), 4) . $cell("F$r", $T, 1) . $cell("G$r", (float)$row['amount'], 3); break;
            case 'period': $c = $cell("A$r", $row['label'], 5); break;
            case 'stall':  $c = $cell("A$r", $row['label'], 1) . $cell("E$r", $T, 1) . $cell("F$r", (float)$row['amount'], 3); break;
            case 'round':  $c = $cell("B$r", $row['label'] . ($row['sub'] !== '' ? ' (' . $row['sub'] . ')' : ''), 1) . $cell("D$r", $T, 1) . $cell("E$r", (float)$row['amount'], 3); break;
            case 'cat':    $c = $cell(isset($row['lvl']) ? "B$r" : "C$r", $row['label'], 0) . $cell("D$r", (float)$row['amount'], 2); break;
        }
        $data .= '<row r="' . $r . '">' . $c . '</row>';
    }
    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0" showGridLines="0"/></sheetViews><cols>'
        . '<col min="1" max="2" width="4" customWidth="1"/><col min="3" max="3" width="30" customWidth="1"/><col min="4" max="7" width="16" customWidth="1"/></cols><sheetData>' . $data . '</sheetData></worksheet>';
    $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts>'
        . '<fonts count="4"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="14"/><name val="Calibri"/></font><font><i/><sz val="10"/><color rgb="FF555555"/><name val="Calibri"/></font></fonts>'
        . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="6"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        . '<xf numFmtId="164" fontId="1" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>'
        . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    $tmp = tempnam(sys_get_temp_dir(), 'cst');
    $zip = new ZipArchive(); $zip->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="' . $x(mb_substr(t('cash.st_title'), 0, 31)) . '" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $zip->addFromString('xl/styles.xml', $styles);
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
    $zip->close();
    bk_xlsx_hook($tmp);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp); unlink($tmp);
    exit;
}

/** The statement as an HTML table (used by the cash report and the stall report) */
function render_cash_statement(array $stmt): void { ?>
  <div class="st-wrap"><table class="statement">
    <colgroup><col class="c-ind"><col class="c-ind"><col class="c-name"><col class="c-amt"><col class="c-amt"><col class="c-amt"><col class="c-amt"></colgroup>
    <tbody>
    <?php foreach ($stmt['rows'] as $r): switch ($r['t']):
      case 'title': ?><tr class="st-title"><td colspan="5"><?= e($r['label']) ?></td><td class="lab"><?= e(t('common.total')) ?></td><td class="amt"><?= e(money($r['amount'])) ?></td></tr><?php break;
      case 'period': ?><tr class="st-period"><td colspan="7"><?= e($r['label']) ?></td></tr><?php break;
      case 'stall': ?><tr class="st-stall"><td colspan="4"><?= e($r['label']) ?></td><td class="lab"><?= e(t('common.total')) ?></td><td class="amt"><?= e(money($r['amount'])) ?></td><td></td></tr><?php break;
      case 'round': ?><tr class="st-round"><td></td><td colspan="2"><?= e($r['label']) ?> <span class="muted small">(<?= e($r['sub']) ?>)</span></td><td class="lab"><?= e(t('common.total')) ?></td><td class="amt"><?= e(money($r['amount'])) ?></td><td></td><td></td></tr><?php break;
      case 'cat': ?><tr class="st-cat"><?php if (isset($r['lvl'])): ?><td></td><td colspan="2"><?php else: ?><td></td><td></td><td><?php endif; ?><?= e($r['label']) ?></td><td class="amt"><?= e(money($r['amount'])) ?></td><td></td><td></td><td></td></tr><?php break;
      default: ?><tr class="st-blank"><td colspan="7"></td></tr><?php
    endswitch; endforeach; ?>
    </tbody>
  </table></div>
<?php }
