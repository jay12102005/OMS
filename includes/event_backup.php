<?php
/** Backup of ONE event before it is deleted: an Excel workbook (every table of the event, one sheet each) and a PDF summary. */
function evb_table_exists(string $t): bool {
    static $c = [];
    if (!isset($c[$t])) { try { $c[$t] = (bool)db()->query("SHOW TABLES LIKE '" . str_replace("'", '', $t) . "'")->fetchColumn(); } catch (Throwable $e) { $c[$t] = false; } }
    return $c[$t];
}
/** sheet name => [table, sql with ? = event id (all placeholders get the event id)] */
function evb_sheets(): array {
    $S = 'SELECT id FROM stalls WHERE event_id = ?';
    return [
        'Stalls'            => ['stalls',            'SELECT * FROM stalls WHERE event_id = ?'],
        'Users'             => ['users',             'SELECT * FROM users WHERE event_id = ?'],
        'Categories'        => ['categories',        'SELECT * FROM categories WHERE event_id = ?'],
        'Stall categories'  => ['stall_categories',  "SELECT * FROM stall_categories WHERE stall_id IN ($S)"],
        'Items'             => ['items',             'SELECT * FROM items WHERE event_id = ?'],
        'BOM items'         => ['bom_items',         'SELECT * FROM bom_items WHERE event_id = ?'],
        'Recipes'           => ['recipes',           'SELECT r.*, i.name AS item_name FROM recipes r JOIN items i ON i.id = r.item_id WHERE r.event_id = ?'],
        'Recipe items'      => ['recipe_items',      'SELECT x.*, b.name AS bom_name FROM recipe_items x JOIN recipes r ON r.id = x.recipe_id LEFT JOIN bom_items b ON b.id = x.bom_item_id WHERE r.event_id = ? ORDER BY x.recipe_id, x.sort_order'],
        'Manufacture orders' => ['mfg_orders',       'SELECT * FROM mfg_orders WHERE event_id = ?'],
        'Manufacture lines' => ['mfg_order_items',   'SELECT x.* FROM mfg_order_items x JOIN mfg_orders o ON o.id = x.order_id WHERE o.event_id = ?'],
        'Packing'           => ['mfg_packs',         'SELECT x.* FROM mfg_packs x JOIN mfg_orders o ON o.id = x.order_id WHERE o.event_id = ?'],
        'Manufacture raw'   => ['mfg_needs',         'SELECT x.* FROM mfg_needs x JOIN mfg_orders o ON o.id = x.order_id WHERE o.event_id = ?'],
        'Manufacture sent'  => ['mfg_dispatches',    'SELECT * FROM mfg_dispatches WHERE event_id = ?'],
        'Manufacture sent qty' => ['mfg_dispatch_items', 'SELECT x.* FROM mfg_dispatch_items x JOIN mfg_dispatches d ON d.id = x.dispatch_id WHERE d.event_id = ?'],
        'Manufacture sent orders' => ['mfg_dispatch_orders', 'SELECT x.* FROM mfg_dispatch_orders x JOIN mfg_dispatches d ON d.id = x.dispatch_id WHERE d.event_id = ?'],
        'Internal godown'   => ['mfg_internal',      'SELECT i.*, b.name AS bom_name FROM mfg_internal i LEFT JOIN bom_items b ON b.id = i.bom_item_id WHERE i.event_id = ?'],
        'Internal godown log' => ['mfg_internal_log', 'SELECT * FROM mfg_internal_log WHERE event_id = ?'],
        'Raw use and damage' => ['raw_entries', 'SELECT * FROM raw_entries WHERE event_id = ? ORDER BY id'],
        'Raw use items'     => ['raw_entry_items', 'SELECT x.* FROM raw_entry_items x JOIN raw_entries g ON g.id = x.entry_id WHERE g.event_id = ? ORDER BY x.id'],
        'Raw stock log'     => ['mfg_stock_log',     'SELECT l.*, b.name AS bom_name FROM mfg_stock_log l LEFT JOIN bom_items b ON b.id = l.bom_item_id WHERE l.event_id = ?'],
        'Stall stock'       => ['stall_items',       "SELECT si.*, i.name AS item_name FROM stall_items si JOIN items i ON i.id = si.item_id WHERE i.event_id = ?"],
        'Countries'         => ['countries',         'SELECT * FROM countries WHERE event_id = ?'],
        'Item prices'       => ['item_prices',       'SELECT p.*, i.name AS item_name FROM item_prices p JOIN items i ON i.id = p.item_id WHERE i.event_id = ?'],
        'Godown stock log'  => ['godown_log', 'SELECT g.*, i.name AS item_name FROM godown_log g LEFT JOIN items i ON i.id = g.item_id WHERE g.event_id = ?'],
        'Item multi prices' => ['item_multi_prices', 'SELECT p.*, i.name AS item_name FROM item_multi_prices p JOIN items i ON i.id = p.item_id WHERE i.event_id = ?'],
        'Item sellers'      => ['item_sellers',      "SELECT x.*, i.name AS item_name FROM item_sellers x JOIN items i ON i.id = x.item_id WHERE i.event_id = ?"],
        'Menus'             => ['menus',             'SELECT * FROM menus WHERE event_id = ?'],
        'Menu items'        => ['menu_items',        "SELECT x.* FROM menu_items x JOIN menus m ON m.id = x.menu_id WHERE m.event_id = ?"],
        'Orders'            => ['orders',            "SELECT o.*, s.name AS stall_name, u.name AS taken_by FROM orders o JOIN stalls s ON s.id = o.stall_id LEFT JOIN users u ON u.id = o.user_id WHERE s.event_id = ? ORDER BY o.id"],
        'Order items'       => ['order_items',       "SELECT oi.*, o.order_code FROM order_items oi JOIN orders o ON o.id = oi.order_id JOIN stalls s ON s.id = o.stall_id WHERE s.event_id = ? ORDER BY oi.id"],
        'Deliveries'        => ['deliveries',        "SELECT d.*, o.order_code FROM deliveries d JOIN order_items oi ON oi.id = d.order_item_id JOIN orders o ON o.id = oi.order_id JOIN stalls s ON s.id = o.stall_id WHERE s.event_id = ? ORDER BY d.id"],
        'Tables'            => ['dine_tables',       "SELECT * FROM dine_tables WHERE stall_id IN ($S)"],
        'Table bills'       => ['dine_bills',        "SELECT * FROM dine_bills WHERE stall_id IN ($S) ORDER BY id"],
        'Table rounds'      => ['dine_rounds',       "SELECT * FROM dine_rounds WHERE stall_id IN ($S) ORDER BY id"],
        'Table lines'       => ['dine_lines',        "SELECT x.* FROM dine_lines x JOIN dine_bills b ON b.id = x.bill_id WHERE b.stall_id IN ($S) ORDER BY x.id"],
        'Refunds'           => ['refunds',           "SELECT * FROM refunds WHERE stall_id IN ($S) ORDER BY id"],
        'Stock orders'      => ['stock_orders',      "SELECT * FROM stock_orders WHERE stall_id IN ($S) ORDER BY id"],
        'Stock order items' => ['stock_order_items', "SELECT x.* FROM stock_order_items x JOIN stock_orders o ON o.id = x.stock_order_id WHERE o.stall_id IN ($S) ORDER BY x.id"],
        'Stock returns'     => ['stock_returns',     "SELECT * FROM stock_returns WHERE stall_id IN ($S) ORDER BY id"],
        'Stock return items'=> ['stock_return_items',"SELECT x.* FROM stock_return_items x JOIN stock_returns r ON r.id = x.return_id WHERE r.stall_id IN ($S) ORDER BY x.id"],
        'First assign'      => ['stock_first_assign',"SELECT * FROM stock_first_assign WHERE stall_id IN ($S) ORDER BY id"],
        'Fund gives'        => ['fund_gives',        "SELECT * FROM fund_gives WHERE stall_id IN ($S) ORDER BY id"],
        'Fund returns'      => ['fund_returns',      "SELECT * FROM fund_returns WHERE stall_id IN ($S) ORDER BY id"],
        'Cash entries'      => ['cash_entries',      "SELECT * FROM cash_entries WHERE stall_id IN ($S)"],
        'Cash days'         => ['cash_days',         "SELECT * FROM cash_days WHERE stall_id IN ($S)"],
        'Online collections'=> ['online_collections',"SELECT * FROM online_collections WHERE stall_id IN ($S)"],
        'Direct collections'=> ['direct_collections',"SELECT * FROM direct_collections WHERE stall_id IN ($S)"],
        'User collections'  => ['user_collections',  "SELECT * FROM user_collections WHERE stall_id IN ($S)"],
        'Collection unlocks'=> ['collection_unlocks',"SELECT * FROM collection_unlocks WHERE stall_id IN ($S)"],
        'Cash day edits'    => ['cash_day_edits',    "SELECT * FROM cash_day_edits WHERE stall_id IN ($S)"],
        'Audits'            => ['audits',            "SELECT * FROM audits WHERE stall_id IN ($S)"],
        'Audit items'       => ['audit_items',       "SELECT x.* FROM audit_items x JOIN audits a ON a.id = x.audit_id WHERE a.stall_id IN ($S)"],
        'Auditor stalls'    => ['auditor_stalls',    "SELECT * FROM auditor_stalls WHERE stall_id IN ($S)"],
        'Bhet records'      => ['bhet_records',      "SELECT * FROM bhet_records WHERE stall_id IN ($S) ORDER BY id"],
        'Bhet items'        => ['bhet_items',        "SELECT x.* FROM bhet_items x JOIN bhet_records r ON r.id = x.bhet_id WHERE r.stall_id IN ($S) ORDER BY x.id"],
        'Godown POS and use' => ['godown_sales', "SELECT * FROM godown_sales WHERE event_id = ? ORDER BY id"],
        'Godown POS items' => ['godown_sale_items', "SELECT x.* FROM godown_sale_items x JOIN godown_sales g ON g.id = x.sale_id WHERE g.event_id = ? ORDER BY x.id"],
        'Godown bhet records' => ['godown_bhet_records', "SELECT * FROM godown_bhet_records WHERE event_id = ? ORDER BY id"],
        'Godown bhet items' => ['godown_bhet_items', "SELECT x.* FROM godown_bhet_items x JOIN godown_bhet_records r ON r.id = x.bhet_id WHERE r.event_id = ? ORDER BY x.id"],
        'Damage returns'    => ['damage_returns',    "SELECT * FROM damage_returns WHERE stall_id IN ($S) ORDER BY id"],
        'Damage items'      => ['damage_return_items', "SELECT x.* FROM damage_return_items x JOIN damage_returns r ON r.id = x.return_id WHERE r.stall_id IN ($S) ORDER BY x.id"],
        'Refund requests'   => ['refund_requests',   "SELECT * FROM refund_requests WHERE stall_id IN ($S) ORDER BY id"],
        'Refund req items'  => ['refund_request_items', "SELECT x.* FROM refund_request_items x JOIN refund_requests r ON r.id = x.request_id WHERE r.stall_id IN ($S) ORDER BY x.id"],
        'Direct edit req'   => ['direct_edit_requests', "SELECT * FROM direct_edit_requests WHERE stall_id IN ($S) ORDER BY id"],
        'Fund claims'       => ['fund_claims',       'SELECT * FROM fund_claims WHERE event_id = ? ORDER BY id'],
        'Free coupons'      => ['free_coupons',      'SELECT * FROM free_coupons WHERE event_id = ?'],
        'Order gives'       => ['order_gives',       "SELECT x.* FROM order_gives x JOIN orders o ON o.id = x.order_id WHERE o.stall_id IN ($S) ORDER BY x.id"],
        'Order coupons'     => ['order_coupons',     "SELECT x.* FROM order_coupons x JOIN orders o ON o.id = x.order_id WHERE o.stall_id IN ($S) ORDER BY x.id"],
        'Menu combos'       => ['menu_combos',       "SELECT c.* FROM menu_combos c JOIN menus m ON m.id = c.menu_id WHERE m.event_id = ?"],
        'Menu combo items'  => ['menu_combo_items',  "SELECT x.* FROM menu_combo_items x JOIN menu_combos c ON c.id = x.combo_id JOIN menus m ON m.id = c.menu_id WHERE m.event_id = ?"],
        'Menu item sellers' => ['menu_item_sellers', "SELECT x.* FROM menu_item_sellers x JOIN menus m ON m.id = x.menu_id WHERE m.event_id = ?"],
        'Stock item links'  => ['stock_item_links',  "SELECT l.* FROM stock_item_links l WHERE l.stock_item_id IN (SELECT id FROM items WHERE event_id = ?)"],
        'Stock order for'   => ['stock_order_for',   "SELECT x.* FROM stock_order_for x JOIN stock_order_items i ON i.id = x.stock_order_item_id JOIN stock_orders o ON o.id = i.stock_order_id WHERE o.stall_id IN ($S)"],
        'Assign for'        => ['stock_assign_for',  "SELECT x.* FROM stock_assign_for x JOIN stock_first_assign a ON a.id = x.assign_id WHERE a.stall_id IN ($S)"],
        'Stall stock for'   => ['stall_stock_for',   "SELECT * FROM stall_stock_for WHERE stall_id IN ($S)"],
        'Stock item use'    => ['stock_item_use',    "SELECT x.* FROM stock_item_use x JOIN order_items oi ON oi.id = x.order_item_id JOIN orders o ON o.id = oi.order_id WHERE o.stall_id IN ($S)"],
        'Event'             => ['events',            'SELECT * FROM events WHERE id = ?'],
        'Event settings'    => ['event_settings',    'SELECT * FROM event_settings WHERE event_id = ?'],
        'Event rounds'      => ['event_rounds',      'SELECT * FROM event_rounds WHERE event_id = ?'],
    ];
}
function evb_col(int $i): string { $s = ''; for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s; return $s; }
function evb_x($v): string { return htmlspecialchars(preg_replace('/[^\P{C}\n]/u', '', (string)$v), ENT_XML1 | ENT_QUOTES, 'UTF-8'); }
/** One sheet: header row + rows, written to a temp file. $skip = columns that are never exported (password hashes). */
function evb_write_sheet(string $path, array $head, iterable $rows): int {
    $f = fopen($path, 'wb'); $n = 0;
    fwrite($f, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><sheetData>');
    $line = function (array $vals, int $r, int $style) use ($f) {
        $o = '<row r="' . $r . '">';
        foreach (array_values($vals) as $i => $v) {
            if ($v === null || $v === '') continue; $ref = evb_col($i) . $r;
            if ($style === 0 && is_string($v) && preg_match('/^-?(0|[1-9]\d{0,14})(\.\d{1,6})?$/', $v)) $o .= '<c r="' . $ref . '"><v>' . $v . '</v></c>';
            else $o .= '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . evb_x($v) . '</t></is></c>';
        }
        fwrite($f, $o . '</row>');
    };
    $line($head, 1, 1);
    foreach ($rows as $r) { $n++; $line($r, $n + 1, 0); }
    fwrite($f, '</sheetData></worksheet>'); fclose($f);
    return $n;
}
/** Builds the workbook; returns the path of the .xlsx (caller deletes it) or '' */
function evb_xlsx(int $eid, string $eventName): string {
    if (!class_exists('ZipArchive')) return '';
    $pdo = db(); $tmpDir = sys_get_temp_dir(); $files = []; $sheets = [];
    $q = $pdo->prepare('SELECT s.name, COUNT(DISTINCT o.id) orders, COALESCE(SUM(o.total_qty),0) packets, COALESCE(SUM(o.total_amount),0) amount,
        COALESCE(SUM(CASE WHEN o.payment_method = \'cash\' THEN o.total_amount END),0) cash, COALESCE(SUM(CASE WHEN o.payment_method = \'online\' THEN o.total_amount END),0) online
        FROM stalls s LEFT JOIN orders o ON o.stall_id = s.id WHERE s.event_id = ? GROUP BY s.id, s.name ORDER BY s.id');
    $q->execute([$eid]); $sum = [];
    foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) $sum[] = $r;
    $p = tempnam($tmpDir, 'evs'); evb_write_sheet($p, ['Event: ' . $eventName . ' | Stall', 'Orders', 'Packets', 'Amount', 'Cash', 'Online'], $sum); $files[] = $p; $sheets['Summary'] = $p;
    foreach (evb_sheets() as $name => [$table, $sql]) {
        if (!evb_table_exists($table)) continue;
        $st = $pdo->prepare($sql); $st->execute(array_fill(0, substr_count($sql, '?'), $eid));
        $p = tempnam($tmpDir, 'evs'); $files[] = $p; $cols = [];
        for ($i = 0; $i < $st->columnCount(); $i++) $cols[] = $st->getColumnMeta($i)['name'];
        $cols = array_values(array_diff($cols, ['password']));   // password hashes are never exported
        $it = (function () use ($st, $cols) { while ($r = $st->fetch(PDO::FETCH_ASSOC)) yield array_map(fn($c) => $r[$c], $cols); })();
        evb_write_sheet($p, $cols, $it); $sheets[$name] = $p;
    }
    $xlsx = tempnam($tmpDir, 'evx'); $zip = new ZipArchive(); $zip->open($xlsx, ZipArchive::OVERWRITE | ZipArchive::CREATE);
    $ct = ''; $wb = ''; $rel = ''; $i = 0;
    foreach ($sheets as $name => $path) {
        $i++; $zip->addFile($path, "xl/worksheets/sheet$i.xml");
        $ct .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $wb .= '<sheet name="' . evb_x(mb_substr(str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $name), 0, 31)) . '" sheetId="' . $i . '" r:id="rId' . $i . '"/>';
        $rel .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
    }
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' . $ct . '</Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $wb . '</sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $rel . '<Relationship Id="rId' . ($i + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
    $zip->close();
    foreach ($files as $f) @unlink($f);   // (the zip has read the sheet files by now)
    return $xlsx;
}
/** PDF summary (Latin text only): per stall totals, items sold per stall, per day, refunds */
function evb_pdf(int $eid, string $eventName): string {
    require_once __DIR__ . '/pdf_simple.php';
    $pdo = db(); $money = fn($v) => number_format((float)$v, 2);
    $pdf = new SimplePdf(report_brand($eid), 'Event backup: ' . $eventName . ' - ' . date('d-m-Y H:i'));
    $pdf->heading('Event: ' . $eventName, 17); $pdf->line('Backup made on ' . date('d-m-Y H:i') . ' before the event was deleted. The Excel file holds every detail.'); $pdf->gap();
    $q = $pdo->prepare('SELECT s.id, s.name, COUNT(o.id) n, COALESCE(SUM(o.total_qty),0) q, COALESCE(SUM(o.total_amount),0) a,
        COALESCE(SUM(CASE WHEN o.payment_method = \'cash\' THEN o.total_amount END),0) c, COALESCE(SUM(CASE WHEN o.payment_method = \'online\' THEN o.total_amount END),0) ol
        FROM stalls s LEFT JOIN orders o ON o.stall_id = s.id WHERE s.event_id = ? GROUP BY s.id, s.name ORDER BY s.id');
    $q->execute([$eid]); $stalls = $q->fetchAll();
    $ref = []; if (evb_table_exists('refunds')) { $r = $pdo->prepare('SELECT r.stall_id, COALESCE(SUM(r.amount),0) FROM refunds r JOIN stalls s ON s.id = r.stall_id WHERE s.event_id = ? GROUP BY r.stall_id'); $r->execute([$eid]); $ref = $r->fetchAll(PDO::FETCH_KEY_PAIR); }
    $rows = []; $t = [0, 0, 0, 0, 0, 0];
    foreach ($stalls as $s) { $rf = (float)($ref[$s['id']] ?? 0); $rows[] = [$s['name'], $s['n'], $s['q'], $money($s['a']), $money($s['c']), $money($s['ol']), $money($rf)];
        $t[0] += $s['n']; $t[1] += $s['q']; $t[2] += $s['a']; $t[3] += $s['c']; $t[4] += $s['ol']; $t[5] += $rf; }
    $rows[] = ['TOTAL', $t[0], $t[1], $money($t[2]), $money($t[3]), $money($t[4]), $money($t[5])];
    $pdf->heading('Stall totals', 12);
    $pdf->table(['Stall', 'Orders', 'Packets', 'Amount', 'Cash', 'Online', 'Refunds'], $rows, [30, 10, 10, 14, 14, 14, 12], ['L', 'R', 'R', 'R', 'R', 'R', 'R'], true);
    $d = $pdo->prepare('SELECT DATE(o.created_at) d, COUNT(*) n, SUM(o.total_qty) q, SUM(o.total_amount) a FROM orders o JOIN stalls s ON s.id = o.stall_id WHERE s.event_id = ? GROUP BY DATE(o.created_at) ORDER BY d');
    $d->execute([$eid]); $rows = [];
    foreach ($d->fetchAll() as $r) $rows[] = [date('d-m-Y', strtotime($r['d'])), $r['n'], $r['q'], $money($r['a'])];
    if ($rows) { $pdf->heading('Day wise (all stalls)', 12); $pdf->table(['Date', 'Orders', 'Packets', 'Amount'], $rows, [30, 20, 20, 30], ['L', 'R', 'R', 'R']); }
    $it = $pdo->prepare('SELECT oi.item_name, SUM(oi.qty) q, SUM(oi.qty * oi.price) a FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE o.stall_id = ? GROUP BY oi.item_name ORDER BY a DESC');
    foreach ($stalls as $s) {
        $it->execute([$s['id']]); $rows = []; $tq = 0; $ta = 0;
        foreach ($it->fetchAll() as $r) { $rows[] = [$r['item_name'], $r['q'], $money($r['a'])]; $tq += $r['q']; $ta += $r['a']; }
        if (!$rows) continue; $rows[] = ['TOTAL', $tq, $money($ta)];
        $pdf->heading('Items sold - ' . $s['name'], 12); $pdf->table(['Item', 'Packets', 'Amount'], $rows, [60, 15, 25], ['L', 'R', 'R'], true);
    }
    return $pdf->output();
}
