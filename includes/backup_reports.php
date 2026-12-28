<?php
/**
 * The other Super Admin reports (Fund report, Direct collection, Damage approvals, Bhet records, Stock items) as tables for the event backup mail.
 * Whole event, whole history (the Stall report, Cash report and Cash tally come from report_ir.php: whole range + every date).
 * Table format = report_ir.php: ['title', 'head', 'rows' => [cells | ['c' => cells, 'b' => true]], 'align'].
 */
require_once __DIR__ . '/report_ir.php';
require_once __DIR__ . '/fund.php';
require_once __DIR__ . '/petty_summary.php';
require_once __DIR__ . '/direct.php';

/** Fund report: by stall admin, by date, notes summary, fund claims and the date-wise Petty Cash summary */
function bk_fund_tables(PDO $pdo): array {
    if (!fund_ready()) return [];
    $e = (int)ev(); $T = [];
    $q = $pdo->prepare('SELECT MIN(d) FROM (SELECT MIN(give_date) d FROM fund_gives WHERE event_id = ? UNION ALL SELECT MIN(ret_date) FROM fund_returns WHERE event_id = ?) x'); $q->execute([$e, $e]); $from = (string)$q->fetchColumn();
    $q = $pdo->prepare('SELECT MAX(d) FROM (SELECT MAX(give_date) d FROM fund_gives WHERE event_id = ? UNION ALL SELECT MAX(ret_date) FROM fund_returns WHERE event_id = ?) x'); $q->execute([$e, $e]); $to = (string)$q->fetchColumn();
    $admins = fund_admins($pdo);
    if ($from !== '' && $to !== '' && $admins) {
        $grid = fund_grid($pdo, $from, $to); $nr = fund_notes_ready(); $NG = array_fill_keys(FUND_DENOMS, 0); $NR = $NG;
        $sum = []; $det = []; $t = ['acc' => 0.0, 'pend' => 0.0, 'got' => 0.0, 'tal' => 0, 'n' => 0];
        foreach ($admins as $ad) {
            $by = $grid[(int)$ad['id']] ?? []; if (!$by) continue;
            $s = ['ad' => $ad, 'acc' => 0.0, 'pend' => 0.0, 'got' => 0.0, 'tal' => 0, 'n' => 0];
            foreach ($by as $d => $x) {
                $st = fund_status($x['acc'], $x['got']); $s['acc'] += $x['acc']; $s['pend'] += $x['pend']; $s['got'] += (float)$x['got'];
                if ($st !== '') { $s['n']++; if ($st === 'tally') $s['tal']++; }
                foreach (FUND_DENOMS as $dn) { $NG[$dn] += (int)($x['accn'][$dn] ?? 0); $NR[$dn] += (int)($x['gotn'][$dn] ?? 0); }
                $det[] = ['d' => $d, 'ad' => $ad, 'x' => $x, 'st' => $st];
            }
            foreach (['acc', 'pend', 'got', 'tal', 'n'] as $k) $t[$k] += $s[$k];
            $sum[] = $s;
        }
        usort($det, fn($a, $b) => [$b['d'], $a['ad']['name']] <=> [$a['d'], $b['ad']['name']]);
        $tn = fn(string $s) => $s === 'tally' ? t('fund.tally') : ($s === 'nomatch' ? t('fund.nomatch') : '-');
        $T[] = ['title' => t('fund.by_admin') . ' - ' . ir_period($from, $to), 'head' => [t('fund.admin'), t('common.stall'), t('fund.pending'), t('fund.given'), t('fund.ret_fund'), t('fund.balance'), t('fund.status')], 'align' => ['L', 'L', 'R', 'R', 'R', 'R', 'L'],
            'rows' => array_merge(array_map(fn($s) => [$s['ad']['name'], (string)($s['ad']['stall_name'] ?? '-'), (float)$s['pend'], (float)$s['acc'], (float)$s['got'], (float)($s['acc'] - $s['got']), t('fund.tally_n', ['n' => $s['tal'], 'm' => $s['n']])], $sum),
                $sum ? [['c' => [t('common.total'), '', (float)$t['pend'], (float)$t['acc'], (float)$t['got'], (float)($t['acc'] - $t['got']), t('fund.tally_n', ['n' => $t['tal'], 'm' => $t['n']])], 'b' => true]] : [])];
        $T[] = ['title' => t('fund.by_date'), 'head' => [t('th.date'), t('fund.admin'), t('fund.pending'), t('fund.given'), t('fund.notes_given'), t('fund.ret_fund'), t('fund.notes_back'), t('fund.status')], 'align' => ['L', 'L', 'R', 'R', 'L', 'R', 'L', 'L'],
            'rows' => array_map(fn($r) => [fmt_date(strtotime($r['d'])), $r['ad']['name'], (float)$r['x']['pend'], (float)$r['x']['acc'], fund_counts_text($r['x']['accn'] ?? []), (float)($r['x']['got'] ?? 0), fund_counts_text($r['x']['gotn'] ?? []), $tn($r['st'])], $det)];
        if ($nr) $T[] = ['title' => t('fund.notes_summary'), 'head' => [t('fund.note'), t('fund.notes_given'), t('fund.notes_back')], 'align' => ['L', 'R', 'R'], 'rows' => array_map(fn($dn) => [cur_home() . $dn, (int)$NG[$dn], (int)$NR[$dn]], FUND_DENOMS)];
    }
    if (fund_notes_ready()) {   // the notes the Petty Cash Providers added (Fund Claim)
        $q = $pdo->prepare('SELECT c.*, u.name AS by_name FROM fund_claims c LEFT JOIN users u ON u.id = c.user_id WHERE c.event_id = ? ORDER BY c.id'); $q->execute([$e]); $rows = [];
        foreach ($q->fetchAll() as $c) $rows[] = [fmt_dt(strtotime($c['created_at'])), (string)$c['by_name'], fund_counts_text(fund_row_counts($c)), (float)$c['total']];
        if ($rows) $T[] = ['title' => t('nav.fund_claim'), 'head' => [t('th.date'), t('fund.admin'), t('fund.notes_given'), t('th.amount')], 'align' => ['L', 'L', 'L', 'R'], 'rows' => $rows];
    }
    $q = $pdo->prepare('SELECT MIN(d) FROM (SELECT MIN(DATE(created_at)) d FROM fund_claims WHERE event_id = ? UNION ALL SELECT MIN(give_date) FROM fund_gives WHERE event_id = ? UNION ALL SELECT MIN(ret_date) FROM fund_returns WHERE event_id = ?) x'); $q->execute([$e, $e, $e]); $f2 = (string)$q->fetchColumn();
    $q = $pdo->prepare('SELECT MAX(d) FROM (SELECT MAX(DATE(created_at)) d FROM fund_claims WHERE event_id = ? UNION ALL SELECT MAX(give_date) FROM fund_gives WHERE event_id = ? UNION ALL SELECT MAX(ret_date) FROM fund_returns WHERE event_id = ?) x'); $q->execute([$e, $e, $e]); $t2 = (string)$q->fetchColumn();
    if ($f2 !== '' && $t2 !== '') {   // date-wise Petty Cash summary (Opening / Inward / Outward / Closing)
        $D = ps_data($pdo, $f2, $t2, 0, [$e]);
        foreach (ps_blocks($D) as $b) $T[] = ['title' => t('ps.title') . ' - ' . $b['title'], 'head' => $b['head'], 'rows' => $b['rows'], 'align' => $b['align']];
    }
    return $T;
}

