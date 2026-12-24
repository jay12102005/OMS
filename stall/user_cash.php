<?php
// Stall admin: collect cash (notes + coins) and/or online money from an order taker, as many times as needed. Report of the selected user at the bottom.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/cash.php';
require_once __DIR__ . '/../includes/user_collect.php';
require_once __DIR__ . '/../includes/refund.php';
require_once __DIR__ . '/../includes/direct.php';
require_once __DIR__ . '/../includes/collect_rules.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['stall_admin', 'super_admin']);
$stall = stall_ctx($me, true);
$sid = (int)$stall['id'];
$pdo = db();
$today = business_date();
$valid = fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d) && strtotime($d) !== false && date('Y-m-d', strtotime($d)) === $d && $d <= $today;
$date = $valid($_GET['date'] ?? $_POST['date'] ?? '') ? ($_GET['date'] ?? $_POST['date']) : $today;

$dcats = direct_ready() ? direct_cats($sid) : [];     // categories that are OFF but ticked for this stall: collected directly, without users
$dOnly = direct_only($sid);                           // all of them OFF: this page is only the direct collection
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['dc'])) direct_handle($me, $sid, $dcats, $date, 'stall/user_cash.php?' . http_build_query(array_filter(['stall' => $me['role'] === 'super_admin' ? $sid : '', 'date' => $date !== $today ? $date : ''])) . '#direct');
// only the users of a category that is ON can give money (Settings > Categories); listed category by category
$users = $pdo->prepare("SELECT id, name, username, category, pay_perm, is_active FROM users WHERE role = 'user' AND stall_id = ?" . cat_pick_sql('category', '', $sid) . " ORDER BY FIELD(category, '" . implode("','", cat_all()) . "'), id"); $users->execute([$sid]);
$users = $users->fetchAll();
foreach ($users as &$u0) $u0['category'] = cgrp_key($sid, (string)$u0['category']); unset($u0);   // Scan & Delivery categories of this stall are ONE group: its cashiers are listed together
$co_ = array_flip(cat_all()); usort($users, fn($a, $b) => [$co_[$a['category']] ?? 99, (int)$a['id']] <=> [$co_[$b['category']] ?? 99, (int)$b['id']]);
$byId = array_column($users, null, 'id');
$uid = (int)($_GET['user'] ?? $_POST['user'] ?? 0);
if (!isset($byId[$uid])) $uid = 0;
$self = 'stall/user_cash.php?' . http_build_query(array_filter(['stall' => $me['role'] === 'super_admin' ? $sid : '', 'user' => $uid ?: '', 'date' => $date !== $today ? $date : '']));

/** Which entry of the day a correction may touch (Cash Collection ON): the online money is ONE entry (the one that has it, else the latest);
 *  the cash correction goes to an entry that has cash (else the latest). Returns ['cash' => [ids], 'online' => id]. */
