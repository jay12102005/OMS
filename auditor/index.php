<?php
// Auditor: picks a stall, sees the stock of every item, types the number he really counted. Partial audit = any items; Full audit = every item needs a number.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['auditor']);
$pdo = db();
$stalls = audit_ready() ? auditor_stalls((int)$me['id']) : [];
$sid = (int)($_GET['stall'] ?? $_POST['stall'] ?? 0);
if (count($stalls) === 1) $sid = (int)$stalls[0]['id'];
$stall = null; foreach ($stalls as $s) if ((int)$s['id'] === $sid) $stall = $s;
$items = $stall ? audit_items_for_stall($pdo, $stall) : [];

if ($stall && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $mode = ($_POST['mode'] ?? '') === 'full' ? 'full' : 'partial';
    $items = audit_items_for_stall($pdo, $stall);   // the stock is read again now: the difference is against the stock at the moment of the audit
    $lines = []; $missing = 0; $bad = false;
    foreach ($items as $it) {
        $raw = trim((string)(($_POST['cnt'] ?? [])[$it['id']] ?? ''));
        if ($raw === '') { $missing++; continue; }
        if (!preg_match('/^\d{1,7}$/', $raw)) { $bad = true; break; }
        $lines[] = [$it, (int)$raw];
    }
    if ($bad) flash(t('au.err_number'), 'error');
    elseif (!$items) flash(t('au.err_noitems'), 'error');
    elseif ($mode === 'full' && $missing > 0) flash(t('au.err_full', ['n' => $missing]), 'error');
    elseif (!$lines) flash(t('au.err_partial'), 'error');
    else {
        $short = 0.0; $excess = 0.0;
        foreach ($lines as [$it, $c]) { $amt = ($c - $it['stock']) * $it['price']; if ($amt < 0) $short += -$amt; else $excess += $amt; }
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO audits (stall_id, event_id, auditor_id, auditor_name, mode, audit_date, n_items, short_amt, excess_amt) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([(int)$stall['id'], (int)$stall['event_id'], (int)$me['id'], $me['name'], $mode, business_date(), count($lines), round($short, 2), round($excess, 2)]);
            $aid = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare('INSERT INTO audit_items (audit_id, item_id, item_name, price, system_qty, counted_qty) VALUES (?,?,?,?,?,?)');
            foreach ($lines as [$it, $c]) $ins->execute([$aid, $it['id'], $it['name'], $it['price'], $it['stock'], $c]);
            $pdo->commit();
            flash(t('au.saved', ['n' => count($lines)]));
            redirect('auditor/report.php?id=' . $aid);
        } catch (PDOException $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS audit] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
    }
}
render_header(t('au.menu'), 'audit');
?>
<div class="page-head"><h1 class="page-title">🔎 <?= e(t('au.menu')) ?></h1></div>
<?php if (!audit_ready()): ?><p class="alert alert-error"><?= e(t('au.sql')) ?></p>
<?php elseif (!$stalls): ?><p class="empty card"><?= e(t('au.no_stalls')) ?></p>
<?php else: ?>
<?php if (count($stalls) > 1): ?>
<form method="get" class="stall-bar"><label><?= e(t('common.stall')) ?>: <select name="stall" onchange="this.form.submit()">
  <option value=""><?= e(t('au.choose_stall')) ?></option>
  <?php foreach ($stalls as $s): ?><option value="<?= (int)$s['id'] ?>" <?= $stall && (int)$s['id'] === (int)$stall['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
</select></label></form>
<?php endif; ?>
<?php if (!$stall): ?><p class="muted"><?= e(t('au.choose_stall')) ?></p>
<?php elseif (!$items): ?><p class="empty card"><?= e(t('au.err_noitems')) ?></p>
<?php else: ?>
<section class="card">
  <h2><?= e($stall['name']) ?> <span class="muted small">· <?= count($items) ?> <?= e(t('au.items')) ?></span></h2>
  <p class="muted small"><?= e(t('au.how')) ?></p>
  <form method="post" id="auForm" autocomplete="off">
    <?= csrf_field() ?><input type="hidden" name="stall" value="<?= (int)$stall['id'] ?>">
    <div class="st-wrap"><table class="rtable audit-tbl">
      <thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.price')) ?></th><th class="num"><?= e(t('au.system')) ?></th><th class="num"><?= e(t('au.your_count')) ?></th><th class="num"><?= e(t('au.diff')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($items as $it): ?>
        <tr data-price="<?= e((string)$it['price']) ?>" data-stock="<?= (int)$it['stock'] ?>">
          <td data-label="<?= e(t('th.item')) ?>"><b><?= e($it['name']) ?></b></td>
          <td data-label="<?= e(t('th.price')) ?>" class="num"><?= e(money($it['price'])) ?></td>
          <td data-label="<?= e(t('au.system')) ?>" class="num"><b><?= (int)$it['stock'] ?></b></td>
          <td data-label="<?= e(t('au.your_count')) ?>" class="num"><input type="number" class="au-in" name="cnt[<?= (int)$it['id'] ?>]" min="0" max="9999999" step="1" inputmode="numeric" placeholder="—"></td>
          <td data-label="<?= e(t('au.diff')) ?>" class="num"><span class="au-diff muted">—</span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr class="grand-row"><td colspan="3"><b id="auSummary"></b></td><td colspan="2" class="num"><b id="auNet"></b></td></tr></tfoot>
    </table></div>
    <div class="so-actions au-actions">
      <button class="btn btn-outline btn-lg" name="mode" value="partial" onclick="return confirm(<?= e(json_encode(t('au.confirm_partial'), JSON_UNESCAPED_UNICODE)) ?>)">☑️ <?= e(t('au.partial')) ?></button>
      <button class="btn btn-primary btn-lg" name="mode" value="full" onclick="return auFull()">✅ <?= e(t('au.full')) ?></button>
    </div>
  </form>
</section>
<script>
(function () {
  var rows = document.querySelectorAll('.audit-tbl tbody tr'), TXT = <?= json_encode(['full_need' => t('au.err_full', ['n' => '{n}']), 'full_ok' => t('au.confirm_full'), 'done' => t('au.counted_n', ['n' => '{n}'])], JSON_UNESCAPED_UNICODE) ?>;
  function money(v) { return <?= json_encode(cur_pre(cur_sym()), JSON_UNESCAPED_UNICODE) ?> + Math.abs(v).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
  function calc() {
    var n = 0, net = 0;
    rows.forEach(function (r) {
      var i = r.querySelector('.au-in'), d = r.querySelector('.au-diff'), v = i.value.trim();
      if (v === '' || !/^\d+$/.test(v)) { d.textContent = '—'; d.className = 'au-diff muted'; return; }
      var diff = parseInt(v, 10) - parseInt(r.getAttribute('data-stock'), 10), amt = diff * parseFloat(r.getAttribute('data-price')); n++; net += amt;
      d.textContent = (diff > 0 ? '+' : '') + diff + ' (' + (amt < 0 ? '−' : amt > 0 ? '+' : '') + money(amt) + ')'; d.className = 'au-diff ' + (diff < 0 ? 'neg' : diff > 0 ? 'pos' : '');
    });
    document.getElementById('auSummary').textContent = TXT.done.replace('{n}', n) + ' / ' + rows.length;
    document.getElementById('auNet').textContent = (net < 0 ? '−' : net > 0 ? '+' : '') + money(net);
  }
  document.querySelectorAll('.au-in').forEach(function (i) { i.addEventListener('input', calc); });
  window.auFull = function () {
    var miss = 0; rows.forEach(function (r) { if (r.querySelector('.au-in').value.trim() === '') miss++; });
    if (miss > 0) { alert(TXT.full_need.replace('{n}', miss)); return false; }
    return confirm(TXT.full_ok);
  };
  calc();
})();
</script>
<?php endif; ?>
<?php endif; ?>
<?php render_footer(); ?>
