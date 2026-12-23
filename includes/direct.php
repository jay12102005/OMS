<?php
require_once __DIR__ . '/collect_rules.php';
require_once __DIR__ . '/user_collect.php';
/** Direct collection: money of a category that is OFF (no users, no orders), entered by the stall admin as many times as needed.
 *  Table direct_collections (upgrade.sql section 20). Tally: its cash total is compared with the Cash Collection Report (cash person) of the same stall + category. */
function direct_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = (bool)db()->query("SHOW TABLES LIKE 'direct_collections'")->fetchColumn(); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** categories this stall has (ticked) but that are OFF in Settings, limited to what the logged-in stall admin manages */
function direct_cats(int $stallId): array { return array_values(array_filter(stall_cats($stallId), fn($c) => !stall_cat_cash_on($stallId, $c))); }
/** [stall][category] => ['cash'=>, 'online'=>, 'n'=>] for a date range (this event) */
function direct_totals(PDO $pdo, string $from, string $to, int $stallId = 0): array {
    if (!direct_ready()) return [];
    $st = $pdo->prepare('SELECT stall_id, category, COUNT(*) n, SUM(cash_amount) c, SUM(online_amount) o FROM direct_collections WHERE entry_date BETWEEN ? AND ? AND stall_id IN (SELECT id FROM stalls WHERE event_id = ' . (int)ev() . ')' . ($stallId ? ' AND stall_id = ' . (int)$stallId : '') . ' GROUP BY stall_id, category');
    $st->execute([$from, $to]); $out = [];
    foreach ($st->fetchAll() as $r) $out[(int)$r['stall_id']][$r['category']] = ['cash' => (float)$r['c'], 'online' => (float)$r['o'], 'n' => (int)$r['n']];
    return $out;
}

function dcn_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = (bool)db()->query("SHOW COLUMNS FROM direct_collections LIKE 'n500'")->fetchColumn(); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** note counts + coin from POST; returns [counts, coin, ok] */
function dc_read_cash(): array {
    $counts = []; $ok = true;
    foreach (UC_NOTES as $n) { $v = trim((string)($_POST['n' . $n] ?? '')); if ($v === '') $v = '0'; if (!preg_match('/^\d{1,7}$/', $v)) $ok = false; $counts[$n] = (int)$v; }
    $coin = trim((string)($_POST['coin'] ?? '')); if ($coin === '') $coin = '0'; if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $coin)) $ok = false;
    return [$counts, $coin, $ok];
}
function dc_cash_sum(array $counts, $coin): float { $c = (float)$coin; foreach ($counts as $n => $k) $c += $n * $k; return $c; }
/** every category this stall admin works with is OFF: his menu is only Stock Order + User Cash, and User Cash is the direct collection */
function direct_only(int $stallId): bool { return direct_ready() && direct_cats($stallId) && !stall_cats_on($stallId); }

/** Multi collection OFF (cash, or online of this category): a second direct entry of that kind for the same day is refused. */
function direct_single_block(PDO $pdo, int $sid, string $cat, string $date, float $cash, float $online, &$msg): bool {
    if (($w = multi_gap_wait('SELECT TIMESTAMPDIFF(SECOND, MAX(submitted_at), NOW()) FROM direct_collections WHERE stall_id = ? AND category = ?', [$sid, $cat])) > 0) { $msg = multi_gap_msg($w); return true; }
    $st = $pdo->prepare('SELECT COALESCE(SUM(cash_amount > 0), 0) c, COALESCE(SUM(online_amount > 0), 0) o FROM direct_collections WHERE stall_id = ? AND category = ? AND entry_date = ?'); $st->execute([$sid, $cat, $date]); $n = $st->fetch();
    if ($cash > 0 && !multi_on('cash') && (int)$n['c'] > 0) { $msg = t('mc.err_single', ['mode' => t('pay.cash')]); return true; }
    if ($online > 0 && !multi_on('online', $cat) && (int)$n['o'] > 0) { $msg = t('mc.err_single', ['mode' => mode_label('online:' . $cat)]); return true; }
    return false;
}