function uc_edit_targets(array $rows): array {
    $cash = []; $on = 0; $last = $rows ? (int)end($rows)['id'] : 0;
    foreach ($rows as $r) { if ((float)$r['cash_total'] > 0) $cash[] = (int)$r['id']; if (!$on && (float)$r['online_amount'] > 0) $on = (int)$r['id']; }
    return ['cash' => $cash ?: [$last], 'online' => $on ?: $last];
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (isset($_POST['edit_row'])) {   // one correction of an entry, only after the cash person pressed Edit (cash and / or online of that day)
        $q = $pdo->prepare('SELECT * FROM user_collections WHERE id = ? AND stall_id = ?'); $q->execute([(int)$_POST['edit_row'], $sid]); $row = $q->fetch();
        if (!$row) flash(t('err.access_denied'), 'error');
        else {
            $d0 = $row['entry_date']; $uc0 = $pdo->prepare('SELECT category FROM users WHERE id = ?'); $uc0->execute([(int)$row['user_id']]); $ok0 = 'online:' . cgrp_key($sid, (string)$uc0->fetchColumn());   // online money is edited per category of the user
            $cU = is_unlocked($sid, $d0, 'cash'); $oU = is_unlocked($sid, $d0, $ok0);
            if (cash_role_on()) {   // only the entry that the permission is about can be corrected
                $all0 = $pdo->prepare('SELECT * FROM user_collections WHERE stall_id = ? AND user_id = ? AND entry_date = ? ORDER BY id'); $all0->execute([$sid, (int)$row['user_id'], $d0]);
                $tg = uc_edit_targets($all0->fetchAll());
                $cU = $cU && in_array((int)$row['id'], $tg['cash'], true); $oU = $oU && (int)$row['id'] === $tg['online'];
            }
            $counts = []; $fmtOk = true;
            foreach (UC_NOTES as $n) { $v = trim((string)($_POST['n' . $n] ?? '')); if ($v === '') $v = '0'; if (!preg_match('/^\d{1,7}$/', $v)) $fmtOk = false; $counts[$n] = (int)$v; }
            $coin = trim((string)($_POST['coin'] ?? '')) === '' ? '0' : trim((string)$_POST['coin']); $online = trim((string)($_POST['online'] ?? '')) === '' ? '0' : trim((string)$_POST['online']);
            if (!$cU && !$oU) flash(t('mc.err_locked'), 'error');
            elseif (!$fmtOk || !preg_match('/^\d{1,9}(\.\d{1,2})?$/', $coin) || !preg_match('/^\d{1,9}(\.\d{1,2})?$/', $online)) flash(t('uc.err_amount'), 'error');
            else {
                if (!$cU) { foreach (UC_NOTES as $n) $counts[$n] = (int)$row['n' . $n]; $coin = (string)$row['coin']; }
                if (!$oU) $online = (string)$row['online_amount'];
                $cash = (float)$coin; foreach ($counts as $n => $c) $cash += $n * $c;
                if ($cash + (float)$online <= 0) flash(t('uc.err_zero'), 'error');
                else {
                    $pdo->prepare('UPDATE user_collections SET n500=?, n200=?, n100=?, n50=?, n20=?, n10=?, coin=?, cash_total=?, online_amount=? WHERE id = ?')
                        ->execute([$counts[500], $counts[200], $counts[100], $counts[50], $counts[20], $counts[10], number_format((float)$coin, 2, '.', ''), number_format($cash, 2, '.', ''), number_format((float)$online, 2, '.', ''), (int)$row['id']]);
                    unlock_consume($sid, $d0, array_values(array_filter([$cU ? 'cash' : null, $oU ? $ok0 : null])));   // one correction per Edit
                    flash(t('mc.edited'));
                }
            }
        }
        redirect($self);
    }
    // one-time form key: pressing the button twice (or a page refresh) can never save the same collection twice
    $nonce = (string)($_POST['nonce'] ?? '');
    $ok = in_array($nonce, $_SESSION['uc_nonce'] ?? [], true);
    $_SESSION['uc_nonce'] = array_values(array_diff($_SESSION['uc_nonce'] ?? [], [$nonce]));
    $counts = []; $fmtOk = true;
    foreach (UC_NOTES as $n) { $v = trim((string)($_POST['n' . $n] ?? '')); if ($v === '') $v = '0'; if (!preg_match('/^\d{1,7}$/', $v)) $fmtOk = false; $counts[$n] = (int)$v; }
    $money = fn($k) => trim((string)($_POST[$k] ?? '')) === '' ? '0' : trim((string)$_POST[$k]);
    $coin = $money('coin'); $online = $money('online');
    foreach ([$coin, $online] as $v) if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $v)) $fmtOk = false;
    if (!$uid) flash(t('uc.err_user'), 'error');
    elseif (!$fmtOk) flash(t('uc.err_amount'), 'error');
    else {
        $cash = 0; foreach ($counts as $n => $c) $cash += $n * $c; $cash += (float)$coin;
        $perm = (string)($byId[$uid]['pay_perm'] ?? 'both');   // a cash-only user can only give cash, an online-only user only online
        if (($perm === 'cash' && (float)$online > 0) || ($perm === 'online' && $cash > 0)) { flash(t('uc.err_perm', ['user' => $byId[$uid]['username']]), 'error'); redirect($self); }
        $one = $pdo->prepare('SELECT COALESCE(SUM(cash_total > 0),0) c, COALESCE(SUM(online_amount > 0),0) o FROM user_collections WHERE stall_id = ? AND user_id = ? AND entry_date = ?'); $one->execute([$sid, $uid, $date]); $one = $one->fetch();
        if ($cash > 0 && !multi_on('cash') && (int)$one['c'] > 0) flash(t('mc.err_single', ['mode' => t('pay.cash')]), 'error');
        elseif ((float)$online > 0 && !multi_on('online', (string)$byId[$uid]['category']) && (int)$one['o'] > 0) flash(t('mc.err_single', ['mode' => mode_label('online:' . $byId[$uid]['category'])]), 'error');
        elseif (!$ok) flash(t('uc.err_dup'), 'error');
        elseif (($w = multi_gap_wait('SELECT TIMESTAMPDIFF(SECOND, MAX(collected_at), NOW()) FROM user_collections WHERE stall_id = ? AND user_id = ? AND entry_date = ?', [$sid, $uid, $date])) > 0) flash(multi_gap_msg($w), 'error');
        elseif ($cash + (float)$online <= 0) flash(t('uc.err_zero'), 'error');
        else {
            $pdo->prepare('INSERT INTO user_collections (stall_id, user_id, entry_date, n500, n200, n100, n50, n20, n10, coin, cash_total, online_amount, collected_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$sid, $uid, $date, $counts[500], $counts[200], $counts[100], $counts[50], $counts[20], $counts[10], number_format((float)$coin, 2, '.', ''), number_format($cash, 2, '.', ''), number_format((float)$online, 2, '.', ''), $me['id']]);
            flash(t('uc.saved', ['amt' => money($cash + (float)$online), 'user' => $byId[$uid]['username']]));
        }
    }
    redirect($self);
}
$nonce = bin2hex(random_bytes(8));
$_SESSION['uc_nonce'] = array_slice(array_merge($_SESSION['uc_nonce'] ?? [], [$nonce]), -20);

