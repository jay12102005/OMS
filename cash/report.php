<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/cash_statement.php';
require_once __DIR__ . '/../includes/cash_day.php';
require_once __DIR__ . '/../includes/direct.php';
require_once __DIR__ . '/../includes/report_ir.php';
require_once __DIR__ . '/../includes/doc_export.php';
$me = require_login(['cash', 'super_admin']);
$pdo = db();

$valid = fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d) && strtotime($d) !== false;
$from = $valid($_GET['from'] ?? '') ? $_GET['from'] : business_date();
$to   = $valid($_GET['to'] ?? '')   ? $_GET['to']   : business_date();
$one  = $valid($_GET['date'] ?? '') ? $_GET['date'] : '';   // single date filter
if ($one) { $from = $to = $one; }
$stalls = $pdo->query("SELECT id, name FROM stalls WHERE event_id = " . ev() . " ORDER BY type, id")->fetchAll();
$sel = (int)($_GET['stall'] ?? 0);
$byStall = array_column($stalls, 'name', 'id');
if ($sel && !isset($byStall[$sel])) $sel = 0;
$qs = http_build_query(array_filter(['from' => $_GET['from'] ?? '', 'to' => $_GET['to'] ?? '', 'date' => $one, 'stall' => $sel ?: ''], fn($v) => $v !== ''));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {   // Submit day (cash person) / Allow edit + Cancel (super admin)
    csrf_verify(); $act = (string)($_POST['action'] ?? ''); $ps = (int)($_POST['stall'] ?? 0); $pd = (string)($_POST['date'] ?? '');
    if (!isset($byStall[$ps]) || !$valid($pd)) flash(t('err.access_denied'), 'error');
    elseif ($act === 'day_submit' && $me['role'] === 'cash') { $err = cash_day_submit($pdo, $ps, $pd, (int)$me['id']); if ($err) flash($err, 'error'); else flash(t('cash.day_submitted')); }
    elseif ($act === 'allow_edit' && $me['role'] === 'super_admin' && cash_edit_ready()) {
        if ($pd >= business_date() && !cash_day_row($pdo, $ps, $pd)) flash(t('cd.err_not_submitted'), 'error');
        else { $pdo->prepare('INSERT INTO cash_day_edits (stall_id, entry_date, granted_by) VALUES (?,?,?) ON DUPLICATE KEY UPDATE granted_by = VALUES(granted_by), granted_at = CURRENT_TIMESTAMP')->execute([$ps, $pd, (int)$me['id']]); flash(t('cd.allowed') . ' ' . $byStall[$ps] . ' · ' . fmt_date(strtotime($pd))); }
    }
    elseif ($act === 'cancel_edit' && $me['role'] === 'super_admin' && cash_edit_ready()) { $pdo->prepare('DELETE FROM cash_day_edits WHERE stall_id = ? AND entry_date = ?')->execute([$ps, $pd]); flash(t('cd.cancelled')); }
    else flash(t('err.access_denied'), 'error');
    redirect('cash/report.php' . ($qs ? '?' . $qs : ''));
}

$w = 'entry_date BETWEEN ? AND ?'; $p = [$from, $to];
if ($sel) { $w .= ' AND stall_id = ?'; $p[] = $sel; }
else $w .= ' AND stall_id IN (' . implode(',', array_map('intval', array_keys($byStall) ?: [0])) . ')';   // only the stalls of this event
$st = $pdo->prepare("SELECT * FROM cash_entries WHERE $w ORDER BY entry_date DESC, stall_id, round_no"); $st->execute($p);
$rows = $st->fetchAll(); $lab = [];   // $lab: group key => combined name ("Ice + Namkeen"); the entries of a stall's Scan & Delivery categories are ONE column
foreach ($rows as &$r) { $k = cgrp_key((int)$r['stall_id'], (string)$r['category']); $r['category'] = $k; $lab[$k] = cgrp_name((int)$r['stall_id'], $k); } unset($r);
$st = $pdo->prepare("SELECT * FROM cash_days WHERE $w"); $st->execute($p);
$days = []; $dayRow = []; foreach ($st->fetchAll() as $r) { $days[$r['stall_id']][$r['entry_date']] = true; $dayRow[$r['stall_id']][$r['entry_date']] = $r; }
$granted = []; if (cash_edit_ready()) { $st = $pdo->prepare("SELECT stall_id, entry_date FROM cash_day_edits WHERE $w"); $st->execute($p); foreach ($st->fetchAll() as $r) $granted[$r['stall_id']][$r['entry_date']] = true; }