/** POST of the direct collection panel (User Cash page). Always redirects to $self. */
function direct_handle(array $me, int $sid, array $cats, string $date, string $self): void {
    csrf_verify(); $pdo = db();
    if (!direct_ready()) redirect($self);
    $act = (string)($_POST['dc'] ?? '');
    $inCats = implode(',', array_map(fn($c) => $pdo->quote($c), $cats ?: ['-']));
    if ($act === 'delete') {   // only after the super admin opened a Delete for this entry; it works once
        $q = $pdo->prepare("SELECT d.id, r.id AS rid FROM direct_collections d JOIN direct_edit_requests r ON r.direct_id = d.id AND r.status = 'approved' AND r.kind = 'delete' WHERE d.id = ? AND d.stall_id = ? AND d.category IN ($inCats) ORDER BY r.id DESC LIMIT 1"); $q->execute([(int)($_POST['id'] ?? 0), $sid]); $x = $q->fetch();
        if (!dcr_ready() || !$x) flash(t('mc.err_locked'), 'error');
        else {
            $pdo->prepare("UPDATE direct_edit_requests SET status = 'done' WHERE direct_id = ?")->execute([(int)$x['id']]);
            $pdo->prepare('DELETE FROM direct_collections WHERE id = ?')->execute([(int)$x['id']]);
            flash(t('dc.deleted'));
        }
        redirect($self);
    }
    if ($act === 'request') {   // an entry is never deleted: the stall admin asks the super admin to open ONE edit of it
        $q = $pdo->prepare("SELECT MAX(id) FROM direct_collections WHERE stall_id = ? AND category IN ($inCats)"); $q->execute([$sid]); $lastId = (int)$q->fetchColumn();   // only the LAST entry can be asked for
        $did = ((int)($_POST['id'] ?? 0) === $lastId && $lastId > 0) ? $lastId : 0;
        if (!dcr_ready()) flash(t('dcr.sql_needed'), 'error');
        elseif (!$did) flash(t('err.access_denied'), 'error');
        else {
            $q = $pdo->prepare("SELECT 1 FROM direct_edit_requests WHERE direct_id = ? AND status IN ('pending','approved')"); $q->execute([$did]);
            if ($q->fetchColumn()) flash(t('dcr.err_active'), 'error');
            else { $pdo->prepare('INSERT INTO direct_edit_requests (direct_id, stall_id, requested_by) VALUES (?,?,?)')->execute([$did, $sid, (int)$me['id']]); flash(t('dc.req_sent')); }
        }
        redirect($self);
    }
    if ($act === 'edit') {   // one correction of an entry: after the super admin accepted its request, or after the cash person pressed Edit (cash and / or online of that day)
        $q = $pdo->prepare("SELECT * FROM direct_collections WHERE id = ? AND stall_id = ? AND category IN ($inCats)"); $q->execute([(int)($_POST['id'] ?? 0), $sid]); $row = $q->fetch();
        if (!$row) { flash(t('err.access_denied'), 'error'); redirect($self); }
        $apr = null; $aprRow = null;
        if (dcr_ready()) { $q = $pdo->prepare("SELECT id, kind FROM direct_edit_requests WHERE direct_id = ? AND status = 'approved' AND kind IN ('edit','e_cash','e_onl') ORDER BY id DESC LIMIT 1"); $q->execute([(int)$row['id']]); $aprRow = $q->fetch() ?: null; $apr = $aprRow ? (int)$aprRow['id'] : null; }
        $ck = 'online:' . $row['category'];
        $aK = $aprRow['kind'] ?? ''; $aC = in_array($aK, ['edit', 'e_cash'], true); $aO = in_array($aK, ['edit', 'e_onl'], true);   // which part the super admin opened
        $cU = cash_role_on() && is_unlocked($sid, $row['entry_date'], 'cash'); $oU = cash_role_on() && is_unlocked($sid, $row['entry_date'], $ck);
        [$counts, $coin, $fmt] = dc_read_cash();
        $online = trim((string)($_POST['online'] ?? '')) === '' ? '0' : trim((string)$_POST['online']);
        if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $online)) $fmt = false;
        if (!dcn_ready()) flash(t('dcn.sql_needed'), 'error');
        elseif (!$apr && !$cU && !$oU) flash(t('mc.err_locked'), 'error');
        elseif (!$fmt) flash(t('uc.err_amount'), 'error');
        else {
            if (!$aC && !$cU) { foreach (UC_NOTES as $n) $counts[$n] = (int)$row['n' . $n]; $coin = (string)$row['coin']; }
            if (!$aO && !$oU) $online = (string)$row['online_amount'];
            $cash = dc_cash_sum($counts, $coin);
            if ($cash + (float)$online <= 0) flash(t('uc.err_zero'), 'error');
            else {
                $pdo->prepare('UPDATE direct_collections SET n500=?, n200=?, n100=?, n50=?, n20=?, n10=?, coin=?, cash_amount=?, online_amount=? WHERE id = ?')
                    ->execute([$counts[500], $counts[200], $counts[100], $counts[50], $counts[20], $counts[10], number_format((float)$coin, 2, '.', ''), number_format($cash, 2, '.', ''), number_format((float)$online, 2, '.', ''), (int)$row['id']]);
                unlock_consume($sid, $row['entry_date'], array_values(array_filter([$cU ? 'cash' : null, $oU ? $ck : null])));   // one correction per Edit
                if ($apr) $pdo->prepare("UPDATE direct_edit_requests SET status = 'done' WHERE id = ?")->execute([(int)$apr]);   // the entry is locked again
                flash(t('dc.edited'));
            }
        }
        redirect($self);
    }
    $nonce = (string)($_POST['nonce'] ?? ''); $ok = in_array($nonce, $_SESSION['dc_nonce'] ?? [], true);   // pressing the button twice never saves twice
    $_SESSION['dc_nonce'] = array_values(array_diff($_SESSION['dc_nonce'] ?? [], [$nonce]));
    $mode = (string)($_POST['mode'] ?? 'cash'); $cat = (string)($_POST['dc_cat'] ?? '');
    [$counts, $coin, $fmt] = dc_read_cash();
    $online = trim((string)($_POST['online'] ?? '')) === '' ? '0' : trim((string)$_POST['online']);
    if ($mode === 'online') { foreach ($counts as $n => $k) $counts[$n] = 0; $coin = '0'; } else $online = '0';   // one entry = cash (notes) OR online (amount)
    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $online)) $fmt = false;
    $cash = dc_cash_sum($counts, $coin);
    if (!dcn_ready()) flash(t('dcn.sql_needed'), 'error');
    elseif (!$cats || !in_array($cat, $cats, true)) flash(t('dc.err_cat'), 'error');
    elseif (!$fmt) flash(t('uc.err_amount'), 'error');
    elseif ($cash + (float)$online <= 0) flash(t('uc.err_zero'), 'error');
    elseif (direct_single_block($pdo, $sid, $cat, $date, $cash, (float)$online, $msg)) flash($msg, 'error');   // Multi collection rule + gap
    elseif (!$ok) flash(t('uc.err_dup'), 'error');
    else {
        $pdo->prepare('INSERT INTO direct_collections (stall_id, category, entry_date, cash_amount, online_amount, n500, n200, n100, n50, n20, n10, coin, submitted_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$sid, $cat, $date, number_format($cash, 2, '.', ''), number_format((float)$online, 2, '.', ''), $counts[500], $counts[200], $counts[100], $counts[50], $counts[20], $counts[10], number_format((float)$coin, 2, '.', ''), (int)$me['id']]);
        flash(t('dc.saved', ['amt' => money($cash + (float)$online), 'cat' => cgrp_name($sid, $cat)]));
    }
    redirect($self);
}