// ---- summary of ALL users of this stall for the date: orders taken vs money collected ----
$coll = uc_collected($pdo, $sid, $date, $date); $ord = uc_orders($pdo, $sid, $date, $date);
$sum = ['oc' => 0.0, 'oo' => 0.0, 'cc' => 0.0, 'co' => 0.0];
foreach ($users as $u) { $i = (int)$u['id']; $sum['oc'] += $ord[$i]['cash'] ?? 0; $sum['oo'] += $ord[$i]['online'] ?? 0; $sum['cc'] += $coll[$i]['cash'] ?? 0; $sum['co'] += $coll[$i]['online'] ?? 0; }

// self orders of the stall admin (Settings > Other setting): the money is with him already = collected
$admRef = []; foreach (admin_refunds($pdo, $date, $date, [$sid], cat_pick_sql('o.category', '', $sid)) as $r) $admRef[(int)$r['user_id']] = ($admRef[(int)$r['user_id']] ?? 0) - (float)$r['s'];   // suspected coupons the stall admin refunded: already taken out of "collected"
$selfRows = []; foreach (self_sales($pdo, $date, $date, [$sid], cat_pick_sql('o.category', '', $sid)) as $r) $selfRows[(int)$r['user_id']][$r['pm']] = ($selfRows[(int)$r['user_id']][$r['pm']] ?? 0) + (float)$r['s'];
foreach ($selfRows as $r) { $sum['oc'] += $r['cash'] ?? 0; $sum['cc'] += $r['cash'] ?? 0; $sum['oo'] += $r['online'] ?? 0; $sum['co'] += $r['online'] ?? 0; }

