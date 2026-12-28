<?php
/**
 * Petty Cash summary, date-wise: Opening | Inward | Outward | Closing. One place for the logic, used by
 *   - Super Admin > Fund Report (top of the page, with Excel / Word / PDF)
 *   - Petty Cash Provider > Fund Issue (top of the page)
 * Nothing is stored: every figure is calculated from the existing fund tables, always filtered by event_id.
 *   Opening of a date = (Inward - Outward) of all earlier dates = Closing of the day before.  Closing = Opening + Inward - Outward.
 *   Overall (the Petty Cash Provider):  Inward = notes added in Fund Claim (fund_claims) + returns taken back from the stalls (fund_returns.got)
 *                                       Outward = funds accepted and given to the Stall Admins (fund_gives, accepted = 1)
 *   One stall:                          Inward = fund received from the Petty Cash Provider (fund_gives, accepted = 1), Outward = fund returned to him (fund_returns.got)
 * Dates: fund_gives.give_date, fund_returns.ret_date, and for a Fund Claim the business day of created_at (the day starts at DAY_ROLLOVER_HOUR, like everywhere else).
 */
require_once __DIR__ . '/fund.php';

const PS_MAX_DAYS = 366;

/** dd-mm-yyyy (or yyyy-mm-dd) -> yyyy-mm-dd, or $def */
function ps_parse($v, string $def): string {
    $v = trim((string)$v);
    if (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})$/', $v, $m)) $v = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    return fund_valid_date($v) ? $v : $def;
}
function ps_dmy(string $iso): string { return date('d-m-Y', strtotime($iso)); }
/** the filters of the page: [from, to, stall id (0 = all), single date or ''] ; default = today (business day) */
function ps_request(PDO $pdo): array {
    $today = business_date();
    $one = ps_parse($_GET['ps_date'] ?? '', '');   // a single date: it replaces From / To
    if ($one !== '') return [$one, $one, (int)($_GET['ps_stall'] ?? 0), $one];
    $from = ps_parse($_GET['ps_from'] ?? '', $today); $to = ps_parse($_GET['ps_to'] ?? '', $today);
    if ($to < $from) $to = $from;
    $stall = (int)($_GET['ps_stall'] ?? 0);
    return [$from, $to, $stall, ''];
}
/** whole rupees without decimals, with decimals only when there are paise */
function ps_money(float $v): string {
    $v = round($v, 2); $d = abs($v - round($v)) < 0.005 ? 0 : 2;
    return ($v < 0 ? '-' : '') . cur_home() . number_format(abs($v), $d);
}