/** the direct collection panel of the User Cash page: entry form + report of a period. $q = hidden fields to keep (stall, user, date) */
function direct_panel(array $me, int $sid, array $cats, string $date, string $today, array $q): void {
    if (!$cats) return;
    $pdo = db(); $valid = fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d) && strtotime($d) !== false && date('Y-m-d', strtotime($d)) === $d && $d <= $today;
    $from = $valid($_GET['dc_from'] ?? '') ? $_GET['dc_from'] : $today; $to = $valid($_GET['dc_to'] ?? '') ? $_GET['dc_to'] : $today; if ($to < $from) $to = $from;
    $keys = cgrp_collapse($sid, $cats);   // a mixed group (Stalls page switch) is ONE entry: its first category is its key
    $cat = (string)($_GET['dc_cat'] ?? ''); if (!in_array($cat, $keys, true)) $cat = $keys[0];
    $nonce = bin2hex(random_bytes(8)); $_SESSION['dc_nonce'] = array_slice(array_merge($_SESSION['dc_nonce'] ?? [], [$nonce]), -20);
    $in = implode(',', array_map(fn($c) => $pdo->quote($c), $cats));
    $st = $pdo->prepare("SELECT * FROM direct_collections WHERE stall_id = ? AND category IN ($in) AND entry_date BETWEEN ? AND ? ORDER BY entry_date DESC, id DESC"); $st->execute([$sid, $from, $to]); $rows = $st->fetchAll();
    $lq = $pdo->prepare('SELECT MAX(id) FROM direct_collections WHERE stall_id = ? AND category IN (' . implode(',', array_map(fn($c) => $pdo->quote($c), $cats ?: ['-'])) . ')'); $lq->execute([$sid]); $lastId9 = (int)$lq->fetchColumn();
    $reqKind = []; $req = [];   // latest edit request of every entry
    if (dcr_ready() && $rows) { $rq = $pdo->query('SELECT direct_id, status, kind FROM direct_edit_requests WHERE direct_id IN (' . implode(',', array_map('intval', array_column($rows, 'id'))) . ') ORDER BY id'); foreach ($rq->fetchAll() as $x) { $req[(int)$x['direct_id']] = $x['status']; $reqKind[(int)$x['direct_id']] = $x['kind'] ?? 'edit'; } }
    $edRows = [];   // entries that can be edited now: an accepted request (cash + online) or the cash person's Edit (cash and / or online of that day)
    foreach ($rows as $r) {
        $rk = $reqKind[(int)$r['id']] ?? 'edit'; $apr = ($req[(int)$r['id']] ?? '') === 'approved' && in_array($rk, ['edit', 'e_cash', 'e_onl'], true);
        $aC = $apr && in_array($rk, ['edit', 'e_cash'], true); $aO = $apr && in_array($rk, ['edit', 'e_onl'], true);
        $cU = cash_role_on() && is_unlocked($sid, $r['entry_date'], 'cash'); $oU = cash_role_on() && is_unlocked($sid, $r['entry_date'], 'online:' . $r['category']);
        if ($apr || $cU || $oU) $edRows[] = ['r' => $r, 'cash' => $aC || $cU, 'online' => $aO || $oU, 'apr' => $apr];
    }
    $tot = []; foreach ($rows as $r) { $t =& $tot[cgrp_key($sid, (string)$r['category'])]; $t['cash'] = ($t['cash'] ?? 0) + (float)$r['cash_amount']; $t['online'] = ($t['online'] ?? 0) + (float)$r['online_amount']; $t['n'] = ($t['n'] ?? 0) + 1; unset($t); }
    $st = $pdo->prepare("SELECT category, SUM(total) s FROM cash_entries WHERE stall_id = ? AND category IN ($in) AND entry_date BETWEEN ? AND ? GROUP BY category"); $st->execute([$sid, $from, $to]);
    $cp = []; foreach ($st->fetchAll() as $r) { $kk = cgrp_key($sid, (string)$r['category']); $cp[$kk] = ($cp[$kk] ?? 0) + (float)$r['s']; }
    $hid = ''; foreach ($q as $k => $v) $hid .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">'; ?>
