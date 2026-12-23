<?php
// Super Admin: Direct collection. The stall admins send a request instead of deleting / changing an entry.
// Accept = that ONE entry can be edited once by the stall admin; Reject = the entry stays and the stall admin may send a request again.
// A decided request disappears from the notification list. Below it: every direct collection entry of the event.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/direct.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['super_admin']);
$pdo = db();
$ready = direct_ready() && dcr_ready();

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $id = (int)($_POST['id'] ?? 0); $act = $_POST['action'] ?? '';
    if (in_array($act, ['grant_edit', 'grant_cash', 'grant_online', 'grant_delete', 'withdraw'], true)) {   // permission for ANY entry: Edit or Delete (the stall admin uses it once)
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare('SELECT d.id, d.stall_id FROM direct_collections d JOIN stalls s ON s.id = d.stall_id WHERE d.id = ? AND s.event_id = ? FOR UPDATE'); $st->execute([$id, ev()]); $en = $st->fetch();
            if (!$en) flash(t('dcr.err_noentry'), 'error');
            else {
                $kind = ['grant_delete' => 'delete', 'grant_cash' => 'e_cash', 'grant_online' => 'e_onl'][$act] ?? 'edit';
                $ex = $pdo->prepare("SELECT id FROM direct_edit_requests WHERE direct_id = ? AND status IN ('pending','approved') ORDER BY id DESC LIMIT 1 FOR UPDATE"); $ex->execute([$id]); $exId = (int)$ex->fetchColumn();
                if ($act === 'withdraw') {
                    if ($exId) $pdo->prepare("UPDATE direct_edit_requests SET status = 'rejected', decided_by = ?, decided_at = NOW() WHERE id = ?")->execute([$me['id'], $exId]);
                    flash(t('dcr.ok_withdraw'));
                } else {
                    if ($exId) {
                        $ek = $pdo->prepare("SELECT status, kind FROM direct_edit_requests WHERE id = ?"); $ek->execute([$exId]); $ek = $ek->fetch();
                        if ($ek['status'] === 'approved' && in_array($kind, ['e_cash', 'e_onl'], true) && in_array($ek['kind'], ['e_cash', 'e_onl'], true) && $ek['kind'] !== $kind) $kind = 'edit';   // the other part was already open: now both
                        $pdo->prepare("UPDATE direct_edit_requests SET status = 'approved', kind = ?, decided_by = ?, decided_at = NOW() WHERE id = ?")->execute([$kind, $me['id'], $exId]);
                    }
                    else $pdo->prepare("INSERT INTO direct_edit_requests (direct_id, stall_id, requested_by, status, kind, decided_by, decided_at) VALUES (?,?,?,'approved',?,?,NOW())")->execute([$id, (int)$en['stall_id'], $me['id'], $kind, $me['id']]);
                    flash(t($kind === 'delete' ? 'dcr.ok_grant_del' : 'dcr.ok_grant_edit'));
                }
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS direct grant] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
        redirect('super/direct_approvals.php?' . http_build_query(array_filter(['stall' => (int)($_POST['f_stall'] ?? 0), 'from' => $_POST['f_from'] ?? '', 'to' => $_POST['f_to'] ?? ''])));
    }
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT d.* FROM direct_edit_requests d JOIN stalls s ON s.id = d.stall_id WHERE d.id = ? AND s.event_id = ? FOR UPDATE'); $st->execute([$id, ev()]); $o = $st->fetch();   // only a request of THIS event
        if (!$o) flash(t('dcr.err_nf'), 'error');
        elseif ($o['status'] !== 'pending') flash(t('dcr.err_done'), 'error');
        elseif ($act !== 'accept' && $act !== 'reject') flash(t('err.access_denied'), 'error');
        else {
            $pdo->prepare('UPDATE direct_edit_requests SET status = ?, decided_by = ?, decided_at = NOW() WHERE id = ?')->execute([$act === 'accept' ? 'approved' : 'rejected', $me['id'], $id]);
            flash(t($act === 'accept' ? 'dcr.ok_accepted' : 'dcr.ok_rejected'));
        }
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS direct decide] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
    redirect('super/direct_approvals.php');
}