/** Direct collection: every entry (cash / online / notes) and the edit / delete requests */
function bk_direct_tables(PDO $pdo): array {
    if (!function_exists('direct_ready') || !direct_ready()) return [];
    $q = $pdo->prepare('SELECT d.*, s.name AS stall_name, u.name AS by_name FROM direct_collections d JOIN stalls s ON s.id = d.stall_id LEFT JOIN users u ON u.id = d.submitted_by WHERE s.event_id = ? ORDER BY d.entry_date, d.id'); $q->execute([ev()]);
    $rows = []; $c = 0.0; $o = 0.0;
    foreach ($q->fetchAll() as $r) {
        $c += (float)$r['cash_amount']; $o += (float)$r['online_amount'];
        $rows[] = [fmt_date(strtotime($r['entry_date'])), (string)$r['stall_name'], cat_valid((string)$r['category']) ? cat_name((string)$r['category']) : (string)$r['category'], (float)$r['cash_amount'], (float)$r['online_amount'], (string)$r['by_name'], fmt_dt(strtotime($r['submitted_at']))];
    }
    $T = [];
    if ($rows) { $rows[] = ['c' => [t('common.total'), '', '', $c, $o, '', ''], 'b' => true]; $T[] = ['title' => t('dcr.all_title'), 'head' => [t('th.date'), t('common.stall'), t('cat.category'), t('pay.cash'), t('pay.online'), t('th.name'), t('th.date')], 'align' => ['L', 'L', 'L', 'R', 'R', 'L', 'L'], 'rows' => $rows]; }
    if (dcr_ready()) {
        $q = $pdo->prepare('SELECT r.*, d.entry_date, s.name AS stall_name, u.name AS by_name, v.name AS dec_name FROM direct_edit_requests r JOIN direct_collections d ON d.id = r.direct_id JOIN stalls s ON s.id = r.stall_id LEFT JOIN users u ON u.id = r.requested_by LEFT JOIN users v ON v.id = r.decided_by WHERE s.event_id = ? ORDER BY r.id'); $q->execute([ev()]);
        $rows = []; foreach ($q->fetchAll() as $r) $rows[] = [fmt_dt(strtotime($r['created_at'])), (string)$r['stall_name'], fmt_date(strtotime($r['entry_date'])), (string)$r['kind'], (string)$r['status'], (string)$r['by_name'], (string)$r['dec_name']];
        if ($rows) $T[] = ['title' => t('dcr.menu'), 'head' => [t('th.date'), t('common.stall'), 'Entry date', 'Type', t('th.status'), 'Requested by', 'Decided by'], 'align' => ['L', 'L', 'L', 'L', 'L', 'L', 'L'], 'rows' => $rows];
    }
    return $T;
}