<section class="card" id="direct">
  <h2><?= e(t('nav.direct')) ?> <span class="muted small">· <?= e(fmt_date(strtotime($date))) ?></span></h2>
  <form method="get" class="filters">
    <?php foreach ($q as $k => $v): if ($k === 'date') continue; ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach; ?>
    <label class="field"><span><?= e(t('dc.entry_date')) ?></span><input type="date" name="date" max="<?= e($today) ?>" value="<?= e($date) ?>" onchange="this.form.submit()"></label>
  </form>
  <p class="muted small"><?= e(t('dc.note')) ?></p>
  <form method="post" id="dcForm" autocomplete="off">
    <?= csrf_field() ?><input type="hidden" name="dc" value="add"><input type="hidden" name="nonce" value="<?= e($nonce) ?>"><input type="hidden" name="date" value="<?= e($date) ?>">
    <label class="field"><span><?= e(t('cat.category')) ?></span><select name="dc_cat"><?php foreach ($keys as $c): ?><option value="<?= e($c) ?>" <?= $c === $cat ? 'selected' : '' ?>><?= e(cat_icon($c) . ' ' . cgrp_name($sid, $c)) ?></option><?php endforeach; ?></select></label>
    <?php if (!dcn_ready()): ?><p class="alert alert-error"><?= e(t('dcn.sql_needed')) ?></p><?php else: ?>
    <div class="uc-mode" role="radiogroup">
      <label class="pay-opt"><input type="radio" name="mode" value="cash" checked><span><?= e(t('pay.cash')) ?></span></label>
      <label class="pay-opt"><input type="radio" name="mode" value="online"><span><?= e(t('pay.online')) ?></span></label>
    </div>
    <table class="ntable">
      <thead><tr><th><?= e(t('cash.note')) ?></th><th class="num"><?= e(t('cash.count')) ?></th><th class="num"><?= e(t('th.amount')) ?></th></tr></thead>
      <tbody>
      <?php foreach (UC_NOTES as $note): ?>
        <tr class="m-cash"><td><b><?= $note ?></b> <span class="muted">×</span></td>
          <td class="num"><input class="note-in" type="number" name="n<?= $note ?>" data-note="<?= $note ?>" min="0" max="9999999" step="1" inputmode="numeric" placeholder="0"></td>
          <td class="num"><span data-line="<?= $note ?>"><?= e(money(0)) ?></span></td></tr>
      <?php endforeach; ?>
        <tr class="m-cash"><td><b><?= e(t('uc.coin')) ?></b></td><td class="num"><input class="note-in" type="number" name="coin" id="dcCoin" min="0" max="999999999" step="0.01" inputmode="decimal" placeholder="0"></td><td class="num"><span id="dcCoinAmt"><?= e(money(0)) ?></span></td></tr>
        <tr class="grand-row m-cash"><td colspan="2"><b><?= e(t('uc.cash_total')) ?></b></td><td class="num"><b id="dcCash"><?= e(money(0)) ?></b></td></tr>
        <tr class="m-online" hidden><td><b><?= e(t('uc.online')) ?></b></td><td class="num"><input class="note-in" type="number" name="online" id="dcOnline" min="0" max="999999999" step="0.01" inputmode="decimal" placeholder="0"></td><td class="num"><span id="dcOnlineAmt"><?= e(money(0)) ?></span></td></tr>
      </tbody>
      <tfoot><tr class="grand-row"><td colspan="2"><b><?= e(t('uc.grand_total')) ?></b></td><td class="num"><b id="dcGrand"><?= e(money(0)) ?></b></td></tr></tfoot>
    </table>
    <div class="so-actions"><button class="btn btn-primary btn-lg" id="dcBtn"><?= e(t('dc.save')) ?></button></div>
    <?php endif; ?>
  </form>
  <h3 style="margin-top:1rem"><?= e(t('dc.report')) ?></h3>
  <form method="get" class="filters"><?= $hid ?>
    <label class="field"><span><?= e(t('rep.from')) ?></span><input type="date" name="dc_from" max="<?= e($today) ?>" value="<?= e($from) ?>"></label>
    <label class="field"><span><?= e(t('rep.to')) ?></span><input type="date" name="dc_to" max="<?= e($today) ?>" value="<?= e($to) ?>"></label>
    <div class="field-actions"><button class="btn btn-primary"><?= e(t('common.apply')) ?></button></div>
  </form>
  <table class="rtable">
    <thead><tr><th><?= e(t('cat.category')) ?></th><th class="num"><?= e(t('uc.times')) ?></th><th class="num"><?= e(t('dc.cash_direct')) ?></th><?php if (cash_role_on()): ?><th class="num"><?= e(t('dc.cash_person')) ?></th><th><?= e(t('uc.difference')) ?></th><?php endif; ?><th class="num"><?= e(t('dc.online_direct')) ?></th></tr></thead>
    <tbody>
    <?php $T = ['c' => 0, 'p' => 0, 'o' => 0]; foreach ($keys as $c): $a = $tot[$c] ?? ['cash' => 0, 'online' => 0, 'n' => 0]; $p = $cp[$c] ?? 0; $T['c'] += $a['cash']; $T['p'] += $p; $T['o'] += $a['online']; ?>
      <tr><td data-label="<?= e(t('cat.category')) ?>"><b><?= e(cat_icon($c) . ' ' . cgrp_name($sid, $c)) ?></b></td><td data-label="<?= e(t('uc.times')) ?>" class="num"><?= (int)$a['n'] ?></td>
        <td data-label="<?= e(t('dc.cash_direct')) ?>" class="num"><?= e(money($a['cash'])) ?></td><?php if (cash_role_on()): ?><td data-label="<?= e(t('dc.cash_person')) ?>" class="num"><?= e(money($p)) ?></td>
        <td data-label="<?= e(t('uc.difference')) ?>"><?= uc_diff_badge($a['cash'] - $p) ?></td><?php endif; ?><td data-label="<?= e(t('dc.online_direct')) ?>" class="num"><?= e(money($a['online'])) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr class="grand-row"><td colspan="2"><b><?= e(t('common.total')) ?></b></td><td class="num"><b><?= e(money($T['c'])) ?></b></td><?php if (cash_role_on()): ?><td class="num"><b><?= e(money($T['p'])) ?></b></td><td><?= uc_diff_badge($T['c'] - $T['p']) ?></td><?php endif; ?><td class="num"><b><?= e(money($T['o'])) ?></b></td></tr></tfoot>
  </table>
  <?php if (cash_role_on()): ?><p class="muted small"><?= e(t('dc.diff_note')) ?></p><?php endif; ?>
  <?php if (!$rows): ?><p class="empty"><?= e(t('dc.none')) ?></p><?php else: ?>
  <table class="rtable" style="margin-top:1rem">
    <thead><tr><th>#</th><th><?= e(t('th.date')) ?></th><th><?= e(t('cash.online_added_at')) ?></th><th><?= e(t('cat.category')) ?></th><th class="num"><?= e(t('pay.cash')) ?></th><th class="num"><?= e(t('pay.online')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $k => $r): ?>
      <tr><td data-label="#"><?= count($rows) - $k ?></td><td data-label="<?= e(t('th.date')) ?>"><?= e(fmt_date(strtotime($r['entry_date']))) ?></td><td data-label="<?= e(t('cash.online_added_at')) ?>"><?= e(date('h:i A', strtotime($r['submitted_at']))) ?></td>
        <td data-label="<?= e(t('cat.category')) ?>"><?= e(cat_icon($r['category']) . ' ' . cgrp_name($sid, (string)$r['category'])) ?></td>
        <td data-label="<?= e(t('pay.cash')) ?>" class="num"><?= (float)$r['cash_amount'] > 0 ? e(money($r['cash_amount'])) : '<span class="muted">—</span>' ?></td>
        <td data-label="<?= e(t('pay.online')) ?>" class="num"><?= (float)$r['online_amount'] > 0 ? e(money($r['online_amount'])) : '<span class="muted">—</span>' ?></td>
        <td class="actions"><?php $st9 = $req[(int)$r['id']] ?? '';
          if ($st9 === 'pending'): ?><span class="badge b-amber">⏳ <?= e(t('dc.req_wait')) ?></span>
          <?php elseif ($st9 === 'approved' && ($reqKind[(int)$r['id']] ?? 'edit') === 'delete'): ?><span class="badge b-green">🔓 <?= e(t('dcr.open_del')) ?></span>
          <form method="post" class="inline" onsubmit="return confirm('<?= e(t('dc.confirm_del')) ?>')"><?= csrf_field() ?><input type="hidden" name="dc" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="date" value="<?= e($date) ?>"><button class="btn btn-danger btn-sm">🗑 <?= e(t('dc.delete')) ?></button></form>
          <?php elseif ($st9 === 'approved'): ?><span class="badge b-green">🔓 <?= e(t('dc.req_open')) ?></span>
          <?php elseif ((int)$r['id'] !== $lastId9): ?>
          <?php else: if ($st9 === 'rejected'): ?><span class="badge b-red"><?= e(t('dc.req_rej')) ?></span> <?php endif; ?>
          <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="dc" value="request"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="date" value="<?= e($date) ?>"><button class="btn btn-outline btn-sm">📨 <?= e(t('dc.req_send')) ?></button></form>
          <?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
  <?php if ($edRows): ?>
  <h3 style="margin-top:1rem"><?= e(t('mc.edit_title')) ?></h3>
  <p class="muted small"><?= e(t('mc.edit_once')) ?></p>
  <?php foreach ($edRows as $x): $r = $x['r']; ?>
  <form method="post" class="form-row edit-row" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="dc" value="edit"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="date" value="<?= e($date) ?>">
    <b><?= e(fmt_date(strtotime($r['entry_date']))) ?> <small class="muted"><?= e(date('h:i A', strtotime($r['submitted_at']))) ?></small> · <?= e(cat_icon($r['category']) . ' ' . cgrp_name($sid, (string)$r['category'])) ?></b>
    <?php if ($x['cash']): foreach (UC_NOTES as $n): ?><label class="field"><span><?= $n ?></span><input type="number" name="n<?= $n ?>" min="0" step="1" value="<?= (int)($r['n' . $n] ?? 0) ?>"></label><?php endforeach; ?>
    <label class="field"><span><?= e(t('uc.coin')) ?></span><input type="number" name="coin" min="0" step="0.01" value="<?= e($r['coin'] ?? 0) ?>"></label><?php endif; ?>
    <?php if ($x['online']): ?><label class="field"><span><?= e(t('uc.online')) ?></span><input type="number" name="online" min="0" step="0.01" value="<?= e($r['online_amount']) ?>"></label><?php endif; ?>
    <div class="field-actions"><button class="btn btn-primary btn-sm"><?= e(t('common.save')) ?></button></div>
  </form>
  <?php endforeach; endif; ?>