$grand = 0; $roundTot = []; $stallTot = []; $notes = []; $coins = []; $detail = [];
foreach ($rows as $r) {
    $t = (float)$r['total']; $sid = (int)$r['stall_id']; $rn = (int)$r['round_no'];
    $grand += $t;
    $roundTot[$rn][$r['category']] = ($roundTot[$rn][$r['category']] ?? 0) + $t;
    $stallTot[$sid] = ($stallTot[$sid] ?? 0) + $t;
    foreach (NOTES as $n) $notes[$sid][$n] = ($notes[$sid][$n] ?? 0) + (int)$r['n' . $n];
    $coins[$sid] = ($coins[$sid] ?? 0) + (float)($r['coin'] ?? 0) + (int)$r['n5'] * 5 + (int)$r['n2'] * 2 + (int)$r['n1'];
    $detail[$sid][$r['entry_date']][$rn][$r['category']] = ($detail[$sid][$r['entry_date']][$rn][$r['category']] ?? 0) + $t;
}
// online collection (added per stall and date)
$st = $pdo->prepare("SELECT * FROM online_collections WHERE $w ORDER BY entry_date DESC, stall_id, id"); $st->execute($p);
$onlineRows = $st->fetchAll(); foreach ($onlineRows as &$r) { if ((string)($r['category'] ?? '') !== '') { $k = cgrp_key((int)$r['stall_id'], (string)$r['category']); $r['category'] = $k; $lab[$k] = cgrp_name((int)$r['stall_id'], $k); } } unset($r); $onlineGrand = 0.0; $onlineByCat = []; $onlineTot = []; $onlineDay = [];
foreach ($onlineRows as $r) {
    $a = (float)$r['amount']; $sid = (int)$r['stall_id'];
    $onlineByCat[(string)($r['category'] ?? '')] = ($onlineByCat[(string)($r['category'] ?? '')] ?? 0) + $a; $onlineGrand += $a; $onlineTot[$sid] = ($onlineTot[$sid] ?? 0) + $a;
    $onlineDay[$sid][$r['entry_date']][] = $r;
}
$allStalls = array_unique(array_merge(array_keys($stallTot), array_keys($onlineTot))); sort($allStalls);
$dayKeys = [];   // every stall + date that has cash or online data
foreach ($detail as $sid => $bd) foreach ($bd as $d => $_) $dayKeys[$sid][$d] = true;
foreach ($onlineDay as $sid => $bd) foreach ($bd as $d => $_) $dayKeys[$sid][$d] = true;
[$autoMoney, $autoEmpty] = cash_auto_days($pdo, $from, $to, $sel, $dayKeys);   // past days without an entry of the cash person = submitted automatically
foreach ($autoMoney as $sid => $bd) foreach ($bd as $d => $_) $dayKeys[$sid][$d] = true;   // the stall admin collected money on it: the day gets its card
krsort($dayKeys); foreach ($dayKeys as &$ds) krsort($ds); unset($ds);
$hasData = $rows || $onlineRows || $autoMoney;
$offStall = array_flip($pdo->query('SELECT id FROM stalls WHERE is_active = 0 AND event_id = ' . ev())->fetchAll(PDO::FETCH_COLUMN));   // the cash person cannot open a stall that is OFF
$stmt = cash_statement($pdo, $from, $to, $sel);
if (($_GET['export'] ?? '') === 'xlsx') cash_statement_xlsx($stmt, 'cash-collection-report-' . ($from === $to ? $from : $from . '_to_' . $to) . ($sel ? '-stall' . $sel : '') . '.xlsx');
$rounds = cash_rounds_for_report($pdo, $from, $to, $sel);
if (($f = doc_requested()) !== '') {   // Word / PDF: the same parts, in the same order as this page
    $blocks = [['k' => 'stats', 'rows' => array_values(array_filter([
        [t('cash.all_total'), money($grand + $onlineGrand)], [t('cash.grand_total'), money($grand)], [t('cash.online_total'), money($onlineGrand)],
        ...((count($onlineByCat) > 1 || (string)array_key_first($onlineByCat) !== '') ? array_map(fn($c, $a) => [t('pay.online') . ((string)$c !== '' && cat_valid((string)$c) ? ' (' . ($lab[(string)$c] ?? cat_name((string)$c)) . ')' : ''), money((float)$a)],
            array_keys(array_filter($onlineByCat, fn($a) => (float)$a != 0.0 || count($onlineByCat) <= 1)), array_values(array_filter($onlineByCat, fn($a) => (float)$a != 0.0 || count($onlineByCat) <= 1))) : []),
        [t('cash.entries'), (string)count($rows)], [t('cash.days_submitted'), (string)array_sum(array_map('count', $days))],
    ]))],
    ['k' => 'statement', 'title' => t('cash.st_title'), 'stmt' => $stmt, 'note' => t('cash.st_note')]];
    if ($rows) {
        $nr = []; foreach ($notes as $sid => $nn) $nr[] = array_merge([$byStall[$sid] ?? (string)$sid], array_map(fn($n) => (int)($nn[$n] ?? 0), NOTES), [(float)($coins[$sid] ?? 0)]);
        $blocks[] = ['title' => t('cash.notes_wise'), 'head' => array_merge([t('common.stall')], array_map(fn($n) => cur_pre(cur_sym()) . $n, NOTES), [t('uc.coin')]), 'rows' => $nr, 'align' => array_merge(['L'], array_fill(0, count(NOTES) + 1, 'R'))];
    }
    if ($hasData) {
        $blocks[] = ['k' => 'h', 'text' => t('cash.details')];
        foreach ($dayKeys as $sid => $dates) foreach ($dates as $date => $_) {
            $byRound = $detail[$sid][$date] ?? []; $dt = 0; foreach ($byRound as $r) $dt += array_sum($r);
            $on = $onlineDay[$sid][$date] ?? []; $onT = 0; foreach ($on as $r) $onT += (float)$r['amount'];
            $cols = array_values(array_filter(cash_cats_all(), function ($c) use ($sid, $byRound) { if (stall_cat_ok((int)$sid, $c) && in_array($c, cash_stall_cats((int)$sid), true)) return true; foreach ($byRound as $r) if (isset($r[$c])) return true; return false; }));
            $ttl = ($byStall[$sid] ?? $sid) . ' - ' . fmt_date(strtotime($date)) . (!empty($days[$sid][$date]) ? ' - ' . t('cash.day_done') : (isset($autoMoney[$sid][$date]) ? ' - ' . t('cd.auto_done') : ''));
            if ($am = $autoMoney[$sid][$date] ?? null) { $blocks[] = ['k' => 'text', 'text' => $ttl . ': ' . t('mc.stall_box') . ' - ' . t('pay.cash') . ' ' . money($am['cash'], (int)$sid) . ', ' . t('pay.online') . ' ' . money($am['online'], (int)$sid)]; continue; }
            if ($byRound) {
                $rr = []; foreach ($rounds as $n => $_rd) $rr[] = array_merge([round_label($n)], array_map(fn($c) => isset($byRound[$n][$c]) ? (float)$byRound[$n][$c] : '-', $cols), [(float)array_sum($byRound[$n] ?? [])]);
                $rr[] = ['c' => array_merge([t('cash.grand_total')], array_fill(0, count($cols), ''), [(float)$dt]), 'b' => true];
                $blocks[] = ['title' => $ttl, 'head' => array_merge([t('cash.round')], array_map(fn($c) => cgrp_name((int)$sid, $c), $cols), [t('common.total')]), 'rows' => $rr, 'align' => array_merge(['L'], array_fill(0, count($cols) + 1, 'R'))];
                $ttl = '';
            }
            if ($on) {
                $or = []; foreach ($on as $n => $r) $or[] = [(string)($n + 1), !empty($r['category']) && cat_valid($r['category']) ? ($lab[$r['category']] ?? cat_name($r['category'])) : '-', fmt_dt(strtotime($r['submitted_at'])), (float)$r['amount']];
                $or[] = ['c' => [t('cash.online_total_day'), '', '', (float)$onT], 'b' => true];
                $blocks[] = ['title' => $ttl, 'head' => [t('cash.online_total'), t('cat.category'), t('cash.online_added_at'), t('th.amount')], 'rows' => $or, 'align' => ['L', 'L', 'L', 'R']];
                $ttl = '';
            }
            $blocks[] = ['k' => 'text', 'b' => true, 'text' => ($ttl !== '' ? $ttl . ': ' : '') . t('cash.day_total') . ' (' . t('cash.all_total') . '): ' . money($dt + $onT, (int)$sid)];
        }
    }
    doc_send($f, t('nav.cash_report'), ir_period($from, $to) . ($sel ? ' | ' . t('common.stall') . ': ' . ($byStall[$sel] ?? '') : ''), $blocks, 'cash-collection-report-' . ($from === $to ? $from : $from . '_to_' . $to) . ($sel ? '-stall' . $sel : ''));
}
render_header(t('nav.cash_report'), 'cashrep');
?>
<div class="page-head"><h1 class="page-title"><?= e(t('nav.cash_report')) ?></h1>
  <?php $xq = fn($f) => url('cash/report.php') . '?' . http_build_query(['from' => $from, 'to' => $to, 'stall' => $sel ?: '', 'export' => $f]); ?>
  <?= export_bar([['Excel', $xq('xlsx')], ['PDF', $xq('pdf'), true]]) ?></div>