/** Damage approvals: every request with its items and decision */
function bk_damage_tables(PDO $pdo): array {
    if (!dmg_ready()) return [];
    $q = $pdo->prepare('SELECT d.*, s.name AS stall_name, u.name AS by_name, v.name AS dec_name FROM damage_returns d JOIN stalls s ON s.id = d.stall_id JOIN users u ON u.id = d.created_by LEFT JOIN users v ON v.id = d.decided_by WHERE s.event_id = ? ORDER BY d.id'); $q->execute([ev()]);
    $T = [];
    foreach ($q->fetchAll() as $o) {
        $dl = dmg_lines($pdo, [(int)$o['id']])[(int)$o['id']] ?? [];
        $T[] = ['title' => '#' . seq_no('damage_returns', (int)$o['id']) . ' - ' . $o['stall_name'] . ' - ' . $o['by_name'] . ' - ' . fmt_dt(strtotime($o['created_at'])) . ' - ' . t('dmg.status_' . $o['status'])
            . ($o['status'] !== 'pending' && $o['decided_at'] ? ' (' . t('dmg.decided_' . $o['status'], ['name' => (string)$o['dec_name'], 'at' => fmt_dt(strtotime($o['decided_at']))]) . ')' : ''),
            'head' => [t('th.item'), t('th.qty'), t('th.price'), t('th.amount')], 'align' => ['L', 'R', 'R', 'R'],
            'rows' => array_merge(array_map(fn($l) => [$l['item_name'], (int)$l['qty'], (float)$l['unit'], (float)$l['total']], $dl), [['c' => [t('common.total'), array_sum(array_map(fn($l) => (int)$l['qty'], $dl)), '', (float)array_sum(array_column($dl, 'total'))], 'b' => true]])];
    }
    return $T;
}

/** Bhet records: every record with its items and value (photos are not in the mail) */
function bk_bhet_tables(PDO $pdo): array {
    if (!bhet_ready()) return [];
    $q = $pdo->prepare('SELECT r.*, s.name AS stall_name, u.name AS by_name FROM bhet_records r JOIN stalls s ON s.id = r.stall_id JOIN users u ON u.id = r.created_by WHERE s.event_id = ? ORDER BY r.id'); $q->execute([ev()]);
    $T = []; $sum = 0.0; $n = 0;
    foreach ($q->fetchAll() as $o) {
        $it = $pdo->prepare('SELECT item_id, item_name, price, qty FROM bhet_items WHERE bhet_id = ? ORDER BY id'); $it->execute([(int)$o['id']]); $sum += (float)$o['total_value']; $n++;
        $T[] = ['title' => '#' . seq_no('bhet_records', (int)$o['id']) . ' - ' . $o['stall_name'] . ' - ' . $o['by_name'] . ' - ' . fmt_dt(strtotime($o['created_at'])) . ' - ' . money($o['total_value']),
            'head' => [t('th.item'), t('th.price'), t('th.qty'), t('bhet.th_val')], 'align' => ['L', 'R', 'R', 'R'],
            'rows' => array_merge(array_map(fn($l) => [$l['item_name'], (float)$l['price'], (int)$l['qty'], (float)($l['qty'] * $l['price'])], by_code($it->fetchAll())), [['c' => [t('bhet.total'), '', '', (float)$o['total_value']], 'b' => true]])];
    }
    if ($T) array_unshift($T, ['title' => t('bhet.admin_menu'), 'head' => [t('bhet.sum', ['n' => $n]), t('th.amount')], 'align' => ['L', 'R'], 'rows' => [[t('common.total'), (float)$sum]]]);
    return $T;
}