</section>
<?php }

/** Stall report for the categories that are OFF (direct collection): NO items, only the totals. Per stall and category: what the stall admin collected directly,
 *  and (Cash Collection ON) what the cash person recorded for the same stall + category, with the difference. $cat '' = every OFF category. Returns the rows. */
function direct_summary(PDO $pdo, array $stallIds, string $from, string $to, string $cat = ''): array {
    $stallIds = array_values(array_unique(array_map('intval', $stallIds))); if (!$stallIds) return [];
    $cats = $cat !== '' ? [$cat] : cat_all(); if (!$cats) return [];   // which stall has which category OFF is checked per row below
    $cin = implode(',', array_map(fn($c) => $pdo->quote($c), $cats)); $sin = implode(',', $stallIds);
    $rows = [];
    $names = $pdo->query("SELECT id, name FROM stalls WHERE id IN ($sin)")->fetchAll(PDO::FETCH_KEY_PAIR);
    $touch = function (int $s, string $c) use (&$rows, $names) { $c = cgrp_key($s, $c); $k = $s . '|' . $c; /* a mixed group (Stalls page switch) is one row */ if (!isset($rows[$k])) $rows[$k] = ['stall' => $names[$s] ?? ('#' . $s), 'sid' => $s, 'cat' => $c, 'dc' => 0.0, 'do' => 0.0, 'rc' => 0.0, 'ro' => 0.0, 'n' => 0]; return $k; };
    if (direct_ready()) {
        $q = $pdo->prepare("SELECT stall_id, category, COUNT(*) n, SUM(cash_amount) c, SUM(online_amount) o FROM direct_collections WHERE entry_date BETWEEN ? AND ? AND stall_id IN ($sin) AND category IN ($cin) GROUP BY stall_id, category"); $q->execute([$from, $to]);
        foreach ($q->fetchAll() as $r) { $k = $touch((int)$r['stall_id'], $r['category']); $rows[$k]['dc'] += (float)$r['c']; $rows[$k]['do'] += (float)$r['o']; $rows[$k]['n'] += (int)$r['n']; }
    }
    if (cash_role_on()) {
        $q = $pdo->prepare("SELECT stall_id, category, SUM(total) s FROM cash_entries WHERE entry_date BETWEEN ? AND ? AND stall_id IN ($sin) AND category IN ($cin) GROUP BY stall_id, category"); $q->execute([$from, $to]);
        foreach ($q->fetchAll() as $r) { $k = $touch((int)$r['stall_id'], $r['category']); $rows[$k]['rc'] += (float)$r['s']; }
        if (online_cat_ready()) {
            $q = $pdo->prepare("SELECT stall_id, category, SUM(amount) s FROM online_collections WHERE entry_date BETWEEN ? AND ? AND stall_id IN ($sin) AND category IN ($cin) GROUP BY stall_id, category"); $q->execute([$from, $to]);
            foreach ($q->fetchAll() as $r) { $k = $touch((int)$r['stall_id'], $r['category']); $rows[$k]['ro'] += (float)$r['s']; }
        }
    }
    $rows = array_filter($rows, fn($r) => !stall_cat_cash_on((int)$r['sid'], $r['cat']) || $r['n'] > 0 || $r['dc'] > 0 || $r['do'] > 0);   // only the stalls where the category is OFF (or has direct entries)
    ksort($rows);
    return array_values($rows);
}
function render_direct_summary(array $rows, string $period): void {
    $cr = cash_role_on(); $T = ['dc' => 0, 'do' => 0, 'rc' => 0, 'ro' => 0]; ?>
<section class="card">
  <h2><?= e(t('nav.direct')) ?> <span class="muted small">· <?= e($period) ?></span></h2>
  <?php if (!$rows): ?><p class="empty"><?= e(t('dc.none')) ?></p><?php else: ?>
  <div class="st-wrap"><table class="rtable">
    <thead><tr><th><?= e(t('common.stall')) ?></th><th><?= e(t('cat.category')) ?></th><th class="num"><?= e(t('uc.times')) ?></th><th class="num"><?= e(t('dc.cash_direct')) ?></th><th class="num"><?= e(t('dc.online_direct')) ?></th><th class="num"><?= e(t('common.total')) ?></th>
      <?php if ($cr): ?><th class="num"><?= e(t('dcs.rep_cash')) ?></th><th class="num"><?= e(t('dcs.rep_online')) ?></th><th><?= e(t('uc.difference')) ?></th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): foreach (['dc', 'do', 'rc', 'ro'] as $k) $T[$k] += $r[$k]; ?>
      <tr><td data-label="<?= e(t('common.stall')) ?>"><b><?= e($r['stall']) ?></b></td><td data-label="<?= e(t('cat.category')) ?>"><?= e(cat_icon($r['cat']) . ' ' . cgrp_name((int)$r['sid'], (string)$r['cat'])) ?></td><td data-label="<?= e(t('uc.times')) ?>" class="num"><?= (int)$r['n'] ?></td>
        <td data-label="<?= e(t('dc.cash_direct')) ?>" class="num"><?= e(money($r['dc'])) ?></td><td data-label="<?= e(t('dc.online_direct')) ?>" class="num"><?= e(money($r['do'])) ?></td><td data-label="<?= e(t('common.total')) ?>" class="num"><b><?= e(money($r['dc'] + $r['do'])) ?></b></td>
        <?php if ($cr): ?><td data-label="<?= e(t('dcs.rep_cash')) ?>" class="num"><?= e(money($r['rc'])) ?></td><td data-label="<?= e(t('dcs.rep_online')) ?>" class="num"><?= e(money($r['ro'])) ?></td><td data-label="<?= e(t('uc.difference')) ?>"><?= uc_diff_badge($r['rc'] + $r['ro'] - $r['dc'] - $r['do']) ?></td><?php endif; ?></tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr class="grand-row"><td colspan="3"><b><?= e(t('tally.grand')) ?></b></td><td class="num"><b><?= e(money($T['dc'])) ?></b></td><td class="num"><b><?= e(money($T['do'])) ?></b></td><td class="num"><b><?= e(money($T['dc'] + $T['do'])) ?></b></td>
      <?php if ($cr): ?><td class="num"><b><?= e(money($T['rc'])) ?></b></td><td class="num"><b><?= e(money($T['ro'])) ?></b></td><td><?= uc_diff_badge($T['rc'] + $T['ro'] - $T['dc'] - $T['do']) ?></td><?php endif; ?></tr></tfoot>
  </table></div>
  <?php if ($cr): ?><p class="muted small"><?= e(t('dcs.note')) ?></p><?php endif; ?>
  <?php endif; ?>
</section>
<?php }