$valid = fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d) && strtotime($d) !== false && date('Y-m-d', strtotime($d)) === $d;
$from = $valid($_GET['from'] ?? '') ? $_GET['from'] : ''; $to = $valid($_GET['to'] ?? '') ? $_GET['to'] : '';
$stallF = (int)($_GET['stall'] ?? 0);
$pending = []; $rows = []; $stalls = []; $req = []; $sum = ['c' => 0, 'o' => 0];
if ($ready) {
    $q = $pdo->prepare('SELECT id, name FROM stalls WHERE event_id = ? ORDER BY name'); $q->execute([ev()]); $stalls = $q->fetchAll();
    $q = $pdo->prepare("SELECT d.*, r.created_at AS asked_at, r.id AS req_id, s.name AS stall_name, u.name AS by_name FROM direct_edit_requests r JOIN direct_collections d ON d.id = r.direct_id JOIN stalls s ON s.id = r.stall_id JOIN users u ON u.id = r.requested_by WHERE r.status = 'pending' AND s.event_id = ? ORDER BY r.id");
    $q->execute([ev()]); $pending = $q->fetchAll();
    $w = 's.event_id = ?'; $par = [ev()];
    if ($stallF > 0) { $w .= ' AND d.stall_id = ?'; $par[] = $stallF; }
    if ($from !== '') { $w .= ' AND d.entry_date >= ?'; $par[] = $from; }
    if ($to !== '') { $w .= ' AND d.entry_date <= ?'; $par[] = $to; }
    $q = $pdo->prepare("SELECT d.*, s.name AS stall_name, u.name AS by_name FROM direct_collections d JOIN stalls s ON s.id = d.stall_id LEFT JOIN users u ON u.id = d.submitted_by WHERE $w ORDER BY d.entry_date DESC, d.id DESC LIMIT 500");
    $q->execute($par); $rows = $q->fetchAll();
    if ($rows) {
        $rq = $pdo->query('SELECT direct_id, status, kind FROM direct_edit_requests WHERE direct_id IN (' . implode(',', array_map('intval', array_column($rows, 'id'))) . ') ORDER BY id');
        foreach ($rq->fetchAll() as $x) $req[(int)$x['direct_id']] = $x;
        foreach ($rows as $r) { $sum['c'] += (float)$r['cash_amount']; $sum['o'] += (float)$r['online_amount']; }
    }
}
$pc = count($pending);
render_header(t('dcr.menu'), 'dcr');
?>
<h1 class="page-title">📨 <?= e(t('dcr.menu')) ?></h1>
<?php if (!$ready): ?><p class="alert alert-error"><?= e(t('dcr.sql_needed')) ?></p><?php else: ?>
<p class="muted small"><?= e(t('dcr.note')) ?></p>

<section class="card">
  <h2>🔔 <?= e(t('dcr.pending_title')) ?><?= $pc ? ' <span class="badge b-amber">' . $pc . '</span>' : '' ?></h2>
  <?php if (!$pending): ?><p class="empty"><?= e(t('dcr.none_pending')) ?></p><?php endif; ?>
  <?php foreach ($pending as $o): ?>
  <div class="dcr-note">
    <div class="dcr-info">
      <b><?= e($o['stall_name']) ?></b> · <?= e(cat_icon($o['category']) . ' ' . cgrp_name((int)$o['stall_id'], (string)$o['category'])) ?>
      <div class="muted small"><?= e(t('dcr.entry_of', ['date' => fmt_date(strtotime($o['entry_date'])), 'time' => date('h:i A', strtotime($o['submitted_at']))])) ?> · <?= e(t('dcr.asked_by', ['name' => $o['by_name'], 'at' => fmt_dt(strtotime($o['asked_at']))])) ?></div>
      <div><?= e(t('pay.cash')) ?>: <b><?= e(money($o['cash_amount'])) ?></b> · <?= e(t('pay.online')) ?>: <b><?= e(money($o['online_amount'])) ?></b></div>
    </div>
    <form method="post" class="dmg-act"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$o['req_id'] ?>">
      <button class="btn btn-primary" name="action" value="accept"><?= e(t('dcr.accept')) ?></button>
      <button class="btn btn-ghost" name="action" value="reject"><?= e(t('dcr.reject')) ?></button>
    </form>
  </div>
  <?php endforeach; ?>
</section>

