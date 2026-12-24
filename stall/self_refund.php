<?php
// Stall admin: Refund of the Self order page - his own CASH self orders of any date, given at once (no request, no approval).
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/self_order.php';
require_once __DIR__ . '/../includes/refund.php';
$me = require_login(['stall_admin']);
$stall = stall_ctx($me, true); $sid = (int)$stall['id']; $pdo = db();
if (!so_ok($sid)) { flash(t('selfo.off'), 'error'); redirect('stall/stock.php'); }
$code = $_GET['code'] ?? $_POST['code'] ?? ''; $code = is_string($code) ? trim($code) : '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $nonce = (string)($_POST['nonce'] ?? ''); $ok = in_array($nonce, $_SESSION['rf_nonce'] ?? [], true);
    $_SESSION['rf_nonce'] = array_values(array_diff($_SESSION['rf_nonce'] ?? [], [$nonce]));   // one-time key: a double click or refresh can not refund twice
    if (!$ok) flash(t('rf.err_dup'), 'error');
    else {
        $q = [];
        foreach ((array)($_POST['qty'] ?? []) as $id => $v) if (is_string($v) && preg_match('/^\d{1,4}$/', trim($v))) $q[(int)$id] = (int)$v;
        try { $r = do_refund($pdo, $me, $code, $q, !empty($_POST['stock_back']), null, true); flash(t('rf.done', ['amt' => money($r['total']), 'n' => $r['packets'], 'code' => $r['order']])); }
        catch (PDOException $e) { error_log('[OMS self refund] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
        catch (RuntimeException $e) { flash($e->getMessage(), 'error'); }
    }
    redirect('stall/self_refund.php?code=' . urlencode($code));
}
$o = null; $lines = []; $refd = []; $catOf = [];
if ($code !== '') {
    $o = refund_find_order($pdo, (int)$me['id'], $code);
    if (!$o) flash(t('rf.err_order'), 'error');
    elseif ($o['payment_method'] !== 'cash') { flash(t('rf.err_online'), 'error'); $o = null; }
    else {
        $grp = refund_group_orders($pdo, $o); $lines = refund_group_lines($pdo, $grp);   // a cart of several categories shows as one order
        if (count($grp) > 1) $catOf = array_column($grp, 'category', 'id');
        $o['order_code'] = $grp[0]['order_code']; $o['refund_total'] = array_sum(array_map(fn($x) => (float)$x['refund_total'], $grp));
        $refd = $pdo->query('SELECT item_name, SUM(qty) qty, SUM(amount) amount, MAX(refunded_at) at FROM refunds WHERE order_id IN (' . implode(',', array_map(fn($x) => (int)$x['id'], $grp)) . ') GROUP BY order_id, item_id, item_name ORDER BY MIN(id)')->fetchAll();
    }
}
$nonce = bin2hex(random_bytes(8)); $_SESSION['rf_nonce'] = array_slice(array_merge($_SESSION['rf_nonce'] ?? [], [$nonce]), -20);
$day = so_date($_GET['day'] ?? '') ?: business_date();
$hist = array_filter(refunds_list($pdo, [$sid], $day, $day, (int)$me['id']), fn($r) => (int)$r['order_user'] === (int)$me['id']);
render_header(t('nav.refund'), 'selforder');
render_stall_bar($me, $stall, 'selforder');
echo so_tabs('refund', '');
?>
<div class="page-head">
  <h1 class="page-title"><?= e(t('nav.refund')) ?></h1>
  <form method="get" class="my-tools" autocomplete="off">
    <input type="search" name="code" id="rfCode" class="search" value="<?= e($code) ?>" placeholder="<?= e(t('rf.code_ph')) ?>" maxlength="6" data-upper autocapitalize="characters" spellcheck="false" aria-label="<?= e(t('rf.code_ph')) ?>">
    <button class="btn btn-outline"><?= e(t('rf.find')) ?></button>
    <button type="button" id="btnScan" class="btn btn-primary"><?= e(t('sales.scan')) ?></button>
  </form>
</div>
<p class="muted small"><?= e(t('selfo.rf_note')) ?></p>
<?php if ($o): ?>
<section class="card">
  <div class="order-card-head">
    <div><div class="oc-code mono big"><?= e($o['order_code']) ?></div><div class="muted small"><?= e(fmt_dt(strtotime($o['created_at']))) ?></div></div>
    <div class="oc-badges"><span class="badge b-grey"><?= e(t('pay.cash')) ?></span><?php if ($o['refund_total'] > 0): ?> <span class="badge b-amber"><?= e(t('rf.refunded_so_far', ['amt' => money($o['refund_total'])])) ?></span><?php endif; ?></div>
  </div>
  <?php if ($refd): ?>
  <table class="rtable"><thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.qty')) ?></th><th class="num"><?= e(t('th.amount')) ?></th></tr></thead><tbody>
  <?php foreach ($refd as $r): ?><tr><td class="td-stack" data-label="<?= e(t('th.item')) ?>"><b><?= e($r['item_name']) ?></b> <span class="badge b-green">✔ <?= e(t('status.refunded')) ?></span><div class="muted small"><?= e(fmt_dt(strtotime($r['at']))) ?></div></td><td data-label="<?= e(t('th.qty')) ?>" class="num"><?= (int)$r['qty'] ?></td><td data-label="<?= e(t('th.amount')) ?>" class="num"><?= e(money($r['amount'])) ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>
  <?php if (!$lines): ?><p class="empty"><?= e(t('rf.all_refunded')) ?></p><?php else: ?>
  <form method="post" id="rfForm" action="<?= e(url('stall/self_refund.php')) ?>" autocomplete="off">
    <?= csrf_field() ?><input type="hidden" name="code" value="<?= e($code) ?>"><input type="hidden" name="nonce" value="<?= e($nonce) ?>">
    <table class="rtable">
      <thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.price')) ?></th><th class="num"><?= e(t('th.ordered')) ?></th><th class="num"><?= e(t('rf.refund_qty')) ?></th><th class="num"><?= e(t('th.amount')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($lines as $l): $q = (int)$l['qty']; ?>
        <tr><td data-label="<?= e(t('th.item')) ?>"><b><?= e($l['item_name']) ?></b><?php if ($catOf): ?> <span class="badge b-grey"><?= e(cat_name((string)($catOf[(int)$l['order_id']] ?? ''))) ?></span><?php endif; ?><?php if ((float)$l['pack_charge'] > 0): ?> <span class="badge b-amber">📦 +<?= e(money($l['pack_charge'])) ?></span><div class="muted small"><?= e(t('rf.pack_inc')) ?></div><?php endif; ?></td>
          <td data-label="<?= e(t('th.price')) ?>" class="num"><?= e(money($l['price'])) ?></td>
          <td data-label="<?= e(t('th.ordered')) ?>" class="num"><?= $q ?></td>
          <td data-label="<?= e(t('rf.refund_qty')) ?>" class="num"><input class="note-in" type="number" name="qty[<?= (int)$l['id'] ?>]" data-price="<?= e($l['price']) ?>" data-pack="<?= e($l['pack_charge']) ?>" data-qty="<?= $q ?>" data-del="0" min="0" max="<?= $q ?>" step="1" inputmode="numeric" placeholder="0"></td>
          <td data-label="<?= e(t('th.amount')) ?>" class="num"><span data-amt><?= e(money(0)) ?></span></td></tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr class="grand-row"><td colspan="4"><b><?= e(t('rf.refund_total')) ?></b></td><td class="num"><b id="rfTotal"><?= e(money(0)) ?></b></td></tr>
        <tr id="rfPackRow" hidden><td colspan="4" class="muted small">📦 <?= e(t('rf.pack_in_total')) ?></td><td class="num muted small" id="rfPack"><?= e(money(0)) ?></td></tr></tfoot>
    </table>
    <p id="rfWarn" hidden></p>
    <label class="chk"><input type="checkbox" name="stock_back" value="1" checked> <?= e(t('selfo.rf_back')) ?></label>
    <div class="so-actions"><button class="btn btn-danger btn-lg" id="rfBtn"><?= e(t('rf.give')) ?></button></div>
  </form>
  <?php endif; ?>
</section>
<?php endif; ?>
<section class="card">
  <h2><?= e(t('rf.history')) ?></h2>
  <form method="get" class="day-bar"><label><?= e(t('day.label')) ?> <input type="date" name="day" value="<?= e($day) ?>" max="<?= e(business_date()) ?>" onchange="this.form.submit()"></label><noscript><button class="btn btn-sm"><?= e(t('common.apply')) ?></button></noscript></form>
  <?php render_refunds_table($hist, false, false); ?>
  <p class="muted small"><?= e(t('spr.history_note')) ?></p>
</section>
<div id="scanModal" class="modal" hidden>
  <div class="modal-box">
    <div class="modal-head"><h2><?= e(t('sales.scan_title')) ?></h2><button class="btn btn-ghost btn-sm" data-close><?= e(t('common.close')) ?></button></div>
    <div id="reader" class="reader"></div>
    <p id="scanMsg" class="muted small center"></p>
  </div>
</div>
<?php render_footer(['refund.js'], ['rq' => false, 'rfUrl' => 'stall/self_refund.php'], true); ?>