// ---- selected user: every collection of the date ----
$rows = [];
if ($uid) { $q = $pdo->prepare('SELECT * FROM user_collections WHERE stall_id = ? AND user_id = ? AND entry_date = ? ORDER BY id'); $q->execute([$sid, $uid, $date]); $rows = $q->fetchAll(); }
$sel = $uid ? $byId[$uid] : null;
$refRows = $uid ? refunds_list($pdo, [$sid], $date, $date, $uid) : []; $refAmt = array_sum(array_map(fn($r) => (float)$r['amount'], $refRows));
$my = $uid ? ['oc' => $ord[$uid]['cash'] ?? 0, 'oo' => $ord[$uid]['online'] ?? 0, 'cc' => $coll[$uid]['cash'] ?? 0, 'co' => $coll[$uid]['online'] ?? 0] : null;

render_header(t('nav.user_cash'), 'usercash');
render_stall_bar($me, $stall, 'usercash');
?>
<h1 class="page-title"><?= e(t('nav.user_cash')) ?></h1>

<?php if (!$dOnly): ?>
<form method="get" class="card filters">
  <?php if ($me['role'] === 'super_admin'): ?><input type="hidden" name="stall" value="<?= $sid ?>"><?php endif; ?>
  <label class="field grow"><span><?= e(t('uc.pick_user')) ?></span>
    <select name="user" onchange="this.form.submit()">
      <option value="">— <?= e(t('uc.pick_user')) ?> —</option>
      <?php $lastC = null; foreach ($users as $u): if ($u['category'] !== $lastC) { if ($lastC !== null) echo '</optgroup>'; echo '<optgroup label="' . e(cgrp_name($sid, $u['category'], true)) . '">'; $lastC = $u['category']; } ?><option value="<?= (int)$u['id'] ?>" <?= $uid === (int)$u['id'] ? 'selected' : '' ?>><?= e($u['username']) ?> · <?= e($u['name']) ?><?= $u['is_active'] ? '' : ' (' . e(t('users.disabled')) . ')' ?></option><?php endforeach; if ($lastC !== null) echo '</optgroup>'; ?>
    </select></label>
  <label class="field"><span><?= e(t('th.date')) ?></span><input type="date" name="date" max="<?= e($today) ?>" value="<?= e($date) ?>" onchange="this.form.submit()"></label>
  <noscript><div class="field-actions"><button class="btn btn-primary"><?= e(t('common.apply')) ?></button></div></noscript>
</form>