<section class="card tblkeep">
  <h2><?= e(t('dcr.all_title')) ?></h2>
  <form method="get" class="filters">
    <label class="field"><span><?= e(t('nav.stalls')) ?></span><select name="stall"><option value="0"><?= e(t('bhet.all_stalls')) ?></option>
      <?php foreach ($stalls as $s): ?><option value="<?= (int)$s['id'] ?>" <?= $stallF === (int)$s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></label>
    <label class="field"><span><?= e(t('rep.from')) ?></span><input type="date" name="from" value="<?= e($from) ?>"></label>
    <label class="field"><span><?= e(t('rep.to')) ?></span><input type="date" name="to" value="<?= e($to) ?>"></label>
    <div class="field-actions"><button class="btn btn-primary"><?= e(t('common.apply')) ?></button></div>
  </form>
  <?php if (!$rows): ?><p class="empty"><?= e(t('dc.none')) ?></p><?php else: ?>
  <table class="rtable">
    <thead><tr><th>#</th><th><?= e(t('th.date')) ?></th><th><?= e(t('cash.online_added_at')) ?></th><th><?= e(t('nav.stalls')) ?></th><th><?= e(t('cat.category')) ?></th><th class="num"><?= e(t('pay.cash')) ?></th><th class="num"><?= e(t('pay.online')) ?></th><th><?= e(t('dcr.th_by')) ?></th><th><?= e(t('dcr.th_perm')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $k => $r): $st9 = $req[(int)$r['id']] ?? ''; ?>
      <tr><td data-label="#"><?= count($rows) - $k ?></td>
        <td data-label="<?= e(t('th.date')) ?>"><?= e(fmt_date(strtotime($r['entry_date']))) ?></td>
        <td data-label="<?= e(t('cash.online_added_at')) ?>"><?= e(date('h:i A', strtotime($r['submitted_at']))) ?></td>
        <td data-label="<?= e(t('nav.stalls')) ?>"><?= e($r['stall_name']) ?></td>
        <td data-label="<?= e(t('cat.category')) ?>"><?= e(cat_icon($r['category']) . ' ' . cgrp_name((int)$r['stall_id'], (string)$r['category'])) ?></td>
        <td data-label="<?= e(t('pay.cash')) ?>" class="num"><?= (float)$r['cash_amount'] > 0 ? e(money($r['cash_amount'])) : '<span class="muted">—</span>' ?></td>
        <td data-label="<?= e(t('pay.online')) ?>" class="num"><?= (float)$r['online_amount'] > 0 ? e(money($r['online_amount'])) : '<span class="muted">—</span>' ?></td>
        <td data-label="<?= e(t('dcr.th_by')) ?>"><?= e($r['by_name'] ?? '') ?></td>
        <td class="actions"><?php $rx = $req[(int)$r['id']] ?? null; $st9 = $rx['status'] ?? ''; $act9 = in_array($st9, ['pending', 'approved'], true);
          if ($st9 === 'pending'): ?><span class="badge b-amber">⏳ <?= e(t('dc.req_wait')) ?></span> <?php elseif ($st9 === 'approved'): ?><span class="badge b-green">🔓 <?= e(t(['delete' => 'dcr.open_del', 'e_cash' => 'dcr.open_cash', 'e_onl' => 'dcr.open_online'][$rx['kind'] ?? 'edit'] ?? 'dc.req_open')) ?></span> <?php endif; ?>
          <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="f_stall" value="<?= $stallF ?>"><input type="hidden" name="f_from" value="<?= e($from) ?>"><input type="hidden" name="f_to" value="<?= e($to) ?>">
            <?php $k9 = $rx['kind'] ?? ''; $ap9 = $st9 === 'approved'; $hasC = (float)$r['cash_amount'] > 0; $hasO = (float)$r['online_amount'] > 0;
              $openC = $ap9 && in_array($k9, ['edit', 'e_cash'], true); $openO = $ap9 && in_array($k9, ['edit', 'e_onl'], true);
              if ($hasC && !$openC): ?><button class="btn btn-outline btn-sm" name="action" value="grant_cash">✏️ <?= e(t('dcr.edit_cash')) ?></button><?php endif; ?>
            <?php if ($hasO && !$openO): ?><button class="btn btn-outline btn-sm" name="action" value="grant_online">✏️ <?= e(t('dcr.edit_online')) ?></button><?php endif; ?>
            <?php if (!$hasC && !$hasO && !$openC && !$openO): ?><button class="btn btn-outline btn-sm" name="action" value="grant_edit">✏️ <?= e(t('dcr.edit')) ?></button><?php endif; ?>
            <?php if (!($st9 === 'approved' && ($rx['kind'] ?? '') === 'delete')): ?><button class="btn btn-outline btn-sm" name="action" value="grant_delete">🗑 <?= e(t('dcr.del')) ?></button><?php endif; ?>
            <?php if ($st9 === 'approved'): ?><button class="btn btn-ghost btn-sm" name="action" value="withdraw"><?= e(t('dcr.withdraw')) ?></button><?php endif; ?></form></td></tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr class="grand-row"><td colspan="5"><b><?= e(t('common.total')) ?></b></td><td class="num"><b><?= e(money($sum['c'])) ?></b></td><td class="num"><b><?= e(money($sum['o'])) ?></b></td><td colspan="2"></td></tr></tfoot>
  </table>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php render_footer(); ?>
