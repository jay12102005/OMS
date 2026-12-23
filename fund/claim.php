<?php
// Fund Creator: Fund Claim. He adds the notes he holds (500,200,100,50,20,10,5,2,1) as often as he wants. Every accepted request takes notes out of this balance,
// every return he takes back adds notes to it. The balance is always calculated from the entries (nothing is stored twice).
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/fund.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['fund']);
$pdo = db(); $ready = fund_ready() && fund_notes_ready(); $uid = (int)$me['id'];

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify(); $a = (string)($_POST['action'] ?? '');
    if ($a === 'claim_add') {
        $c = fund_post_counts('n');
        if ($c === null || fund_counts_empty($c)) flash(t('fund.err_notes'), 'error');
        else {
            $pdo->prepare('INSERT INTO fund_claims (event_id, user_id, ' . fund_cols_list() . ', total) VALUES (?,?,' . fund_cols_marks() . ',?)')->execute(array_merge([ev(), $uid], fund_cols_vals($c), [fund_counts_total($c)]));
            flash(t('fund.claim_saved'));
        }
    } elseif ($a === 'claim_del') {
        $pdo->beginTransaction();
        try {
            $pdo->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$uid]);   // one change at a time for this Fund Creator
            $q = $pdo->prepare('SELECT * FROM fund_claims WHERE id = ? AND user_id = ?'); $q->execute([(int)($_POST['id'] ?? 0), $uid]); $row = $q->fetch();
            if (!$row) { $pdo->rollBack(); flash(t('fund.err_gone'), 'error'); }
            else {
                $bal = fund_balance($pdo, $uid); $mine = fund_row_counts($row);   // after deleting, nothing may go below zero
                $after = []; foreach (FUND_DENOMS as $d) $after[$d] = $bal[$d] - $mine[$d];
                if (fund_short($after, array_fill_keys(FUND_DENOMS, 0)) !== null || min($after) < 0) { $pdo->rollBack(); flash(t('fund.err_claim_del'), 'error'); }
                else { $pdo->prepare('DELETE FROM fund_claims WHERE id = ?')->execute([(int)$row['id']]); $pdo->commit(); flash(t('fund.claim_deleted')); }
            }
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS fund/claim] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
    }
    redirect('fund/claim.php');
}
$bal = $ready ? fund_balance($pdo, $uid) : array_fill_keys(FUND_DENOMS, 0);
$rows = [];
if ($ready) { $q = $pdo->prepare('SELECT * FROM fund_claims WHERE user_id = ? ORDER BY id DESC LIMIT 300'); $q->execute([$uid]); $rows = $q->fetchAll(); }
$sumClaim = 0; foreach ($rows as $r) $sumClaim += (float)$r['total'];
render_header(t('nav.fund_claim'), 'fundc');
?>
<h1 class="page-title"><?= e(t('nav.fund_claim')) ?></h1>
<?php if (!$ready): ?><div class="card"><p class="empty"><?= e(fund_ready() ? t('fund.not_ready33') : t('fund.not_ready')) ?></p></div><?php else: ?>
<div class="stats">
  <div class="stat stat-main"><span><?= e(t('fund.balance_total')) ?></span><b><?= e(money(fund_counts_total($bal))) ?></b></div>
  <div class="stat"><span><?= e(t('fund.claimed_total')) ?></span><b><?= e(money($sumClaim)) ?></b></div>
</div>
<div class="fn-two">
<section class="card">
  <h2><?= e(t('fund.claim_title')) ?></h2>
  <p class="muted small"><?= e(t('fund.claim_hint')) ?></p>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="claim_add">
    <?= fund_notes_inputs('n') ?>
    <div class="fn-act"><button class="btn btn-primary"><?= e(t('fund.claim_add')) ?></button></div>
  </form>
</section>
<section class="card">
  <h2><?= e(t('fund.balance_title')) ?></h2>
  <?= fund_notes_view([$bal]) ?>
</section>
</div>
<section class="card">
  <h2><?= e(t('fund.claim_hist')) ?> <span class="muted">(<?= count($rows) ?>)</span></h2>
  <?php if (!$rows): ?><p class="empty"><?= e(t('fund.claim_none')) ?></p><?php else: ?>
  <div class="fn-hist">
  <?php foreach ($rows as $r): ?>
    <div class="fn-h"><div class="fn-h-top"><span class="muted small"><?= e(fmt_dt(strtotime($r['created_at']))) ?></span><b><?= e(money($r['total'])) ?></b>
      <form method="post" onsubmit="return confirm('<?= e(t('fund.confirm_del_claim')) ?>')"><?= csrf_field() ?><input type="hidden" name="action" value="claim_del"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-ghost btn-sm">🗑</button></form></div>
      <?= fund_chips(fund_row_counts($r)) ?></div>
  <?php endforeach; ?>
  <div class="fn-h fn-h-sum"><b><?= e(t('common.total')) ?></b><b><?= e(money($sumClaim)) ?></b></div>
  </div>
  <?php endif; ?>
</section>
<?php endif; render_footer(['fund.js']); ?>