/** [ 'stalls' => [id => name], 'dates' => [Y-m-d...], 'rows' => [date => [key => [open, in, out, close]]], 'from', 'to', 'stall', 'capped', 'total' => [open, in, out, close] ]   key 0 = Overall, else the stall id */
/** The events of the logged in Petty Cash Provider: Food, Book or both, as set when his login was made (users.sections). */
function ps_provider_events(): array {
    $base = ev_base(); $twin = book_twin_of($base); $sec = sa_sections();
    if ($sec === 'book' && $twin > 0) return [$twin];
    if ($sec === 'both' && $twin > 0) return [$base, $twin];
    return [$base];
}
function ps_data(PDO $pdo, string $from, string $to, int $stallId = 0, ?array $events = null): array {
    $roll = (int)DAY_ROLLOVER_HOUR;
    // $events: the event(s) this summary is about. Super Admin: the section he is in (Food and Book reports stay apart). Provider: the section(s) he works for.
    $evs = array_values(array_filter(array_map('intval', $events ?? [ev()]))); if (!$evs) $evs = [ev()];
    $in = implode(',', $evs); $multi = count($evs) > 1;
    $q = $pdo->query('SELECT s.id, s.name, s.event_id, e.parent_id FROM stalls s JOIN events e ON e.id = s.event_id WHERE s.event_id IN (' . $in . ') ORDER BY FIELD(s.event_id, ' . $in . '), s.type, s.id');   // a new stall shows up by itself
    $stalls = []; foreach ($q->fetchAll() as $r) $stalls[(int)$r['id']] = (string)$r['name'] . ($multi && (int)$r['parent_id'] > 0 ? ' · ' . t('sec.book') : '');
    if ($stallId && !isset($stalls[$stallId])) $stallId = 0;
    $mv = []; $add = function (int $k, string $d, float $in, float $out) use (&$mv) { $mv[$k][$d][0] = ($mv[$k][$d][0] ?? 0) + $in; $mv[$k][$d][1] = ($mv[$k][$d][1] ?? 0) + $out; };
    if (fund_notes_ready()) {   // Fund Claim: notes added by the Petty Cash Provider (Overall inward)
        $q = $pdo->prepare("SELECT DATE(created_at - INTERVAL $roll HOUR) d, SUM(total) s FROM fund_claims WHERE event_id IN ($in) AND created_at < ? GROUP BY d");
        $q->execute([date('Y-m-d', strtotime($to . ' +1 day')) . sprintf(' %02d:00:00', $roll)]);
        foreach ($q->fetchAll() as $r) $add(0, $r['d'], (float)$r['s'], 0);
    }
    $q = $pdo->prepare('SELECT stall_id, give_date d, SUM(amount) s FROM fund_gives WHERE event_id IN (' . $in . ') AND accepted = 1 AND give_date <= ? GROUP BY stall_id, give_date'); $q->execute([$to]);
    foreach ($q->fetchAll() as $r) { $add(0, $r['d'], 0, (float)$r['s']); if (isset($stalls[(int)$r['stall_id']])) $add((int)$r['stall_id'], $r['d'], (float)$r['s'], 0); }
    $q = $pdo->prepare('SELECT stall_id, ret_date d, SUM(got) s FROM fund_returns WHERE event_id IN (' . $in . ') AND got IS NOT NULL AND ret_date <= ? GROUP BY stall_id, ret_date'); $q->execute([$to]);
    foreach ($q->fetchAll() as $r) { $add(0, $r['d'], (float)$r['s'], 0); if (isset($stalls[(int)$r['stall_id']])) $add((int)$r['stall_id'], $r['d'], 0, (float)$r['s']); }

    $keys = $stallId ? [$stallId] : array_merge([0], array_keys($stalls));
    $run = []; foreach ($keys as $k) { $run[$k] = 0.0; foreach ($mv[$k] ?? [] as $d => [$i, $o]) if ($d < $from) $run[$k] += $i - $o; }   // Opening of the first date = everything before it
    $dates = []; $capped = false;
    for ($t = strtotime($from), $end = strtotime($to); $t <= $end; $t = strtotime('+1 day', $t)) { if (count($dates) >= PS_MAX_DAYS) { $capped = true; break; } $dates[] = date('Y-m-d', $t); }
    $rows = []; $first = null; $sumIn = 0.0; $sumOut = 0.0; $last = 0.0;
    foreach ($dates as $d) foreach ($keys as $k) {
        $i = round((float)($mv[$k][$d][0] ?? 0), 2); $o = round((float)($mv[$k][$d][1] ?? 0), 2); $op = round($run[$k], 2); $cl = round($op + $i - $o, 2);
        $rows[$d][$k] = [$op, $i, $o, $cl]; $run[$k] = $cl;
        if ($stallId) { if ($first === null) $first = $op; $sumIn += $i; $sumOut += $o; $last = $cl; }
    }
    return ['stalls' => $stalls, 'dates' => $dates, 'rows' => $rows, 'from' => $from, 'to' => $to, 'stall' => $stallId, 'capped' => $capped,
            'total' => $stallId ? [(float)$first, round($sumIn, 2), round($sumOut, 2), (float)$last] : null];
}

/** tables for Excel / Word / PDF (only the filtered data) */
function ps_blocks(array $D): array {
    $head = [t('th.date'), t('ps.opening'), t('ps.inward'), t('ps.outward'), t('ps.closing')]; $al = ['L', 'R', 'R', 'R', 'R']; $B = [];
    if ($D['stall']) {
        $rows = []; foreach ($D['dates'] as $d) { [$o, $i, $u, $c] = $D['rows'][$d][$D['stall']]; $rows[] = [ps_dmy($d), $o, $i, $u, $c]; }
        [$o, $i, $u, $c] = $D['total']; $rows[] = ['c' => [t('common.total'), $o, $i, $u, $c], 'b' => true];
        return [['title' => $D['stalls'][$D['stall']], 'head' => $head, 'rows' => $rows, 'align' => $al]];
    }
    $head[0] = t('common.stall');
    foreach ($D['dates'] as $d) {
        $rows = []; foreach ($D['rows'][$d] as $k => [$o, $i, $u, $c]) { $r = [$k === 0 ? t('ps.overall') : $D['stalls'][$k], $o, $i, $u, $c]; $rows[] = $k === 0 ? ['c' => $r, 'b' => true] : $r; }
        $B[] = ['title' => ps_dmy($d), 'head' => $head, 'rows' => $rows, 'align' => $al];
    }
    return $B;
}
/** Excel / Word / PDF of the filtered summary (Super Admin Fund Report). Call before any output. param ps_export = xlsx | docx | pdf */
function ps_export_handle(PDO $pdo): void {
    $f = (string)($_GET['ps_export'] ?? ''); if (!in_array($f, ['xlsx', 'pdf'], true)) return;
    require_once __DIR__ . '/report_ir.php'; require_once __DIR__ . '/doc_export.php';
    [$from, $to, $stall, $one] = ps_request($pdo); $D = ps_data($pdo, $from, $to, $stall); $B = ps_blocks($D);
    $sub = ps_dmy($from) . ($from === $to ? '' : ' - ' . ps_dmy($to)) . ' | ' . t('ps.stall') . ': ' . ($stall ? $D['stalls'][$stall] : t('common.all'));
    $base = 'petty-cash-summary-' . $from . ($from === $to ? '' : '_to_' . $to) . ($stall ? '-stall' . $stall : '');
    if ($f === 'xlsx') ir_xlsx_download([mb_substr(t('ps.title'), 0, 31) => array_map(fn($b) => ['title' => $b['title'], 'head' => $b['head'], 'rows' => $b['rows'], 'align' => $b['align']], $B)], $base . '.xlsx');
    doc_send($f, t('ps.title'), $sub, $B, $base);
}

