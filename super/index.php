<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_login(['super_admin']);
$pdo = db();

$valid = fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d) && strtotime($d) !== false;
$from = $valid($_GET['from'] ?? '') ? $_GET['from'] : business_date();
$to   = $valid($_GET['to'] ?? '')   ? $_GET['to']   : business_date();

$stalls = $pdo->query('SELECT * FROM stalls WHERE event_id = ' . ev() . ' ORDER BY type, name')->fetchAll();
$q = $pdo->prepare('SELECT o.stall_id, COUNT(DISTINCT o.id) c, COALESCE(SUM(oi.qty * oi.price), 0) amt,
                           0 sold, COALESCE(SUM((oi.qty - oi.delivered_qty) * oi.price), 0) pend
                    FROM orders o JOIN order_items oi ON oi.order_id = o.id
                    WHERE o.created_at >= DATE_ADD(?, INTERVAL ' . (int)DAY_ROLLOVER_HOUR . ' HOUR) AND o.created_at < DATE_ADD(?, INTERVAL ' . (24 + (int)DAY_ROLLOVER_HOUR) . ' HOUR)' . cat_pick_sql('o.category', '') . ' GROUP BY o.stall_id');
$q->execute([$from, $to]);
$ord = array_column($q->fetchAll(), null, 'stall_id');
// sold = delivered items of the orders taken in each stall (money stays with the stall that took the order), counted on the delivery day
$q = $pdo->prepare('SELECT o.stall_id, COALESCE(SUM(d.qty * oi.price), 0) sold FROM deliveries d JOIN order_items oi ON oi.id = d.order_item_id JOIN orders o ON o.id = oi.order_id
                    WHERE d.delivered_at >= DATE_ADD(?, INTERVAL ' . (int)DAY_ROLLOVER_HOUR . ' HOUR) AND d.delivered_at < DATE_ADD(?, INTERVAL ' . (24 + (int)DAY_ROLLOVER_HOUR) . ' HOUR)' . cat_pick_sql('o.category', '') . ' GROUP BY o.stall_id');
$q->execute([$from, $to]);
foreach ($q->fetchAll() as $r) { $ord[$r['stall_id']] = ($ord[$r['stall_id']] ?? ['c' => 0, 'amt' => 0, 'pend' => 0]); $ord[$r['stall_id']]['sold'] = $r['sold']; }
$q = $pdo->prepare('SELECT stall_id, COALESCE(SUM(total), 0) t FROM cash_entries WHERE entry_date BETWEEN ? AND ?' . cash_cat_sql('cash_entries.category', 'cash_entries.stall_id') . ' GROUP BY stall_id');
$q->execute([$from, $to]);
$cash = array_column($q->fetchAll(), 't', 'stall_id');
$q = $pdo->prepare('SELECT stall_id, COALESCE(SUM(amount), 0) t FROM online_collections WHERE entry_date BETWEEN ? AND ? GROUP BY stall_id');
$q->execute([$from, $to]);
$online = array_column($q->fetchAll(), 't', 'stall_id');
$onlineByCat = [];
$q = $pdo->prepare("SELECT " . (online_cat_ready() ? "COALESCE(category, '')" : "''") . " c, COALESCE(SUM(amount), 0) t FROM online_collections WHERE entry_date BETWEEN ? AND ? AND stall_id IN (SELECT id FROM stalls WHERE event_id = " . (int)ev() . ") GROUP BY c"); $q->execute([$from, $to]);
foreach ($q->fetchAll() as $r) $onlineByCat[(string)$r['c']] = (float)$r['t'];
$tot = ['c' => 0, 'amt' => 0, 'sold' => 0, 'pend' => 0, 'cash' => 0, 'online' => 0];
foreach ($stalls as $s) {
    $tot['online'] += (float)($online[$s['id']] ?? 0);
    $o = $ord[$s['id']] ?? [];
    $tot['c'] += (int)($o['c'] ?? 0); $tot['amt'] += (float)($o['amt'] ?? 0); $tot['sold'] += (float)($o['sold'] ?? 0); $tot['pend'] += (float)($o['pend'] ?? 0); $tot['cash'] += (float)($cash[$s['id']] ?? 0);
}
$crOn = cash_role_on();   // Cash Collection OFF: no cash person numbers on the dashboard
$srOn = seller_role_on();   // Serving OFF: no sold / pending numbers (the orders are the total)
render_header(t('nav.dashboard'), 'dash');
?>
<h1 class="page-title"><?= e(t('nav.dashboard')) ?></h1>
<form method="get" class="card filters">
  <label class="field"><span><?= e(t('rep.from')) ?></span><input type="date" name="from" value="<?= e($from) ?>"></label>
  <label class="field"><span><?= e(t('rep.to')) ?></span><input type="date" name="to" value="<?= e($to) ?>"></label>
  <div class="field-actions"><button class="btn btn-primary"><?= e(t('common.apply')) ?></button></div>
</form>
<?php if (cash_cats_off()): ?><div class="alert alert-info cat-note">ℹ️ <?= e(t('cset.counted', ['cats' => cash_cats_on_names() ?: '—'])) ?> <a href="<?= e(url('super/settings_cats.php')) ?>"><?= e(t('set.cats')) ?></a></div><?php endif; ?>
<div class="stats">
  <div class="stat"><span><?= e(t('rep.total_orders')) ?></span><b><?= $tot['c'] ?></b></div>
  <div class="stat stat-main"><span><?= e(t('dash.ordered_amt')) ?></span><b><?= e(money($tot['amt'])) ?></b></div>
  <?php if ($srOn): ?><div class="stat"><span><?= e(t('dash.sold_amt')) ?></span><b><?= e(money($tot['sold'])) ?></b></div>
  <div class="stat"><span><?= e(t('dash.pending_amt')) ?></span><b><?= e(money($tot['pend'])) ?></b></div><?php endif; ?>
  <?php if ($crOn): ?>
  <div class="stat"><span><?= e(t('dash.cash_collected')) ?></span><b><?= e(money($tot['cash'])) ?></b></div>
  <div class="stat"><span><?= e(t('cash.online_total')) ?></span><b><?= e(money($tot['online'])) ?></b></div>
  <?php if (count($onlineByCat) > 1 || (string)array_key_first($onlineByCat) !== '') { $__sq = $pdo->prepare('SELECT id FROM stalls WHERE event_id = ?'); $__sq->execute([ev()]); $__sids = $__sq->fetchAll(PDO::FETCH_COLUMN); $__lab = []; foreach (array_keys($onlineByCat) as $__c) if ((string)$__c !== '' && cat_valid((string)$__c)) $__lab[(string)$__c] = cgrp_name_any((string)$__c, $__sids); echo online_cat_stats($onlineByCat, $__lab); } ?>
  <?php endif; ?>
</div>
<section class="card">
  <h2><?= e(t('dash.by_stall')) ?></h2>
  <table class="rtable">
    <thead><tr><th><?= e(t('common.stall')) ?></th><th><?= e(t('stall.f_type')) ?></th><th class="num"><?= e(t('th.orders')) ?></th><th class="num"><?= e(t('dash.ordered_amt')) ?></th><?php if ($srOn): ?><th class="num"><?= e(t('dash.sold_amt')) ?></th><th class="num"><?= e(t('dash.pending_amt')) ?></th><?php endif; ?><?php if ($crOn): ?><th class="num"><?= e(t('dash.cash_collected')) ?></th><?php endif; ?><?php if ($crOn): ?><th class="num"><?= e(t('cash.online_total')) ?></th><?php endif; ?><th></th></tr></thead>
    <tbody>
    <?php foreach ($stalls as $s): $o = $ord[$s['id']] ?? []; ?>
      <tr class="<?= $s['is_active'] ? '' : 'row-off' ?>">
        <td data-label="<?= e(t('common.stall')) ?>"><b><?= e($s['name']) ?></b></td>
        <td data-label="<?= e(t('stall.f_type')) ?>"><span class="badge <?= $s['type'] === 'food' ? 'b-amber' : 'b-blue' ?>"><?= e(stall_type_t($s['type'])) ?></span></td>
        <td data-label="<?= e(t('th.orders')) ?>" class="num"><?= (int)($o['c'] ?? 0) ?></td>
        <td data-label="<?= e(t('dash.ordered_amt')) ?>" class="num"><?= e(money($o['amt'] ?? 0, (int)$s['id'])) ?></td>
        <?php if ($srOn): ?><td data-label="<?= e(t('dash.sold_amt')) ?>" class="num"><?= e(money($o['sold'] ?? 0, (int)$s['id'])) ?></td>
        <td data-label="<?= e(t('dash.pending_amt')) ?>" class="num"><?= e(money($o['pend'] ?? 0, (int)$s['id'])) ?></td><?php endif; ?>
        <?php if ($crOn): ?><td data-label="<?= e(t('dash.cash_collected')) ?>" class="num"><b><?= e(money($cash[$s['id']] ?? 0, (int)$s['id'])) ?></b></td>
        <td data-label="<?= e(t('cash.online_total')) ?>" class="num"><b><?= e(money($online[$s['id']] ?? 0, (int)$s['id'])) ?></b></td><?php endif; ?>
        <td class="actions"><?php if ($s['type'] === 'food' && page_can('orders')): ?><a class="btn btn-outline btn-sm" href="<?= e(url('stall/orders.php?stall=' . (int)$s['id'] . '&from=' . $from . '&to=' . $to)) ?>"><?= e(t('nav.orders_report')) ?></a><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php render_footer(); ?>