/** Stock Items: the list with the godown stock + the quantity per item (stock orders and First assign) */
function bk_stock_tables(PDO $pdo): array {
    $q = $pdo->prepare('SELECT name, category, warehouse_stock, is_active FROM items WHERE event_id = ? AND stock_only = 1 ORDER BY category, ' . code_order_sql('')); $q->execute([ev()]);
    $rows = array_map(fn($i) => [$i['name'], cat_valid((string)$i['category']) ? cat_name((string)$i['category']) : (string)$i['category'], (int)$i['warehouse_stock'], $i['is_active'] ? t('common.active') : t('users.disabled')], $q->fetchAll());
    $T = []; if ($rows) $T[] = ['title' => t('nav.stock_items'), 'head' => [t('th.item'), t('cat.category'), t('so.available'), t('th.status')], 'align' => ['L', 'L', 'R', 'L'], 'rows' => $rows];
    if (sil_ready()) {
        $rep = [];
        $q = $pdo->prepare('SELECT si.name sname, f.item_name fname, SUM(f.qty) n FROM stock_order_for f JOIN stock_order_items soi ON soi.id = f.stock_order_item_id JOIN stock_orders so ON so.id = soi.stock_order_id JOIN stalls s ON s.id = so.stall_id JOIN items si ON si.id = soi.item_id WHERE s.event_id = ? GROUP BY si.name, f.item_name'); $q->execute([ev()]);
        foreach ($q->fetchAll() as $r) $rep[$r['sname']][$r['fname']]['o'] = (int)$r['n'];
        if (saf_ready()) {
            $q = $pdo->prepare('SELECT si.name sname, f.item_name fname, SUM(f.qty) n FROM stock_assign_for f JOIN stock_first_assign a ON a.id = f.assign_id JOIN stalls s ON s.id = a.stall_id JOIN items si ON si.id = a.item_id WHERE s.event_id = ? GROUP BY si.name, f.item_name'); $q->execute([ev()]);
            foreach ($q->fetchAll() as $r) $rep[$r['sname']][$r['fname']]['a'] = (int)$r['n'];
        }
        uksort($rep, fn($x, $y) => code_name_cmp((string)$x, (string)$y)); $rows = [];
        foreach ($rep as $sn => $by) { uksort($by, fn($x, $y) => code_name_cmp((string)$x, (string)$y)); $to = 0; $ta = 0; foreach ($by as $fn => $x) { $o = $x['o'] ?? 0; $a = $x['a'] ?? 0; $to += $o; $ta += $a; $rows[] = [$sn, $fn, $o, $a, $o + $a]; } $rows[] = ['c' => [$sn . ' - ' . t('common.total'), '', $to, $ta, $to + $ta], 'b' => true]; }
        if ($rows) $T[] = ['title' => t('sf.report'), 'head' => [t('so.f_item'), t('sf.for'), t('sf.by_order'), t('sf.by_assign'), t('common.total')], 'align' => ['L', 'L', 'R', 'R', 'R'], 'rows' => $rows];
    }
    return $T;
}

/** Excel + PDF of every extra report of ONE event (Latin text in the PDF). Returns [filename => [mime, bytes]] */
function bk_report_files(int $eid, string $slug): array {
    $GLOBALS['__ev_override'] = $eid; $GLOBALS['__lang_force'] = 'en'; $pdo = db(); $out = [];
    $xm = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    try {
        $kinds = ['fund-report' => ['Fund report', 'bk_fund_tables'], 'direct-collection' => ['Direct collection', 'bk_direct_tables'], 'damage-approvals' => ['Damage approvals', 'bk_damage_tables'], 'bhet-records' => ['Bhet records', 'bk_bhet_tables'], 'stock-items' => ['Stock items', 'bk_stock_tables']];
        foreach ($kinds as $k => [$label, $fn]) {
            try { $tb = $fn($pdo); } catch (Throwable $e) { error_log('[OMS backup ' . $k . '] ' . $e->getMessage()); $tb = []; }
            $p = ir_xlsx([$label => $tb]); if ($p !== '') { $out["$k-$slug.xlsx"] = [$xm, file_get_contents($p)]; @unlink($p); }
            $out["$k-$slug.pdf"] = ['application/pdf', ir_pdf($label . ' - ' . ev_name(), [$label => $tb])];
        }
    } finally { unset($GLOBALS['__ev_override'], $GLOBALS['__lang_force']); }
    return $out;
}
