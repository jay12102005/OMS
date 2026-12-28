<?php
// Raw Material Godown Admin: Raw material stock. He adds the stock that came in and sets the reminder quantity of every BOM item; Dispatch takes the sent quantity out of this stock.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/raw_entry.php';
$me = require_login(['mgodown']); $pdo = db(); $ok = mfg_stock_ready();
if ($ok && $_SERVER['REQUEST_METHOD'] === 'POST') mfg_stock_post($pdo, $me, 'mgodown/stock.php');
$rows = $ok ? mfg_stock_rows($pdo) : []; $log = [];
if ($ok) { $q = $pdo->prepare('SELECT l.*, b.name, b.unit, b.alt_unit, u.name AS by_name' . (raw_ready() ? ', (SELECT g.kind FROM raw_entries g WHERE g.id = l.entry_id)' : ', NULL') . ' AS ekind FROM mfg_stock_log l JOIN bom_items b ON b.id = l.bom_item_id LEFT JOIN users u ON u.id = l.user_id WHERE l.event_id = ? ORDER BY l.id DESC LIMIT 50'); $q->execute([ev()]); $log = $q->fetchAll(); }
render_header(t('rms.menu'), 'rms');
?>
<h1 class="page-title"><?= e(t('rms.menu')) ?></h1>
<?php if (!$ok): ?><div class="alert alert-error"><?= e(t('rms.err_sql')) ?></div><?php else: ?>
<section class="card"><h2><?= e(t('rms.title')) ?></h2><p class="muted small"><?= e(t('rms.note')) ?></p>
  <?php if (!$rows): ?><p class="empty"><?= e(t('mfg.none')) ?></p><?php else: mfg_stock_form($rows, mfg_waiting($pdo, mfg_link_sql((int)$me['id'])), true); endif; ?></section>
<section class="card"><h2><?= e(t('rms.log')) ?></h2>
  <?php if (!$log): ?><p class="empty"><?= e(t('mfg.none')) ?></p><?php else: ?>
  <table class="rtable mf-full"><thead><tr><th><?= e(t('rms.when')) ?></th><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.qty')) ?></th><th><?= e(t('gd.by')) ?></th></tr></thead><tbody>
  <?php foreach ($log as $l): $p = (float)$l['qty'] > 0; ?><tr><td data-label="<?= e(t('rms.when')) ?>"><?= e(fmt_dt(strtotime($l['created_at']))) ?></td><td data-label="<?= e(t('th.item')) ?>"><b><?= e($l['name']) ?></b></td><td data-label="<?= e(t('th.qty')) ?>" class="num"><span class="<?= $p ? 'mf-plus' : 'mf-low' ?>"><?= $p ? '+' : '−' ?><?= e(mfg_q(abs((float)$l['qty'])) . ' ' . bom_unit(bom_final_unit($l))) ?></span><?php if (isset($l['cost_price'])): ?> <span class="muted small">× <?= e(mfg_price((float)$l['cost_price'])) ?></span><?php endif; ?></td><td data-label="<?= e(t('gd.by')) ?>"><?= e($l['by_name'] ?? '—') ?><?php if ($l['dispatch_id'] !== null): ?> · <?= e(t('mfg.dispatch_no', ['id' => (int)$l['dispatch_id']])) ?><?php elseif ($l['ekind'] !== null): ?> · <?= e(t('raw.' . $l['ekind'])) ?><?php endif; ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?></section>
<?php endif; ?>
<?php render_footer(['recipe.js', 'mfg.js']); ?>
