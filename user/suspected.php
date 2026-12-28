<?php
// Coupon Cashier: SUSPECTED COUPONS - coupons that nobody came to take for the set time (Settings > Menu time). Their packets are free for new orders.
// If the person comes later, "Revert" makes the order a normal order again (the packets are held for it again).
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['user']);
$pdo = db();
if (!suspect_on()) redirect('user/index.php');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try { suspect_revert($pdo, $me, (int)($_POST['id'] ?? 0)); flash(t('susp.reverted')); }
    catch (RuntimeException $e) { flash($e->getMessage(), 'error'); }
    redirect('user/suspected.php');
}
$day = day_pick(); $rows = suspect_list($pdo, $me, $day); $mins = suspect_minutes();
render_header(t('nav.suspect'), 'suspect');
?>
<h1 class="page-title">⚠️ <?= e(t('nav.suspect')) ?></h1>
<p class="muted small"><?= e(t('susp.note', ['time' => sprintf('%d:%02d', intdiv($mins, 60), $mins % 60)])) ?> <?= e(t(suspect_sees_all($me) ? 'susp.page_all' : 'susp.page_own')) ?></p>
<?= day_bar($day) ?>
<?php if ($rows): ?><input type="search" id="suSearch" class="search" placeholder="<?= e(t('susp.search_ph')) ?>" aria-label="<?= e(t('susp.search_ph')) ?>" autocomplete="off" data-upper autocapitalize="characters" spellcheck="false" style="margin:.4rem 0 .6rem;max-width:420px;width:100%">
<p id="suNone" class="empty card" hidden><?= e(t('js.my_none')) ?></p><?php endif; ?>
<?php if (!$rows): ?><section class="card"><p class="empty"><?= e(t('susp.none')) ?></p></section>
<?php else: foreach ($rows as $r): ?>
<section class="card su-card" data-code="<?= e(strtolower((string)$r['order_code'])) ?>">
  <div class="order-card-head">
    <div><div class="oc-code mono big"><?= e($r['order_code']) ?></div><div class="muted small"><?= e(fmt_dt(strtotime($r["created_at"]))) ?> · <?= e($r["taker"]) ?> <span class="mono">(<?= e($r["taker_un"]) ?>)</span> · <?= e($r["stall_name"]) ?></div></div>
    <div class="oc-badges"><span class="badge <?= $r['payment_method'] === 'online' ? 'b-blue' : 'b-grey' ?>"><?= e(t('pay.' . $r['payment_method'])) ?></span> <span class="badge b-amber"><?= e(money($r['total_amount'])) ?></span></div>
  </div>
  <ul class="plain">
    <?php foreach ($r['lines'] as $l): $rest = (int)$l['qty'] - (int)$l['delivered_qty']; ?>
      <li<?= !empty($l['other']) ? ' class="muted"' : '' ?>><?= e($l['item_name']) ?> × <?= (int)$l['qty'] ?><?php if ($rest > 0 && $rest !== (int)$l['qty']): ?> <span class="muted small">(<?= e(t('susp.left', ['n' => $rest])) ?>)</span><?php elseif ($rest === 0): ?> <span class="muted small">✓</span><?php endif; ?></li>
    <?php endforeach; ?>
  </ul>
  <form method="post" onsubmit="return confirm(<?= e(json_encode(t('susp.confirm'), JSON_UNESCAPED_UNICODE)) ?>)"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
    <button class="btn btn-primary">↩ <?= e(t('susp.revert')) ?></button></form>
</section>
<?php endforeach; endif; ?>
<script>
(function () {   // search by token / order code: shows only the matching cards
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