<form method="get" class="card filters">
  <label class="field"><span><?= e(t('rep.f_date')) ?></span><input type="date" name="date" value="<?= e($one) ?>"></label>
  <label class="field"><span><?= e(t('rep.from')) ?></span><input type="date" name="from" value="<?= e($from) ?>"></label>
  <label class="field"><span><?= e(t('rep.to')) ?></span><input type="date" name="to" value="<?= e($to) ?>"></label>
  <label class="field"><span><?= e(t('common.stall')) ?></span>
    <select name="stall"><option value=""><?= e(t('common.all')) ?></option><?php foreach ($stalls as $s): ?><option value="<?= (int)$s['id'] ?>" <?= $sel === (int)$s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></label>
  <div class="field-actions"><button class="btn btn-primary"><?= e(t('common.apply')) ?></button><a class="btn btn-ghost" href="<?= e(url('cash/report.php')) ?>"><?= e(t('common.reset')) ?></a></div>
</form>
<?php if ($me['role'] === 'cash') render_cash_edit_days(cash_edit_days($pdo, ev())); ?>

<div class="stats">
  <div class="stat stat-main"><span><?= e(t('cash.all_total')) ?></span><b><?= e(money($grand + $onlineGrand)) ?></b></div>
  <div class="stat"><span><?= e(t('cash.grand_total')) ?></span><b><?= e(money($grand)) ?></b></div>
  <div class="stat"><span><?= e(t('cash.online_total')) ?></span><b><?= e(money($onlineGrand)) ?></b></div>
  <?php if (count($onlineByCat) > 1 || (string)array_key_first($onlineByCat) !== '') echo online_cat_stats($onlineByCat, $lab); ?>
  <div class="stat"><span><?= e(t('cash.entries')) ?></span><b><?= count($rows) ?></b></div>
  <div class="stat"><span><?= e(t('cash.days_submitted')) ?></span><b><?= array_sum(array_map('count', $days)) ?></b></div>