<?php if ($sel): ?>
<section class="card notes-card tblkeep">
  <h2><?= e($sel['username']) ?> · <?= e($sel['name']) ?> <span class="muted small">· <?= e(fmt_date(strtotime($date))) ?></span></h2>
  <p class="muted small"><?= e(t('uc.note')) ?></p>
  <form method="post" id="ucForm" autocomplete="off">
    <?= csrf_field() ?><input type="hidden" name="user" value="<?= $uid ?>"><input type="hidden" name="date" value="<?= e($date) ?>"><input type="hidden" name="nonce" value="<?= e($nonce) ?>">
    <?php $perm = (string)$sel['pay_perm']; $modes = $perm === 'cash' ? ['cash'] : ($perm === 'online' ? ['online'] : ['cash', 'online']); ?>
    <div class="uc-mode" role="radiogroup">
      <?php foreach ($modes as $k => $md): ?>
      <label class="pay-opt"><input type="radio" name="mode" value="<?= $md ?>" <?= $k === 0 ? 'checked' : '' ?>><span><?= e(t('pay.' . $md)) ?></span></label>
      <?php endforeach; ?>
    </div>
    <table class="ntable">
      <thead><tr><th><?= e(t('cash.note')) ?></th><th class="num"><?= e(t('cash.count')) ?></th><th class="num"><?= e(t('th.amount')) ?></th></tr></thead>
      <tbody>
      <?php foreach (UC_NOTES as $note): ?>
        <tr class="m-cash"><td><b><?= $note ?></b> <span class="muted">×</span></td>
          <td class="num"><input class="note-in" type="number" name="n<?= $note ?>" data-note="<?= $note ?>" min="0" max="9999999" step="1" inputmode="numeric" placeholder="0"></td>
          <td class="num"><span data-line="<?= $note ?>"><?= e(money(0)) ?></span></td></tr>
      <?php endforeach; ?>
        <tr class="m-cash"><td><b><?= e(t('uc.coin')) ?></b></td><td class="num"><input class="note-in" type="number" name="coin" id="ucCoin" min="0" max="999999999" step="0.01" inputmode="decimal" placeholder="0"></td><td class="num"><span id="ucCoinAmt"><?= e(money(0)) ?></span></td></tr>
        <tr class="grand-row m-cash"><td colspan="2"><b><?= e(t('uc.cash_total')) ?></b></td><td class="num"><b id="ucCash"><?= e(money(0)) ?></b></td></tr>
        <tr class="m-online" hidden><td><b><?= e(t('uc.online')) ?></b></td><td class="num"><input class="note-in" type="number" name="online" id="ucOnline" min="0" max="999999999" step="0.01" inputmode="decimal" placeholder="0"></td><td class="num"><span id="ucOnlineAmt"><?= e(money(0)) ?></span></td></tr>
      </tbody>
      <tfoot><tr class="grand-row"><td colspan="2"><b><?= e(t('uc.grand_total')) ?></b></td><td class="num"><b id="ucGrand"><?= e(money(0)) ?></b></td></tr></tfoot>
    </table>
    <div class="so-actions"><button class="btn btn-primary btn-lg" id="ucBtn"><?= e(t('uc.submit')) ?></button></div>
  </form>
</section>

<?php $ocat = (string)$sel['category']; $eU = ['cash' => is_unlocked($sid, $date, 'cash'), 'online' => is_unlocked($sid, $date, 'online:' . $ocat)]; $tgt = ($rows && cash_role_on()) ? uc_edit_targets($rows) : null; ?>
<section class="card tblkeep">
  <?php if (cash_role_on()): ?><p class="muted small"><?= e(t('mc.rule_line', ['cash' => t(multi_on('cash') ? 'mc.many' : 'mc.once'), 'online' => t(multi_on('online', $ocat) ? 'mc.many' : 'mc.once')])) ?></p><?php endif; ?>
  <?php if (($eU['cash'] || $eU['online']) && $rows): ?>
  <?php if (!cash_role_on()): ?><details class="edit-free"><summary><b><?= e(t('mc.edit_title')) ?></b></summary><p class="muted small"><?= e(t('mc.edit_free')) ?></p>
  <?php else: ?>
  <h3><?= e(t('mc.edit_title')) ?> <span class="badge b-green">🔓 <?= e(implode(' + ', array_map(fn($m) => $m === 'online' ? mode_label('online:' . $ocat) : t('pay.' . $m), array_keys(array_filter($eU))))) ?></span></h3>
  <p class="muted small"><?= e(t('mc.edit_once')) ?></p><?php endif; ?>
  <?php foreach ($rows as $k => $r):
    $showC = $eU['cash'] && (!$tgt || in_array((int)$r['id'], $tgt['cash'], true)); $showO = $eU['online'] && (!$tgt || (int)$r['id'] === $tgt['online']);   // only the fields that were opened, only on the entry they are about
    if (!$showC && !$showO) continue; ?>
  <form method="post" class="form-row edit-row" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="edit_row" value="<?= (int)$r['id'] ?>"><input type="hidden" name="user" value="<?= $uid ?>"><input type="hidden" name="date" value="<?= e($date) ?>">
    <b>#<?= $k + 1 ?> <small class="muted"><?= e(date('h:i A', strtotime($r['collected_at']))) ?></small></b>
    <?php if ($showC): foreach (UC_NOTES as $n): ?><label class="field"><span><?= $n ?></span><input type="number" name="n<?= $n ?>" min="0" step="1" value="<?= (int)$r['n' . $n] ?>"></label><?php endforeach; ?>
    <label class="field"><span><?= e(t('uc.coin')) ?></span><input type="number" name="coin" min="0" step="0.01" value="<?= e($r['coin']) ?>"></label><?php endif; ?>
    <?php if ($showO): ?><label class="field"><span><?= e(t('uc.online')) ?></span><input type="number" name="online" min="0" step="0.01" value="<?= e($r['online_amount']) ?>"></label><?php endif; ?>
    <div class="field-actions"><button class="btn btn-primary btn-sm"><?= e(t('common.save')) ?></button></div>
  </form>
  <?php endforeach; ?>
  <?php if (!cash_role_on()): ?></details><?php endif; ?>
  <?php endif; ?>
