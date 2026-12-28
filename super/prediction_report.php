<?php
// Super Admin: Prediction Report = for every item that has a stock prediction (Items page and Stock Items page): prediction count x item price, per category and one grand total.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/cash.php';
require_once __DIR__ . '/../includes/doc_export.php';
$me = require_login(['super_admin']);
$pdo = db();

$byCat = []; $grand = 0.0; $grandQty = 0; $noPrice = 0;
if (pred_ready()) {
    $q = $pdo->prepare('SELECT id, name, category, price, stock_only, stock_prediction FROM items WHERE event_id = ? AND is_active = 1 AND stock_prediction IS NOT NULL AND stock_prediction > 0 ORDER BY ' . code_order_sql(''));
    $q->execute([ev()]);
    foreach ($q->fetchAll() as $r) {
        $qty = (int)$r['stock_prediction']; $price = (float)$r['price']; $amt = round($qty * $price, 2);
        if ($price <= 0) $noPrice++;
        $byCat[$r['category']]['rows'][] = ['name' => $r['name'], 'qty' => $qty, 'price' => $price, 'amt' => $amt, 'stock' => (int)$r['stock_only'] === 1];
        $byCat[$r['category']]['qty'] = ($byCat[$r['category']]['qty'] ?? 0) + $qty;
        $byCat[$r['category']]['amt'] = round(($byCat[$r['category']]['amt'] ?? 0) + $amt, 2);
        $grand = round($grand + $amt, 2); $grandQty += $qty;
    }
}
$cats = array_values(array_filter(cat_all(), fn($c) => !empty($byCat[$c]['rows'])));
foreach (array_keys($byCat) as $c) if (!in_array($c, $cats, true)) $cats[] = $c;   // a category that is no longer listed still counts in the total
$fmt = fn($v) => number_format((float)$v, 2);

if (($f = doc_requested()) !== '') {
    $blocks = [];
    foreach ($cats as $c) {
        $rows = []; foreach ($byCat[$c]['rows'] as $r) $rows[] = [$r['name'], (int)$r['qty'], $fmt($r['price']), $fmt($r['amt'])];
        $rows[] = [t('common.total'), (int)$byCat[$c]['qty'], '', $fmt($byCat[$c]['amt'])];
        $blocks[] = ['title' => cat_name($c), 'head' => [t('th.item'), t('prd.qty'), t('th.price'), t('th.amount')], 'rows' => $rows, 'align' => ['L', 'R', 'R', 'R']];
    }
    $blocks[] = ['title' => t('prd.grand'), 'head' => [t('prd.qty'), t('th.amount')], 'rows' => [[(int)$grandQty, cur_home() . ' ' . $fmt($grand)]], 'align' => ['R', 'R']];
    doc_send($f, t('prd.menu'), '', $blocks, 'prediction-report-' . date('Y-m-d'));
}
render_header(t('prd.menu'), 'predrep');
?>
<div class="page-head"><h1 class="page-title"><?= e(t('prd.title')) ?></h1><?= doc_bar('super/prediction_report.php') ?></div>
<?php if (!pred_ready()): ?>
  <div class="alert alert-error"><?= e(t('prd.sql')) ?></div>
<?php else: ?>
<section class="card">
  <p class="muted small"><?= e(t('prd.note')) ?></p>
  <div class="stats">
    <div class="stat"><div class="stat-label"><?= e(t('prd.qty')) ?></div><div class="stat-value"><?= number_format($grandQty) ?></div></div>
    <div class="stat"><div class="stat-label"><?= e(t('prd.grand')) ?></div><div class="stat-value"><?= e(cur_home()) ?> <?= e($fmt($grand)) ?></div></div>
  </div>
  <?php if ($noPrice > 0): ?><p class="muted small">⚠ <?= e(t('prd.no_price', ['n' => $noPrice])) ?></p><?php endif; ?>
</section>
<?php if (!$cats): ?>
  <section class="card"><p class="empty"><?= e(t('prd.none')) ?></p></section>
<?php else: foreach ($cats as $c): ?>
<section class="card">
  <h2><?= cat_icon($c) ?> <?= e(cat_name($c)) ?> <span class="muted">(<?= count($byCat[$c]['rows']) ?>)</span></h2>
  <table class="rtable">
    <thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('prd.qty')) ?></th><th class="num"><?= e(t('th.price')) ?></th><th class="num"><?= e(t('th.amount')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($byCat[$c]['rows'] as $r): ?>
      <tr>
        <td data-label="<?= e(t('th.item')) ?>"><?= e($r['name']) ?><?= $r['stock'] ? ' <span class="badge b-grey">' . e(t('nav.stock_items')) . '</span>' : '' ?></td>
        <td data-label="<?= e(t('prd.qty')) ?>" class="num"><?= number_format($r['qty']) ?></td>
        <td data-label="<?= e(t('th.price')) ?>" class="num"><?= $r['price'] > 0 ? e($fmt($r['price'])) : '<span class="muted">–</span>' ?></td>
        <td data-label="<?= e(t('th.amount')) ?>" class="num"><b><?= e($fmt($r['amt'])) ?></b></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr><td><b><?= e(t('common.total')) ?></b></td><td class="num"><b><?= number_format($byCat[$c]['qty']) ?></b></td><td></td><td class="num"><b><?= e($fmt($byCat[$c]['amt'])) ?></b></td></tr></tfoot>
  </table>
</section>
<?php endforeach; ?>
<section class="card"><h2><?= e(t('prd.grand')) ?></h2>
  <table class="rtable"><tbody><tr><td><b><?= e(t('prd.qty')) ?></b></td><td class="num"><b><?= number_format($grandQty) ?></b></td></tr>
  <tr><td><b><?= e(t('prd.grand')) ?></b></td><td class="num"><b><?= e(cur_home()) ?> <?= e($fmt($grand)) ?></b></td></tr></tbody></table>
</section>
<?php endif; endif; ?>
<?php render_footer(); ?>