</div>

<section class="card">
  <div class="st-head"><h2><?= e(t('cash.st_title')) ?></h2></div>
  <?php render_cash_statement($stmt); ?>
  <p class="muted small"><?= e(t('cash.st_note')) ?></p>
</section>

<?php if ($rows): ?>
<section class="card">
  <h2><?= e(t('cash.notes_wise')) ?></h2>
  <table class="rtable"><thead><tr><th><?= e(t('common.stall')) ?></th><?php foreach (NOTES as $n): ?><th class="num"><?= e(cur_pre(cur_sym())) . $n ?></th><?php endforeach; ?><th class="num"><?= e(t('uc.coin')) ?></th></tr></thead><tbody>
  <?php foreach ($notes as $sid => $nn): ?><tr><td data-label="<?= e(t('common.stall')) ?>"><b><?= e($byStall[$sid] ?? $sid) ?></b></td>
    <?php foreach (NOTES as $n): ?><td data-label="<?= e(cur_pre(cur_sym())) . $n ?>" class="num"><?= (int)($nn[$n] ?? 0) ?></td><?php endforeach; ?><td data-label="<?= e(t('uc.coin')) ?>" class="num"><?= e(money($coins[$sid] ?? 0, (int)$sid)) ?></td></tr><?php endforeach; ?>
  </tbody></table>
