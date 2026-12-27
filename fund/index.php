<?php
// Fund Creator: Fund issue. For the chosen date: every stall admin of the event with Give (requests to accept) and Return (the figure received back).
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/fund.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/petty_summary.php';
$me = require_login(['fund']);
$pdo = db(); $ready = fund_ready() && fund_notes_ready(); $uid = (int)$me['id'];
$date = fund_valid_date($_GET['date'] ?? '') ? (string)$_GET['date'] : business_date(); $open = (int)($_GET['open'] ?? 0);
$admins = $ready ? fund_admins($pdo) : []; $byId = array_column($admins, null, 'id');

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify(); $a = (string)($_POST['action'] ?? ''); $pd = fund_valid_date($_POST['date'] ?? '') ? (string)$_POST['date'] : $date; $aid = (int)($_POST['admin_id'] ?? 0);
    if ($a === 'accept') {   // the request that was seen must still be the one in the database (the stall admin may have edited it meanwhile); the notes must be in his balance
        $gid = (int)($_POST['id'] ?? 0); $seen = (string)($_POST['sig'] ?? '');
        $pdo->beginTransaction();
        try {
            $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$uid]);   // one change at a time for this Fund Creator (balance)
            $c = $pdo->prepare('SELECT * FROM fund_gives WHERE id = ? AND event_id = ? FOR UPDATE'); $c->execute([$gid, ev()]); $g = $c->fetch(); if ($g) $aid = (int)$g['admin_id'];
            if (!$g) { $pdo->rollBack(); flash(t('fund.err_gone'), 'error'); }
            elseif ((int)$g['accepted']) { $pdo->rollBack(); flash(t('fund.err_locked'), 'error'); }
            else {
                $need = fund_row_counts($g);
                if ($seen !== fund_counts_sig($need) . '|' . number_format((float)$g['amount'], 2, '.', '')) { $pdo->rollBack(); flash(t('fund.err_changed'), 'error'); }
                else {
                    $pc = fund_post_counts('n');   // the notes shown in the card (the Provider may have changed them): these are given out
                    if ($pc === null || (fund_counts_empty($pc) && !fund_counts_empty($need))) { $pdo->rollBack(); flash(t('fund.err_notes'), 'error'); }
                    else {
                        $give = fund_counts_empty($pc) ? $need : $pc;   // an old request without notes is accepted as it is
                        $short = fund_counts_empty($give) ? null : fund_short(fund_balance($pdo, $uid), $give);
                        if ($short) { $pdo->rollBack(); flash(fund_short_msg($short), 'error'); }
                        elseif (fund_counts_empty($give)) { $pdo->prepare('UPDATE fund_gives SET accepted = 1, accepted_at = NOW(), accepted_by = ? WHERE id = ? AND accepted = 0')->execute([$uid, $gid]); $pdo->commit(); flash(t('fund.accepted_ok')); }
                        else { $pdo->prepare('UPDATE fund_gives SET amount = ?, ' . fund_cols_set() . ', accepted = 1, accepted_at = NOW(), accepted_by = ? WHERE id = ? AND accepted = 0')->execute(array_merge([(float)fund_counts_total($give)], fund_cols_vals($give), [$uid, $gid])); $pdo->commit(); flash(t('fund.accepted_ok')); }
                    }
                }
            }
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS fund/index] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
    } elseif ($a === 'give_edit' || $a === 'give_del') {   // a request that is not accepted yet: the Provider may change the notes or delete it
        $gid = (int)($_POST['id'] ?? 0); $seen = (string)($_POST['sig'] ?? '');
        $c = $pdo->prepare('SELECT * FROM fund_gives WHERE id = ? AND event_id = ?'); $c->execute([$gid, ev()]); $g = $c->fetch(); if ($g) $aid = (int)$g['admin_id'];
        if (!$g) flash(t('fund.err_gone'), 'error');
        elseif ((int)$g['accepted']) flash(t('fund.err_locked'), 'error');
        elseif ($a === 'give_del') { $q = $pdo->prepare('DELETE FROM fund_gives WHERE id = ? AND event_id = ? AND accepted = 0'); $q->execute([$gid, ev()]); flash($q->rowCount() ? t('fund.deleted') : t('fund.err_locked'), $q->rowCount() ? 'success' : 'error'); }
        else {
            $pc = fund_post_counts('n');
            if ($pc === null || fund_counts_empty($pc)) flash(t('fund.err_notes'), 'error');
            else { $q = $pdo->prepare('UPDATE fund_gives SET amount = ?, ' . fund_cols_set() . ' WHERE id = ? AND event_id = ? AND accepted = 0'); $q->execute(array_merge([(float)fund_counts_total($pc)], fund_cols_vals($pc), [$gid, ev()])); flash($q->rowCount() ? t('fund.updated') : t('fund.err_locked'), $q->rowCount() ? 'success' : 'error'); }
        }
    } elseif ($a === 'ret_reset') {   // clear the figure taken for this date (to take it again from the start)
        if (!isset($byId[$aid])) flash(t('err.access_denied'), 'error');
        else {
            $pdo->beginTransaction();
            try {
                $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$uid]);
                $c = $pdo->prepare('SELECT * FROM fund_returns WHERE admin_id = ? AND ret_date = ? FOR UPDATE'); $c->execute([$aid, $pd]); $old = $c->fetch();
                if (!$old || $old['got'] === null) { $pdo->rollBack(); }
                elseif ((int)$old['got_by'] !== $uid) { $pdo->rollBack(); flash(t('fund.err_other_taker'), 'error'); }
                elseif (fund_status(fund_acc($pdo, $aid, $pd), (float)$old['got']) === 'tally') { $pdo->rollBack(); flash(t('fund.err_tally_locked'), 'error'); }
                else {
                    $oldC = fund_row_counts($old); $bal = fund_balance($pdo, $uid); foreach (FUND_DENOMS as $d) $bal[$d] -= $oldC[$d];
                    if (min($bal) < 0) { $pdo->rollBack(); flash(t('fund.err_ret_bal2'), 'error'); }
                    else { $pdo->prepare('UPDATE fund_returns SET got = NULL, got_at = NULL, got_by = NULL, ' . fund_cols_set() . ' WHERE id = ?')->execute(array_merge(fund_cols_vals(array_fill_keys(FUND_DENOMS, 0)), [(int)$old['id']])); $pdo->commit(); flash(t('fund.ret_reset_ok')); }
                }
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS fund/index] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
        }
    } elseif ($a === 'ret_take') {
        $cn = fund_post_counts('n'); $amt = $cn === null ? null : (float)fund_counts_total($cn);
        if (!isset($byId[$aid])) flash(t('err.access_denied'), 'error');
        elseif ($cn === null || $amt <= 0) flash(t('fund.err_notes'), 'error');
        else {
            $pdo->beginTransaction();
            try {
                $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$uid]);
                $c = $pdo->prepare('SELECT * FROM fund_returns WHERE admin_id = ? AND ret_date = ? FOR UPDATE'); $c->execute([$aid, $pd]); $old = $c->fetch(); $acc = fund_acc($pdo, $aid, $pd);
                if ($old && $old['got'] !== null && fund_status($acc, (float)$old['got']) === 'tally') { $pdo->rollBack(); flash(t('fund.err_tally_locked'), 'error'); }   // a Tally is closed
                else {
                    // a return that is already taken (and does not match yet) is ADDED to: the new notes come on top of the earlier ones
                    $had = $old && $old['got'] !== null;
                    if ($had && (int)$old['got_by'] !== $uid) { $pdo->rollBack(); flash(t('fund.err_other_taker'), 'error'); }
                    else {
                        if ($had) { $oc = fund_row_counts($old); foreach (FUND_DENOMS as $d) $cn[$d] += $oc[$d]; $amt = (float)fund_counts_total($cn); }
                        $pdo->prepare('INSERT INTO fund_returns (event_id, stall_id, admin_id, ret_date, got, got_at, got_by, ' . fund_cols_list() . ') VALUES (?,?,?,?,?,NOW(),?,' . fund_cols_marks() . ') ON DUPLICATE KEY UPDATE got = VALUES(got), got_at = NOW(), got_by = VALUES(got_by), ' . implode(', ', array_map(fn($d) => 'n' . $d . ' = VALUES(n' . $d . ')', FUND_DENOMS)))
                            ->execute(array_merge([ev(), (int)$byId[$aid]['stall_id'], $aid, $pd, $amt, $uid], fund_cols_vals($cn)));
                        $pdo->commit();
                        flash(fund_status($acc, $amt) === 'tally' ? ($had ? t('fund.ret_added_tally') : t('fund.ret_tally')) : ($had ? t('fund.ret_added') : t('fund.ret_saved')));
                    }
                }
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS fund/index] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
        }
    }
    redirect('fund/index.php?date=' . $pd . ($aid ? '&open=' . $aid : ''));
}
$grid = []; $gives = [];
if ($ready) {
    $grid = fund_grid($pdo, $date, $date);
    $q = $pdo->prepare('SELECT * FROM fund_gives WHERE event_id = ? AND give_date = ? ORDER BY id'); $q->execute([ev(), $date]);
    foreach ($q->fetchAll() as $g) $gives[(int)$g['admin_id']][] = $g;
}
render_header(t('nav.fund_issue'), 'fundi');
?>
<h1 class="page-title"><?= e(t('nav.fund_issue')) ?></h1>
<?php if (!$ready): ?><div class="card"><p class="empty"><?= e(fund_ready() ? t('fund.not_ready33') : t('fund.not_ready')) ?></p></div><?php else: $bal = fund_balance($pdo, $uid); ?>
<?php ps_render($pdo, 'fund/index.php', false, ps_provider_events()); ?>
<div class="card fn-mini"><div><span class="muted small"><?= e(t('fund.balance_total')) ?></span> <b class="fn-big"><?= e(money(fund_counts_total($bal))) ?></b></div>
  <div class="fn-bal fn-bal-s"><?php foreach (FUND_DENOMS as $d): ?><div class="fn-bcell<?= $bal[$d] > 0 ? '' : ' zero' ?>"><span><?= e(cur_home() . $d) ?></span><b><?= (int)$bal[$d] ?></b></div><?php endforeach; ?></div>
  <a class="btn btn-outline btn-sm" href="<?= e(url('fund/claim.php')) ?>"><?= e(t('nav.fund_claim')) ?></a></div>
