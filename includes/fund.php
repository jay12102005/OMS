<?php
/** Fund Creator: funds given to stall admins. Kept completely apart from every other report / tally.
 *  fund_gives: the stall admin asks (date + amount, editable until accepted), the Fund Creator accepts.
 *  fund_returns: per stall admin and date, the stall admin enters his figure (claim) and the Fund Creator his (got); equal = Tally. */
function fund_ready(): bool {
    static $r = null;
    if ($r === null) {
        try {
            $t = db()->query("SHOW TABLES LIKE 'fund_gives'")->fetchColumn() && db()->query("SHOW TABLES LIKE 'fund_returns'")->fetchColumn();
            $c = $t ? db()->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch() : null;
            $r = $t && $c && strpos((string)($c['Type'] ?? ''), "'fund'") !== false;
        } catch (Throwable $e) { $r = false; }
    }
    return $r;
}
/** Notes / coins used for funds, biggest first. Stored in columns n500 ... n1 (counts). The amount is always the total of the counts. */
const FUND_DENOMS = [500, 200, 100, 50, 20, 10, 5, 2, 1];
/** upgrade.sql section 33 done? (notes columns + fund_claims) */
function fund_notes_ready(): bool {
    static $r = null;
    if ($r === null) {
        try {
            $r = (bool)db()->query("SHOW TABLES LIKE 'fund_claims'")->fetchColumn()
              && (bool)db()->query("SHOW COLUMNS FROM fund_gives LIKE 'n500'")->fetchColumn()
              && (bool)db()->query("SHOW COLUMNS FROM fund_returns LIKE 'n500'")->fetchColumn();
        } catch (Throwable $e) { $r = false; }
    }
    return $r;
}
function fund_valid_date($d): bool { return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d) && strtotime((string)$d) !== false && date('Y-m-d', strtotime((string)$d)) === (string)$d; }
function fund_is_tally($claim, $got): bool { return $claim !== null && $got !== null && abs((float)$claim - (float)$got) < 0.005; }
/** every stall admin of this event: id, name, stall_id, stall_name */
function fund_admins(PDO $pdo): array {
    $q = $pdo->prepare("SELECT u.id, u.name, u.username, u.stall_id, s.name stall_name FROM users u LEFT JOIN stalls s ON s.id = u.stall_id WHERE u.event_id = ? AND u.role = 'stall_admin' ORDER BY s.name, u.id");
    $q->execute([ev()]); return $q->fetchAll();
}
/** rows [admin][date] => ['acc' => accepted total, 'pend' => waiting total, 'claim' => ?, 'got' => ?] for a date range (and one stall admin when $adminId > 0) */
function fund_grid(PDO $pdo, string $from, string $to, int $adminId = 0): array {
    $g = []; $w = ' AND event_id = ?' . ($adminId ? ' AND admin_id = ?' : ''); $p = [$from, $to, ev()]; if ($adminId) $p[] = $adminId;
    $nr = fund_notes_ready(); $nz = array_fill_keys(FUND_DENOMS, 0);
    $q = $pdo->prepare('SELECT admin_id, give_date d, SUM(CASE WHEN accepted = 1 THEN amount ELSE 0 END) acc, SUM(CASE WHEN accepted = 0 THEN amount ELSE 0 END) pend' . ($nr ? ', ' . implode(', ', array_map(fn($d) => 'SUM(CASE WHEN accepted = 1 THEN n' . $d . ' ELSE 0 END) n' . $d, FUND_DENOMS)) : '') . ' FROM fund_gives WHERE give_date BETWEEN ? AND ?' . $w . ' GROUP BY admin_id, give_date');
    $q->execute($p);
    foreach ($q->fetchAll() as $r) $g[(int)$r['admin_id']][$r['d']] = ['acc' => (float)$r['acc'], 'pend' => (float)$r['pend'], 'claim' => null, 'got' => null, 'accn' => $nr ? fund_row_counts($r) : $nz, 'gotn' => $nz];
    $q = $pdo->prepare('SELECT admin_id, ret_date d, claim, got' . ($nr ? ', ' . fund_cols_list() : '') . ' FROM fund_returns WHERE ret_date BETWEEN ? AND ?' . $w); $q->execute($p);
    foreach ($q->fetchAll() as $r) {
        $x = $g[(int)$r['admin_id']][$r['d']] ?? ['acc' => 0.0, 'pend' => 0.0, 'claim' => null, 'got' => null, 'accn' => $nz, 'gotn' => $nz];
        $x['claim'] = $r['claim'] === null ? null : (float)$r['claim']; $x['got'] = $r['got'] === null ? null : (float)$r['got']; $x['gotn'] = $nr ? fund_row_counts($r) : $nz;
        $g[(int)$r['admin_id']][$r['d']] = $x;
    }
    foreach ($g as &$by) krsort($by); unset($by);
    return $g;
}
/** Return status of a date: the figure the Fund Creator took back ($got) against the amount taken that day ($acc, accepted gives).
 *  '' = nothing returned yet, 'tally' = same figure, 'nomatch' = different. The stall admin enters nothing. */