</section>
<?php endif; ?>

<?php if ($hasData): ?>
<h2 class="sec-title"><?= e(t('cash.details')) ?></h2>
<?php foreach ($dayKeys as $sid => $dates): foreach ($dates as $date => $_):
    $byRound = $detail[$sid][$date] ?? []; $dt = 0; foreach ($byRound as $r) $dt += array_sum($r);
    $on = $onlineDay[$sid][$date] ?? []; $onT = 0; foreach ($on as $r) $onT += (float)$r['amount'];
    $cols = array_values(array_filter(cash_cats_all(), function ($c) use ($sid, $byRound) { if (stall_cat_ok((int)$sid, $c) && in_array($c, cash_stall_cats((int)$sid), true)) return true; foreach ($byRound as $r) if (isset($r[$c])) return true; return false; }));   // the stall's categories + any that has data ?>
<section class="card">
  <h2><?= e($byStall[$sid] ?? $sid) ?> · <?= e(fmt_date(strtotime($date))) ?>
    <?php $isDone = !empty($days[$sid][$date]); $isGr = !empty($granted[$sid][$date]); $ec = (int)($dayRow[$sid][$date]['edit_count'] ?? 0); $am = $autoMoney[$sid][$date] ?? null;
          if ($isDone): ?><span class="badge b-green">✔ <?= e(t('cash.day_done')) ?></span><?= $ec ? ' <span class="badge b-amber">' . e(t('cd.edited_n', ['n' => $ec])) . '</span>' : '' ?><?= $isGr ? ' <span class="badge b-blue">✏️ ' . e(t('cd.edit_allowed')) . '</span>' : '' ?><?php else: ?><span class="badge <?= $am ? 'b-green' : 'b-amber' ?>"><?= $am ? '✔ ' . e(t('cd.auto_done')) : e(t('cash.day_not_submitted')) ?></span><?= $isGr ? ' <span class="badge b-blue">✏️ ' . e(t('cd.edit_allowed')) . '</span>' : '' ?><?php endif; ?></h2>
  <div class="unlock-row">
    <?php $post = fn(string $act, string $label, string $cls, string $conf = '') => print('<form method="post" class="inline" ' . ($conf !== '' ? 'onsubmit="return confirm(' . e(json_encode($conf, JSON_UNESCAPED_UNICODE)) . ')"' : '') . '>' . csrf_field() . '<input type="hidden" name="action" value="' . $act . '"><input type="hidden" name="stall" value="' . (int)$sid . '"><input type="hidden" name="date" value="' . e($date) . '"><button class="btn btn-sm ' . $cls . '">' . $label . '</button></form>');
    if ($me['role'] === 'cash' && !$isDone && !$am) $post('day_submit', '✔ ' . e(t('cash.day_submit')), 'btn-success', t('cash.confirm_day'));
    if ($me['role'] === 'cash' && $isGr && ($isDone || $date < business_date()) && ($byStall[$sid] ?? null) !== null): $stt = $pdo->prepare('SELECT type FROM stalls WHERE id = ?'); $stt->execute([$sid]); if ($stt->fetchColumn() === 'food'): ?><a class="btn btn-sm btn-outline" href="<?= e(url('cash/rounds.php?stall=' . (int)$sid . '&date=' . $date)) ?>">✏️ <?= e(t('cd.edit_this_day')) ?></a><?php endif; endif;
    if ($me['role'] === 'super_admin' && isset($offStall[$sid]) && !$isGr) echo '<span class="muted small">' . e(t('cd.stall_off')) . '</span>';
    elseif ($me['role'] === 'super_admin' && ($isDone || $date < business_date()) && !$isGr && cash_edit_ready()) $post('allow_edit', '✏️ ' . e(t('cd.allow_edit')), 'btn-outline', t('cd.confirm_allow'));
    if ($me['role'] === 'super_admin' && $isGr) $post('cancel_edit', '✕ ' . e(t('cd.cancel_edit')), 'btn-ghost'); ?>
  </div>
  <?php if ($am): ?>
  <p class="muted small"><?= e(t('cd.auto_note')) ?></p>
  <p><b><?= e(t('mc.stall_box')) ?>:</b> <span class="badge b-blue"><?= e(t('pay.cash')) ?> <?= e(money($am['cash'], (int)$sid)) ?></span> <span class="badge b-blue"><?= e(t('pay.online')) ?> <?= e(money($am['online'], (int)$sid)) ?></span></p>
  <?php endif; ?>
  <?php if ($byRound): ?>
  <table class="rtable"><thead><tr><th><?= e(t('cash.round')) ?></th>
    <?php foreach ($cols as $c): ?><th class="num"><?= e(cgrp_name((int)$sid, $c)) ?></th><?php endforeach; ?><th class="num"><?= e(t('common.total')) ?></th></tr></thead><tbody>
  <?php foreach ($rounds as $n => $_rd): ?>
    <tr><td data-label="<?= e(t('cash.round')) ?>"><b><?= e(round_label($n)) ?></b></td>
      <?php foreach ($cols as $c): ?><td data-label="<?= e(cgrp_name((int)$sid, $c)) ?>" class="num"><?= isset($byRound[$n][$c]) ? e(money($byRound[$n][$c], (int)$sid)) : '<span class="muted">—</span>' ?></td><?php endforeach; ?>
      <td data-label="<?= e(t('common.total')) ?>" class="num"><b><?= e(money(array_sum($byRound[$n] ?? []), (int)$sid)) ?></b></td></tr>
  <?php endforeach; ?>
  </tbody><tfoot><tr class="grand-row"><td colspan="<?= count($cols) + 1 ?>"><b><?= e(t('cash.grand_total')) ?></b></td><td class="num"><b><?= e(money($dt, (int)$sid)) ?></b></td></tr></tfoot></table>
  <?php endif; ?>
  <?php if ($on): ?>
  <table class="rtable"><thead><tr><th><?= e(t('cash.online_total')) ?></th><th><?= e(t('cat.category')) ?></th><th><?= e(t('cash.online_added_at')) ?></th><th class="num"><?= e(t('th.amount')) ?></th></tr></thead><tbody>
    <?php foreach ($on as $n => $r): ?><tr><td data-label="#"><?= $n + 1 ?></td><td data-label="<?= e(t('cat.category')) ?>"><?= !empty($r['category']) && cat_valid($r['category']) ? e(cat_icon($r['category']) . ' ' . ($lab[$r['category']] ?? cat_name($r['category']))) : '<span class="muted">—</span>' ?></td><td data-label="<?= e(t('cash.online_added_at')) ?>"><?= e(fmt_dt(strtotime($r['submitted_at']))) ?></td><td data-label="<?= e(t('th.amount')) ?>" class="num"><?= e(money($r['amount'])) ?></td></tr><?php endforeach; ?>
  </tbody><tfoot><tr class="grand-row"><td colspan="3"><b><?= e(t('cash.online_total_day')) ?></b></td><td class="num"><b><?= e(money($onT, (int)$sid)) ?></b></td></tr></tfoot></table>
  <?php endif; ?>
  <?php if ($on): $byC = []; foreach ($on as $r) $byC[(string)($r['category'] ?? '')] = ($byC[(string)($r['category'] ?? '')] ?? 0) + (float)$r['amount']; if (count($byC) > 1 || key($byC) !== ''): ?>
  <p class="muted small"><?php foreach ($byC as $c => $a2): ?><span class="badge b-blue"><?= e(t('pay.online')) ?> (<?= $c !== '' && cat_valid($c) ? e($lab[$c] ?? cat_name($c)) : '—' ?>) <?= e(money($a2, (int)$sid)) ?></span> <?php endforeach; ?></p>
  <?php endif; endif; ?>
  <p class="day-all"><b><?= e(t('cash.day_total')) ?> (<?= e(t('cash.all_total')) ?>): <?= e(money($dt + $onT, (int)$sid)) ?></b></p>
