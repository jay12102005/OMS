<?php
// Stall admin: Suspected refund. The suspected coupons of his stall, any date; the refund is given directly (Settings > Other setting, only ticked stalls).
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/suspect_refund.php';
$me = require_login(['stall_admin']);
$stall = stall_ctx($me, true); $sid = (int)$stall['id']; $pdo = db();
if (!spr_ok($sid)) { flash(t('spr.off'), 'error'); redirect('stall/stock.php'); }
$day = day_pick();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try { $r = spr_refund($pdo, $me, $sid, (int)($_POST['id'] ?? 0), (string)($_POST['amt'] ?? '')); flash(t('rf.done', ['amt' => money($r['total']), 'n' => $r['packets'], 'code' => $r['order']])); }
    catch (PDOException $e) { error_log('[OMS suspected refund] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
    catch (RuntimeException $e) { flash($e->getMessage(), 'error'); }
    redirect('stall/suspected_refund.php?day=' . urlencode($day[0]));
}
$rows = spr_list($pdo, $sid, $day); $sum = array_sum(array_map(fn($r) => $r['pay'] === 'cash' ? $r['amt'] : 0, $rows));
$given = refunds_list($pdo, [$sid], $day[0] === 'all' ? '2000-01-01' : $day[0], $day[0] === 'all' ? business_date() : $day[0], (int)$me['id']);
render_header(t('nav.susp_refund'), 'susref');
render_stall_bar($me, $stall, 'susref');
?>
<h1 class="page-title">⚠️ <?= e(t('nav.susp_refund')) ?></h1>
<p class="muted small"><?= e(t('spr.note')) ?></p>
<?= day_bar($day) ?>
<?php if (!suspect_on()): ?><section class="card"><p class="empty"><?= e(t('spr.susp_off')) ?></p></section>
<?php elseif (!$rows): ?><section class="card"><p class="empty"><?= e(t('susp.none')) ?></p></section>
<?php else: ?>
<div class="stats"><div class="stat"><span><?= e(t('susp.title')) ?></span><b><?= count($rows) ?></b></div><div class="stat"><span><?= e(t('spr.can')) ?></span><b><?= e(money($sum)) ?></b></div></div>
<input type="search" id="suSearch" class="search" placeholder="<?= e(t('susp.search_ph')) ?>" aria-label="<?= e(t('susp.search_ph')) ?>" autocomplete="off" data-upper autocapitalize="characters" spellcheck="false" style="margin:.4rem 0 .6rem;max-width:420px;width:100%">
<p id="suNone" class="empty card" hidden><?= e(t('js.my_none')) ?></p>
<?php foreach ($rows as $r): ?>
<section class="card su-card" data-code="<?= e(strtolower((string)$r['code'])) ?>">
  <div class="order-card-head">
    <div><div class="oc-code mono big"><?= e($r['code']) ?></div><div class="muted small"><?= e(fmt_dt(strtotime($r['created_at']))) ?> · <?= e($r['taker']) ?> <span class="mono">(<?= e($r['taker_un']) ?>)</span></div></div>
    <div class="oc-badges"><span class="badge <?= $r['pay'] === 'online' ? 'b-blue' : 'b-grey' ?>"><?= e(t('pay.' . $r['pay'])) ?></span> <span class="badge b-amber"><?= e(money($r['amt'])) ?></span></div>
  </div>
  <ul class="plain">
    <?php foreach ($r['lines'] as $l): ?><li<?= $l['rest'] < 1 ? ' class="muted"' : '' ?>><?= e($l['name']) ?> × <?= $l['rest'] ?: $l['qty'] ?><?php if ($l['rest'] < 1): ?> <span class="small">✓ <?= e(t('spr.given')) ?></span><?php else: ?> <span class="muted">· <?= e(money($l['amt'])) ?></span><?php endif; ?></li><?php endforeach; ?>
  </ul>
  <?php if ($r['pack'] > 0): ?><p class="muted small">📦 <?= e(t('rf.incl_pack', ['amt' => money($r['pack'])])) ?></p><?php endif; ?>
  <?php if ($r['pay'] !== 'cash'): ?><p class="muted small"><?= e(t('rf.err_online')) ?></p>
  <?php else: ?><form method="post" action="<?= e(url('stall/suspected_refund.php?day=' . urlencode($day[0]))) ?>" onsubmit="return confirm(<?= e(json_encode(t('spr.confirm', ['amt' => money($r['amt']), 'code' => $r['code']]), JSON_UNESCAPED_UNICODE)) ?>)"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $r['key'] ?>"><input type="hidden" name="amt" value="<?= number_format($r['amt'], 2, '.', '') ?>">
    <button class="btn btn-danger"><?= e(t('rf.give')) ?> · <?= e(money($r['amt'])) ?></button></form><?php endif; ?>
</section>
<?php endforeach; endif; ?>
<section class="card">
  <h2><?= e(t('spr.history')) ?></h2>
  <?php render_refunds_table($given, false, false); ?>
  <p class="muted small"><?= e(t('spr.history_note')) ?></p>
</section>
<script>
(function () {   // search by token / order code
  var q = document.getElementById('suSearch'); if (!q) return;
  var cards = document.querySelectorAll('.su-card'), none = document.getElementById('suNone');
  q.addEventListener('input', function () {
    var v = q.value.trim().toLowerCase(), n = 0;
    cards.forEach(function (c) { var ok = !v || (c.dataset.code || '').indexOf(v) !== -1; c.style.display = ok ? '' : 'none'; if (ok) n++; });
    none.hidden = n > 0;
  });
})();
</script>
<?php render_footer(); ?>