function fund_status($acc, $got): string {
    if ($got === null) return '';
    return ((float)$acc > 0 && fund_is_tally($acc, $got)) ? 'tally' : 'nomatch';
}
/** accepted amount of one stall admin on one date */
function fund_acc(PDO $pdo, int $adminId, string $date): float {
    $q = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM fund_gives WHERE admin_id = ? AND give_date = ? AND accepted = 1'); $q->execute([$adminId, $date]); return (float)$q->fetchColumn();
}
function fund_badge(string $s): string {
    if ($s === 'tally') return '<span class="badge b-green">✔ ' . e(t('fund.tally')) . '</span>';
    if ($s === 'nomatch') return '<span class="badge b-red">✖ ' . e(t('fund.nomatch')) . '</span>';
    return '<span class="muted">—</span>';
}

/* ---------- notes / coins (500,200,100,50,20,10,5,2,1) ---------- */
/** "SUM(n500) n500, ..." (optionally with a table prefix) */
function fund_sum_cols(string $pre = ''): string { return implode(', ', array_map(fn($d) => 'COALESCE(SUM(' . $pre . 'n' . $d . '),0) n' . $d, FUND_DENOMS)); }
/** counts [denom => int] from a DB row (n500 ... n1); missing = 0 */
function fund_row_counts(?array $r): array { $c = []; foreach (FUND_DENOMS as $d) $c[$d] = (int)($r['n' . $d] ?? 0); return $c; }
function fund_counts_total(array $c): int { $t = 0; foreach (FUND_DENOMS as $d) $t += $d * (int)($c[$d] ?? 0); return $t; }
function fund_counts_empty(array $c): bool { return fund_counts_total($c) <= 0; }
/** counts from a form field array name[500]..name[1]; empty = 0; null when something is not a whole number */
function fund_post_counts(string $key): ?array {
    $in = $_POST[$key] ?? []; if (!is_array($in)) return null; $c = [];
    foreach (FUND_DENOMS as $d) {
        $v = trim((string)($in[$d] ?? '')); if ($v === '') { $c[$d] = 0; continue; }
        if (!preg_match('/^\d{1,6}$/', $v)) return null; $c[$d] = (int)$v;
    }
    return $c;
}
function fund_counts_sig(array $c): string { $x = []; foreach (FUND_DENOMS as $d) $x[] = (int)($c[$d] ?? 0); return implode('-', $x); }
/** "INSERT/UPDATE" fragments: columns "n500, n200, ..." / "?,?,..." / "n500 = ?, ..." and the values in order */
function fund_cols_list(): string { return implode(', ', array_map(fn($d) => 'n' . $d, FUND_DENOMS)); }
function fund_cols_marks(): string { return implode(', ', array_fill(0, count(FUND_DENOMS), '?')); }
function fund_cols_set(): string { return implode(', ', array_map(fn($d) => 'n' . $d . ' = ?', FUND_DENOMS)); }
function fund_cols_vals(array $c): array { return array_map(fn($d) => (int)($c[$d] ?? 0), FUND_DENOMS); }
/** small chips: "₹500 × 2" ... ; '' when empty */
function fund_chips(array $c): string {
    $o = ''; foreach (FUND_DENOMS as $d) { $n = (int)($c[$d] ?? 0); if ($n > 0) $o .= '<span class="fn-chip">' . e(CURRENCY . $d) . ' × ' . $n . '</span>'; }
    return $o === '' ? '' : '<span class="fn-chips">' . $o . '</span>';
}
/** plain text version for Excel / PDF: "500x2, 100x3" */
function fund_counts_text(array $c): string { $o = []; foreach (FUND_DENOMS as $d) { $n = (int)($c[$d] ?? 0); if ($n > 0) $o[] = $d . 'x' . $n; } return $o ? implode(', ', $o) : '-'; }
function fund_note_label(int $d): string { return '<b>' . e(CURRENCY . ' ' . $d) . '</b> <span class="fn-x">×</span>'; }
/** editable table: Note | Count | Amount (9 rows 500 ... 1) with a live total (assets/fund.js). $vals = [denom => count] */
function fund_notes_inputs(string $name, array $vals = [], bool $total = true): string {
    $h = '<div class="fn-wrap" data-fn><table class="fn-tbl"><thead><tr><th>' . e(t('fund.h_note')) . '</th><th class="r">' . e(t('fund.h_count')) . '</th><th class="r">' . e(t('th.amount')) . '</th></tr></thead><tbody>';
    foreach (FUND_DENOMS as $d) {
        $v = (int)($vals[$d] ?? 0);
        $h .= '<tr><td>' . fund_note_label($d) . '</td><td class="r"><input type="number" name="' . e($name) . '[' . $d . ']" min="0" max="999999" step="1" inputmode="numeric" data-d="' . $d . '" value="' . ($v > 0 ? $v : '') . '" placeholder="0" aria-label="' . e(CURRENCY . $d) . '"></td><td class="r fn-sub">' . e(CURRENCY) . '0.00</td></tr>';
    }
    $h .= '</tbody>';
    if ($total) $h .= '<tfoot><tr><td colspan="2"><b>' . e(t('common.total')) . '</b></td><td class="r"><b data-fn-total>' . e(CURRENCY) . '0.00</b></td></tr></tfoot>';
    return $h . '</table></div>';
}
/** read-only table, same look. One set: Note | Count | Amount. Two sets ($heads = their titles): Note | A | B with the totals of both under them. */
function fund_notes_view(array $sets, array $heads = []): string {
    $two = count($sets) > 1;
    $h = '<div class="fn-wrap"><table class="fn-tbl fn-view"><thead><tr><th>' . e(t('fund.h_note')) . '</th>';
    if ($two) foreach ($heads as $x) $h .= '<th class="r">' . e($x) . '</th>'; else $h .= '<th class="r">' . e(t('fund.h_count')) . '</th><th class="r">' . e(t('th.amount')) . '</th>';
    $h .= '</tr></thead><tbody>';
    foreach (FUND_DENOMS as $d) {
        $zero = true; foreach ($sets as $c) if ((int)($c[$d] ?? 0) > 0) $zero = false;
        $h .= '<tr' . ($zero ? ' class="z"' : '') . '><td>' . fund_note_label($d) . '</td>';
        if ($two) foreach ($sets as $c) { $n = (int)($c[$d] ?? 0); $h .= '<td class="r">' . ($n > 0 ? $n : '—') . '</td>'; }
        else { $n = (int)($sets[0][$d] ?? 0); $h .= '<td class="r">' . ($n > 0 ? $n : '—') . '</td><td class="r">' . ($n > 0 ? e(money($n * $d)) : '—') . '</td>'; }
        $h .= '</tr>';
    }
    $h .= '</tbody><tfoot><tr><td><b>' . e(t('common.total')) . '</b></td>';
    if ($two) foreach ($sets as $c) $h .= '<td class="r"><b>' . e(money(fund_counts_total($c))) . '</b></td>'; else $h .= '<td></td><td class="r"><b>' . e(money(fund_counts_total($sets[0]))) . '</b></td>';
    return $h . '</tr></tfoot></table></div>';
}
/** the notes in hand of one Fund Creator: claims added - accepted gives + returns taken back (always calculated, never stored). One balance per person: a Provider who works for Food and Book has the same notes for both sections, so there is no event filter here. */
function fund_balance(PDO $pdo, int $uid): array {
    $b = array_fill_keys(FUND_DENOMS, 0);
    $q = $pdo->prepare('SELECT ' . fund_sum_cols() . ' FROM fund_claims WHERE user_id = ?'); $q->execute([$uid]); foreach (fund_row_counts($q->fetch() ?: []) as $d => $n) $b[$d] += $n;
    $q = $pdo->prepare('SELECT ' . fund_sum_cols() . ' FROM fund_gives WHERE accepted_by = ? AND accepted = 1'); $q->execute([$uid]); foreach (fund_row_counts($q->fetch() ?: []) as $d => $n) $b[$d] -= $n;
    $q = $pdo->prepare('SELECT ' . fund_sum_cols() . ' FROM fund_returns WHERE got_by = ?'); $q->execute([$uid]); foreach (fund_row_counts($q->fetch() ?: []) as $d => $n) $b[$d] += $n;
    return $b;
}
/** first note/coin that would go below zero: [denom, have, need] or null when everything is fine ($bal + $add - $sub) */
function fund_short(array $bal, array $sub, array $add = []): ?array {
    foreach (FUND_DENOMS as $d) { $have = (int)$bal[$d] + (int)($add[$d] ?? 0); $need = (int)($sub[$d] ?? 0); if ($need > $have) return [$d, $have, $need]; }
    return null;
}
function fund_short_msg(array $s): string { return t('fund.err_balance', ['d' => CURRENCY . $s[0], 'have' => $s[1], 'need' => $s[2]]); }