</section>
<?php endforeach; endforeach; endif; ?>
<?php if ($autoEmpty && $me['role'] === 'super_admin'): $nEmpty = count($autoEmpty); ?>
<section class="card">
  <h2><?= e(t('cd.empty_title')) ?> <span class="muted">(<?= $nEmpty ?>)</span></h2>
  <p class="muted small"><?= e(t('cd.empty_note')) ?><?= $nEmpty > 100 ? ' ' . e(t('cd.empty_max', ['n' => 100])) : '' ?></p>
  <table class="rtable"><thead><tr><th><?= e(t('common.stall')) ?></th><th><?= e(t('th.date')) ?></th><th><?= e(t('th.status')) ?></th><th></th></tr></thead><tbody>
  <?php foreach (array_slice($autoEmpty, 0, 100) as [$sid, $date]): $isGr = !empty($granted[$sid][$date]); ?>
    <tr><td data-label="<?= e(t('common.stall')) ?>"><b><?= e($byStall[$sid] ?? $sid) ?></b></td><td data-label="<?= e(t('th.date')) ?>"><?= e(fmt_date(strtotime($date))) ?></td>
      <td data-label="<?= e(t('th.status')) ?>"><?= $isGr ? '<span class="badge b-blue">✏️ ' . e(t('cd.edit_allowed')) . '</span>' : '<span class="badge b-green">✔ ' . e(t('cd.auto_done')) . '</span>' ?></td>
      <td class="actions"><?php if (cash_edit_ready()): ?><form method="post" class="inline"<?= $isGr ? '' : ' onsubmit="return confirm(' . e(json_encode(t('cd.confirm_allow'), JSON_UNESCAPED_UNICODE)) . ')"' ?>><?= csrf_field() ?><input type="hidden" name="action" value="<?= $isGr ? 'cancel_edit' : 'allow_edit' ?>"><input type="hidden" name="stall" value="<?= (int)$sid ?>"><input type="hidden" name="date" value="<?= e($date) ?>"><button class="btn btn-sm <?= $isGr ? 'btn-ghost' : 'btn-outline' ?>"><?= $isGr ? '✕ ' . e(t('cd.cancel_edit')) : '✏️ ' . e(t('cd.allow_edit')) ?></button></form><?php endif; ?></td></tr>
  <?php endforeach; ?>
  </tbody></table>
</section>
<?php endif; ?>
<?php render_footer(); ?>