/** The whole component: heading, filters, tables. $path = page path for the form / export links; $export = show the Excel / Word / PDF buttons */
function ps_render(PDO $pdo, string $path, bool $export = false, ?array $events = null): void {
    [$from, $to, $stall, $one] = ps_request($pdo); $D = ps_data($pdo, $from, $to, $stall, $events);
    $keep = $_GET; foreach (array_keys($keep) as $k) if (strpos((string)$k, 'ps_') === 0) unset($keep[$k]);
    $qs = fn(string $f) => url($path) . '?' . http_build_query(array_merge($_GET, ['ps_from' => $from, 'ps_to' => $to, 'ps_date' => $one, 'ps_stall' => $stall ?: '', 'ps_export' => $f]));
    ?>
<section class="card ps">
  <div class="ps-head"><h2><?= e(t('ps.title')) ?></h2>
    <?= $export ? export_bar([['Excel', $qs('xlsx')], ['PDF', $qs('pdf'), true]]) : '' ?></div>
  <p class="muted small"><?= e(t('ps.note')) ?></p>
  <form method="get" class="ps-filters" action="<?= e(url($path)) ?>">
    <?php foreach ($keep as $k => $v): if (is_array($v)) continue; ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach; ?>
    <label class="field"><span><?= e(t('ps.date')) ?></span><input type="date" name="ps_date" value="<?= e($one) ?>"></label>
    <label class="field"><span><?= e(t('ps.from')) ?></span><input type="date" name="ps_from" value="<?= e($from) ?>"></label>
    <label class="field"><span><?= e(t('ps.to')) ?></span><input type="date" name="ps_to" value="<?= e($to) ?>"></label>
    <label class="field"><span><?= e(t('ps.stall')) ?></span><select name="ps_stall"><option value="0"><?= e(t('common.all')) ?></option>
      <?php foreach ($D['stalls'] as $id => $nm): ?><option value="<?= (int)$id ?>" <?= $stall === (int)$id ? 'selected' : '' ?>><?= e($nm) ?></option><?php endforeach; ?></select></label>
    <div class="field-actions"><button class="btn btn-primary"><?= e(t('common.apply')) ?></button><a class="btn btn-ghost" href="<?= e(url($path) . ($keep ? '?' . http_build_query($keep) : '')) ?>"><?= e(t('common.reset')) ?></a></div>
  </form>
  <?php if ($D['capped']): ?><p class="alert alert-error"><?= e(t('ps.capped', ['n' => PS_MAX_DAYS])) ?></p><?php endif; ?>
  <?php if ($stall): ?>
    <h3 class="ps-h"><?= e($D['stalls'][$stall]) ?></h3>
    <table class="ps-tbl"><thead><tr><th><?= e(t('th.date')) ?></th><th><?= e(t('ps.opening')) ?></th><th><?= e(t('ps.inward')) ?></th><th><?= e(t('ps.outward')) ?></th><th><?= e(t('ps.closing')) ?></th></tr></thead><tbody>
    <?php foreach ($D['dates'] as $d): [$o, $i, $u, $c] = $D['rows'][$d][$stall]; ?>
      <tr><td><?= e(ps_dmy($d)) ?></td><td><?= e(ps_money($o)) ?></td><td><?= e(ps_money($i)) ?></td><td><?= e(ps_money($u)) ?></td><td><b><?= e(ps_money($c)) ?></b></td></tr>
    <?php endforeach; [$o, $i, $u, $c] = $D['total']; ?>
    </tbody><tfoot><tr><td><?= e(t('common.total')) ?></td><td><?= e(ps_money($o)) ?></td><td><?= e(ps_money($i)) ?></td><td><?= e(ps_money($u)) ?></td><td><?= e(ps_money($c)) ?></td></tr></tfoot></table>
  <?php else: foreach ($D['dates'] as $d): ?>
    <h3 class="ps-h"><?= e(ps_dmy($d)) ?></h3>
    <table class="ps-tbl"><thead><tr><th><?= e(t('common.stall')) ?></th><th><?= e(t('ps.opening')) ?></th><th><?= e(t('ps.inward')) ?></th><th><?= e(t('ps.outward')) ?></th><th><?= e(t('ps.closing')) ?></th></tr></thead><tbody>
    <?php foreach ($D['rows'][$d] as $k => [$o, $i, $u, $c]): ?>
      <tr class="<?= $k === 0 ? 'ps-overall' : '' ?>"><td><?= e($k === 0 ? t('ps.overall') : $D['stalls'][$k]) ?></td><td><?= e(ps_money($o)) ?></td><td><?= e(ps_money($i)) ?></td><td><?= e(ps_money($u)) ?></td><td><b><?= e(ps_money($c)) ?></b></td></tr>
    <?php endforeach; ?></tbody></table>
  <?php endforeach; endif; ?>
</section>
<?php
}