<form method="get" class="card filters">
  <label class="field"><span><?= e(t('th.date')) ?></span><input type="date" name="date" value="<?= e($date) ?>" required></label>
  <div class="field-actions"><button class="btn btn-primary"><?= e(t('common.apply')) ?></button></div>
</form>
<section class="card">
  <h2><?= e(fmt_date(strtotime($date))) ?></h2>
  <?php if (!$admins): ?><p class="empty"><?= e(t('fund.none_admins')) ?></p><?php else: ?>
  <div class="fn-admins">
  <?php foreach ($admins as $ad): $i = (int)$ad['id']; $x = $grid[$i][$date] ?? ['acc' => 0, 'pend' => 0, 'claim' => null, 'got' => null, 'accn' => [], 'gotn' => []]; $st = fund_status($x['acc'], $x['got']); ?>
    <details class="fn-admin"<?= $open === $i ? ' open' : '' ?>>
      <summary><span class="fn-an"><b><?= e($ad['name']) ?></b><span class="muted small"><?= e($ad['stall_name'] ?? '—') ?></span></span></summary>
      <div class="fn-body">
        <div class="fn-col">
          <h3><?= e(t('fund.give')) ?></h3>
          <?php foreach ($gives[$i] ?? [] as $g): $gc = fund_row_counts($g); ?>
            <div class="fn-box">
            <?php if ((int)$g['accepted']): ?><p class="fn-st"><span class="badge b-green">✔ <?= e(t('fund.accepted')) ?></span></p><?= fund_notes_view([$gc]) ?>
            <?php else: ?><form method="post"><?= csrf_field() ?><input type="hidden" name="date" value="<?= e($date) ?>"><input type="hidden" name="id" value="<?= (int)$g['id'] ?>"><input type="hidden" name="sig" value="<?= e(fund_counts_sig($gc) . '|' . number_format((float)$g['amount'], 2, '.', '')) ?>">
              <p class="muted small"><?= e(t('fund.give_edit_hint')) ?></p>
              <?= fund_notes_inputs('n', $gc) ?>
              <div class="fn-act fn-act2"><button class="btn btn-outline" name="action" value="give_edit"><?= e(t('fund.give_save')) ?></button> <button class="btn btn-primary" name="action" value="accept"><?= e(t('fund.accept')) ?></button></div>
              <div class="fn-act"><button class="btn btn-ghost btn-sm fn-del" name="action" value="give_del" formnovalidate onclick="return confirm('<?= e(t('fund.confirm_del')) ?>')">🗑 <?= e(t('fund.give_del_btn')) ?></button></div></form><?php endif; ?>
            </div>
          <?php endforeach; if (empty($gives[$i])): ?><p class="muted"><?= e(t('fund.no_request')) ?></p><?php endif; ?>
        </div>
        <div class="fn-col">
          <h3><?= e(t('fund.return')) ?></h3>
          <div class="fn-box">
          <?php if ($st === 'tally'): ?><p class="fn-st"><?= fund_badge('tally') ?></p><?= fund_notes_view([$x['gotn']]) ?>
          <?php else: $had = $x['got'] !== null; ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="ret_take"><input type="hidden" name="date" value="<?= e($date) ?>"><input type="hidden" name="admin_id" value="<?= $i ?>">
            <?php if ($had): ?><p class="fn-st"><?= fund_badge($st) ?> <span class="muted small"><?= e(t('fund.ret_so_far')) ?></span></p><?= fund_notes_view([$x['gotn'] ?? []]) ?><p class="muted small"><?= e(t('fund.ret_more_hint')) ?></p><?php endif; ?>
            <?= fund_notes_inputs('n', []) ?>
            <div class="fn-act"><button class="btn btn-outline"><?= e(t($had ? 'fund.take_more_btn' : 'fund.take_return_btn')) ?></button></div></form>
            <?php if ($had): ?><form method="post" class="fn-act"><?= csrf_field() ?><input type="hidden" name="action" value="ret_reset"><input type="hidden" name="date" value="<?= e($date) ?>"><input type="hidden" name="admin_id" value="<?= $i ?>"><button class="btn btn-ghost btn-sm fn-del" onclick="return confirm('<?= e(t('fund.ret_reset_confirm')) ?>')">🗑 <?= e(t('fund.ret_reset_btn')) ?></button></form><?php endif; ?><?php endif; ?>
          </div>
        </div>
      </div>
    </details>
  <?php endforeach; ?>
  </div>
  <p class="muted small"><?= e(t('fund.blind_note')) ?></p>
  <?php endif; ?>
</section>
<?php endif; render_footer(['fund.js']); ?>