</section>
<section class="card tblkeep">
  <h2><?= e(t('uc.report_title', ['user' => $sel['username']])) ?></h2>
  <div class="stats">
    <div class="stat stat-main"><span><?= e(t('uc.collected_total')) ?></span><b><?= e(money($my['cc'] + $my['co'])) ?></b></div>
    <div class="stat"><span><?= e(t('uc.cash_total')) ?></span><b><?= e(money($my['cc'])) ?></b></div>
    <div class="stat"><span><?= e(t('uc.online')) ?></span><b><?= e(money($my['co'])) ?></b></div>
    <div class="stat"><span><?= e(t('uc.times')) ?></span><b><?= count($rows) ?></b></div>
    <div class="stat"><span><?= e(t('uc.refunded')) ?></span><b><?= e(money($refAmt)) ?></b></div>
  </div>
  <?php if (!$rows): ?><p class="empty"><?= e(t('uc.none')) ?></p><?php else: ?>
  <div class="st-wrap"><table class="rtable uc-hist">
    <thead><tr><th>#</th><th><?= e(t('cash.online_added_at')) ?></th>
      <?php foreach (UC_NOTES as $n): ?><th class="num"><?= $n ?></th><?php endforeach; ?>
      <th class="num"><?= e(t('uc.coin')) ?></th><th class="num"><?= e(t('uc.cash_total')) ?></th><th class="num"><?= e(t('uc.online')) ?></th><th class="num"><?= e(t('uc.grand_total')) ?></th></tr></thead>
    <tbody>
    <?php $tn = array_fill_keys(UC_NOTES, 0); $tc = 0.0; foreach ($rows as $k => $r): foreach (UC_NOTES as $n) $tn[$n] += (int)$r['n' . $n]; $tc += (float)$r['coin']; ?>
      <tr><td data-label="#"><?= $k + 1 ?></td><td data-label="<?= e(t('cash.online_added_at')) ?>"><?= e(date('h:i A', strtotime($r['collected_at']))) ?></td>
        <?php foreach (UC_NOTES as $n): ?><td data-label="<?= $n ?>" class="num"><?= (int)$r['n' . $n] ?: '<span class="muted">—</span>' ?></td><?php endforeach; ?>
        <td data-label="<?= e(t('uc.coin')) ?>" class="num"><?= (float)$r['coin'] > 0 ? e(money($r['coin'])) : '<span class="muted">—</span>' ?></td>
        <td data-label="<?= e(t('uc.cash_total')) ?>" class="num"><?= e(money($r['cash_total'])) ?></td>
        <td data-label="<?= e(t('uc.online')) ?>" class="num"><?= (float)$r['online_amount'] > 0 ? e(money($r['online_amount'])) : '<span class="muted">—</span>' ?></td>
        <td data-label="<?= e(t('uc.grand_total')) ?>" class="num"><b><?= e(money((float)$r['cash_total'] + (float)$r['online_amount'])) ?></b></td></tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr class="grand-row"><td colspan="2"><b><?= e(t('common.total')) ?></b></td>
      <?php foreach (UC_NOTES as $n): ?><td class="num"><b><?= $tn[$n] ?></b></td><?php endforeach; ?>
      <td class="num"><b><?= e(money($tc)) ?></b></td><td class="num"><b><?= e(money($my['cc'] + ($admRef[$uid] ?? 0))) ?></b></td><td class="num"><b><?= e(money($my['co'])) ?></b></td><td class="num"><b><?= e(money($my['cc'] + $my['co'] + ($admRef[$uid] ?? 0))) ?></b></td></tr></tfoot>
  </table></div>
  <?php endif; ?>
  <table class="rtable" style="margin-top:1rem">
    <thead><tr><th></th><th class="num"><?= e(t('uc.orders_amt')) ?></th><th class="num"><?= e(t('uc.collected')) ?></th><th><?= e(t('uc.difference')) ?></th></tr></thead>
    <tbody>
      <tr><td data-label=""><b><?= e(t('pay.cash')) ?></b></td><td data-label="<?= e(t('uc.orders_amt')) ?>" class="num"><?= e(money($my['oc'])) ?></td><td data-label="<?= e(t('uc.collected')) ?>" class="num"><?= e(money($my['cc'])) ?></td><td data-label="<?= e(t('uc.difference')) ?>"><?= uc_diff_badge($my['cc'] - $my['oc']) ?></td></tr>
      <tr><td data-label=""><b><?= e(t('pay.online')) ?></b></td><td data-label="<?= e(t('uc.orders_amt')) ?>" class="num"><?= e(money($my['oo'])) ?></td><td data-label="<?= e(t('uc.collected')) ?>" class="num"><?= e(money($my['co'])) ?></td><td data-label="<?= e(t('uc.difference')) ?>"><?= uc_diff_badge($my['co'] - $my['oo']) ?></td></tr>
    </tbody>
    <tfoot><tr class="grand-row"><td><b><?= e(t('common.total')) ?></b></td><td class="num"><b><?= e(money($my['oc'] + $my['oo'])) ?></b></td><td class="num"><b><?= e(money($my['cc'] + $my['co'])) ?></b></td><td><?= uc_diff_badge($my['cc'] + $my['co'] - $my['oc'] - $my['oo']) ?></td></tr></tfoot>
  </table>
  <p class="muted small"><?= e(t('uc.diff_note')) ?> <?= e(t('uc.refund_note')) ?><?php if (!empty($admRef[$uid])): ?> <b><?= e(t('spr.cash_note', ['amt' => money($admRef[$uid])])) ?></b><?php endif; ?></p>
