<?php
// Super admin: Godown reset report = per category and item: godown stock, given to the stall, added by the stall admin, sold, returned to the godown, left in the stall.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['super_admin']);
$pdo = db(); $ready = gdr_ready() && carry_ready();
$day = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['day'] ?? '')) ? (string)$_GET['day'] : business_date();
$stalls = $pdo->query("SELECT id, name FROM stalls WHERE event_id = " . ev() . " ORDER BY name")->fetchAll(); $sid = (int)($_GET['stall'] ?? 0);
$byCat = []; $zeros = []; $days = [];
if ($ready) {
    $days = array_column($pdo->query("SELECT DISTINCT day FROM gdr_log WHERE event_id = " . ev() . " ORDER BY day DESC LIMIT 60")->fetchAll(), 'day');
    $fig = gdr_figures($pdo, $day);
    $ret = []; $own = []; $q = $pdo->prepare("SELECT stall_id, item_id, SUM(qty) q, SUM(own) o FROM gdr_log WHERE event_id = ? AND day = ? AND kind = 'return' GROUP BY stall_id, item_id"); $q->execute([ev(), $day]);
    foreach ($q->fetchAll() as $r) { $ret[(int)$r['stall_id']][(int)$r['item_id']] = (int)$r['q']; $own[(int)$r['stall_id']][(int)$r['item_id']] = (int)$r['o']; }
    $items = $pdo->query("SELECT id, name, category, warehouse_stock FROM items WHERE event_id = " . ev() . " AND carry_forward = 0 AND stock_only = 0 AND is_active = 1 ORDER BY " . code_order_sql(''))->fetchAll();
    $left = []; foreach ($pdo->query("SELECT si.stall_id, si.item_id, si.stock FROM stall_items si JOIN items i ON i.id = si.item_id WHERE i.event_id = " . ev())->fetchAll() as $r) $left[(int)$r['stall_id']][(int)$r['item_id']] = (int)$r['stock'];
    foreach ($items as $i) {
        $g = $a = $s = $rt = $l = $ow = 0; $iid = (int)$i['id'];
        foreach ($stalls as $st) { $x = (int)$st['id']; if ($sid && $sid !== $x) continue;
            $g += $fig[$x][$iid]['given'] ?? 0; $a += $fig[$x][$iid]['added'] ?? 0; $s += $fig[$x][$iid]['sold'] ?? 0; $rt += $ret[$x][$iid] ?? 0; $ow += $own[$x][$iid] ?? 0; $l += $left[$x][$iid] ?? 0; }
        if (!($g || $a || $s || $rt || $ow)) continue;
        $byCat[$i['category']][] = ['name' => $i['name'], 'wh' => (int)$i['warehouse_stock'], 'g' => $g, 'a' => $a, 's' => $s, 'r' => $rt, 'o' => $ow, 'l' => $l];
    }
    $zq = $pdo->prepare("SELECT l.*, u.name AS by_name FROM gdr_log l LEFT JOIN users u ON u.id = l.by_user WHERE l.event_id = ? AND l.day = ? AND l.kind = 'zero' ORDER BY l.id DESC"); $zq->execute([ev(), $day]); $zeros = $zq->fetchAll();
}
render_header(t('gdr.menu'), 'gdrrep');
?>
<h1 class="page-title">↩️ <?= e(t('gdr.menu')) ?> <span class="muted small">· <?= e(fmt_date(strtotime($day))) ?></span></h1>
<?php if (!$ready): ?><section class="card"><p class="empty"><?= e(t('cset.err_sql')) ?> (upgrade.sql 77)</p></section><?php else: ?>
<form method="get" class="card filters">
  <label class="field"><span><?= e(t('gdr.date')) ?></span><input type="date" name="day" value="<?= e($day) ?>" onchange="this.form.submit()"></label>
  <label class="field"><span><?= e(t('common.stall')) ?></span><select name="stall" onchange="this.form.submit()"><option value="0"><?= e(t('common.all')) ?></option><?php foreach ($stalls as $st): ?><option value="<?= (int)$st['id'] ?>" <?= $sid === (int)$st['id'] ? 'selected' : '' ?>><?= e($st['name']) ?></option><?php endforeach; ?></select></label>
  <noscript><div class="field-actions"><button class="btn btn-primary"><?= e(t('common.apply')) ?></button></div></noscript>
</form>
<section class="card">
  <p class="muted small"><?= e(t('gdr.rep_note')) ?></p>
  <?php if (!$byCat): ?><p class="empty"><?= e(t('gdr.rep_empty')) ?></p><?php endif; ?>
  <?php foreach (cat_all() as $c): if (empty($byCat[$c])) continue; $rows = $byCat[$c]; ?>
  <details class="so-cat card-lite" open>
    <summary class="sub-title"><span><?= cat_icon($c) ?> <?= e(cat_name($c)) ?> <span class="muted">(<?= count($rows) ?>)</span></span></summary>
    <div class="st-wrap"><table class="rtable flow-table">
      <thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('gdr.c_godown')) ?></th><th class="num"><?= e(t('gdr.c_given')) ?></th><th class="num"><?= e(t('gdr.c_added')) ?></th><th class="num"><?= e(t('gdr.c_sold')) ?></th><th class="num"><?= e(t('gdr.c_ret')) ?></th><th class="num"><?= e(t('gdr.c_own')) ?></th><th class="num"><?= e(t('gdr.c_left')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?><tr><td data-label="<?= e(t('th.item')) ?>"><b><?= e($r['name']) ?></b></td>
        <td data-label="<?= e(t('gdr.c_godown')) ?>" class="num"><?= number_format($r['wh']) ?></td><td data-label="<?= e(t('gdr.c_given')) ?>" class="num"><?= number_format($r['g']) ?></td>
        <td data-label="<?= e(t('gdr.c_added')) ?>" class="num"><?= number_format($r['a']) ?></td><td data-label="<?= e(t('gdr.c_sold')) ?>" class="num"><?= number_format($r['s']) ?></td>
        <td data-label="<?= e(t('gdr.c_ret')) ?>" class="num"><?= number_format($r['r']) ?></td><td data-label="<?= e(t('gdr.c_own')) ?>" class="num"><?= number_format($r['o']) ?></td><td data-label="<?= e(t('gdr.c_left')) ?>" class="num"><?= number_format($r['l']) ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
  </details>
  <?php endforeach; ?>
</section>
<?php if ($zeros): ?><section class="card"><h2>🧹 <?= e(t('gdr.zero_title')) ?></h2>
  <table class="rtable"><thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('gdr.c_was')) ?></th><th><?= e(t('gd.by')) ?></th></tr></thead><tbody>
  <?php foreach ($zeros as $z): ?><tr><td data-label="<?= e(t('th.item')) ?>"><?= e($z['item_name']) ?></td><td data-label="<?= e(t('gdr.c_was')) ?>" class="num"><?= number_format((int)$z['qty']) ?></td><td data-label="<?= e(t('gd.by')) ?>"><?= e($z['by_name'] ?? '') ?> <small class="muted"><?= e(fmt_dt(strtotime($z['created_at']))) ?></small></td></tr><?php endforeach; ?>
  </tbody></table></section><?php endif; ?>
<?php endif; ?>
<?php render_footer(); ?>