</section>
<?php endif; ?>

<section class="card tblkeep">
  <h2><?= e(t('uc.all_users')) ?> <span class="muted small">· <?= e(fmt_date(strtotime($date))) ?></span></h2>
  <table class="rtable">
    <thead><tr><th><?= e(t('th.username')) ?></th><th class="num"><?= e(t('uc.orders_amt')) ?></th><th class="num"><?= e(t('uc.collected')) ?></th><th><?= e(t('uc.difference')) ?></th><th></th></tr></thead>
    <tbody>
    <?php $cTot = []; foreach ($users as $u) { $i = (int)$u['id']; $k = $u['category']; $cTot[$k]['o'] = ($cTot[$k]['o'] ?? 0) + ($ord[$i]['cash'] ?? 0) + ($ord[$i]['online'] ?? 0); $cTot[$k]['c'] = ($cTot[$k]['c'] ?? 0) + ($coll[$i]['cash'] ?? 0) + ($coll[$i]['online'] ?? 0); }
          $lastC2 = null; foreach ($users as $u): $i = (int)$u['id']; $o = ($ord[$i]['cash'] ?? 0) + ($ord[$i]['online'] ?? 0); $c = ($coll[$i]['cash'] ?? 0) + ($coll[$i]['online'] ?? 0);
          if ($o == 0 && $c == 0 && !$u['is_active']) continue;
          if ($u['category'] !== $lastC2) { $lastC2 = $u['category']; echo '<tr class="cat-row"><td><b>' . e(cgrp_name($sid, $lastC2, true)) . '</b></td><td class="num"><b>' . e(money($cTot[$lastC2]['o'])) . '</b></td><td class="num"><b>' . e(money($cTot[$lastC2]['c'])) . '</b></td><td>' . uc_diff_badge($cTot[$lastC2]['c'] - $cTot[$lastC2]['o']) . '</td><td></td></tr>'; } ?>
      <tr class="<?= $uid === $i ? 'row-sel' : '' ?>"><td data-label="<?= e(t('th.username')) ?>"><b><?= e($u['username']) ?></b> <span class="muted small"><?= e($u['name']) ?></span><?php if (!empty($admRef[$i])): ?><div class="muted small"><?= e(t('spr.cash_note', ['amt' => money($admRef[$i])])) ?></div><?php endif; ?></td>
        <td data-label="<?= e(t('uc.orders_amt')) ?>" class="num"><?= e(money($o)) ?></td><td data-label="<?= e(t('uc.collected')) ?>" class="num"><?= e(money($c)) ?></td>
        <td data-label="<?= e(t('uc.difference')) ?>"><?= uc_diff_badge($c - $o) ?></td>
        <td class="actions"><a class="btn btn-ghost btn-sm" href="<?= e(url('stall/user_cash.php?' . http_build_query(array_filter(['stall' => $me['role'] === 'super_admin' ? $sid : '', 'user' => $i, 'date' => $date !== $today ? $date : ''])))) ?>"><?= e(t('uc.collect')) ?></a></td></tr>
    <?php endforeach; ?>
    <?php if ($selfRows): $selfT = array_sum(array_map('array_sum', $selfRows)); ?>
      <tr><td data-label="<?= e(t('th.username')) ?>"><b>🧾 <?= e(t('selfo.cash_row')) ?></b> <span class="muted small"><?= e(t('selfo.cash_note')) ?></span></td>
        <td data-label="<?= e(t('uc.orders_amt')) ?>" class="num"><?= e(money($selfT)) ?></td><td data-label="<?= e(t('uc.collected')) ?>" class="num"><?= e(money($selfT)) ?></td>
        <td data-label="<?= e(t('uc.difference')) ?>"><?= uc_diff_badge(0.0) ?></td><td></td></tr>
    <?php endif; ?>
    </tbody>
    <tfoot><tr class="grand-row"><td><b><?= e(t('common.total')) ?></b></td><td class="num"><b><?= e(money($sum['oc'] + $sum['oo'])) ?></b></td><td class="num"><b><?= e(money($sum['cc'] + $sum['co'])) ?></b></td><td><?= uc_diff_badge($sum['cc'] + $sum['co'] - $sum['oc'] - $sum['oo']) ?></td><td></td></tr></tfoot>
  </table>
  <p class="muted small"><?= e(t('uc.diff_note')) ?></p>
</section>
<?php endif; /* !$dOnly */ ?>
<?php direct_panel($me, $sid, $dcats, $date, $today, array_filter(['stall' => $me['role'] === 'super_admin' ? $sid : '', 'user' => $uid ?: '', 'date' => $date !== $today ? $date : ''])); ?>
<?php render_footer(array_merge($sel ? ['usercash.js'] : [], $dcats ? ['direct.js'] : [])); ?>
