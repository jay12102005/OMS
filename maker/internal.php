<?php
// Manufacturer: Internal godown = his own raw material stock. It fills itself: what the Raw Material Godown Admin sends more than needed comes in, what is missing after a Full accept goes out.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/mfg.php';
$me = require_login(['maker']); $pdo = db(); $ok = mfg_int_ready(); $rows = [];
if ($ok) {
    // one row per item: everything that came in (+), everything that was used (-) and what is left
    $q = $pdo->prepare('SELECT i.stock, b.name, b.barcode, b.unit, b.alt_unit, COALESCE(l.plus, 0) AS plus, COALESCE(l.minus, 0) AS minus FROM mfg_internal i JOIN bom_items b ON b.id = i.bom_item_id
        LEFT JOIN (SELECT bom_item_id, SUM(GREATEST(qty, 0)) AS plus, SUM(GREATEST(-qty, 0)) AS minus FROM mfg_internal_log WHERE event_id = ? AND maker_id = ? GROUP BY bom_item_id) l ON l.bom_item_id = i.bom_item_id
        WHERE i.event_id = ? AND i.maker_id = ? ORDER BY ' . code_order_sql('b.')); $q->execute([ev(), (int)$me['id'], ev(), (int)$me['id']]); $rows = $q->fetchAll();
}
render_header(t('mfg.int'), 'mfgi');
?>
<h1 class="page-title"><?= e(t('mfg.int')) ?></h1>
<?php if (!$ok): ?><div class="alert alert-error"><?= e(t('mfg.int_sql')) ?></div><?php else: ?>
<section class="card"><h2><?= e(t('rms.stock')) ?></h2><p class="muted small"><?= e(t('mfg.int_note')) ?></p>
  <?php if (!$rows): ?><p class="empty"><?= e(t('mfg.int_none')) ?></p><?php else: ?>
  <table class="rtable mf-full"><thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('mfg.int_in')) ?></th><th class="num"><?= e(t('mfg.int_out')) ?></th><th class="num"><?= e(t('mfg.int_left')) ?></th></tr></thead><tbody>
  <?php foreach ($rows as $r): $u = ' ' . bom_unit(bom_final_unit($r)); $v = fn($n, $sg, $c) => (float)$n > 0.0004 ? '<span class="' . $c . '">' . $sg . e(mfg_q($n) . $u) . '</span>' : '<span class="muted">—</span>'; ?><tr><td data-label="<?= e(t('th.item')) ?>"><span><span class="badge b-blue mono"><?= e($r['barcode']) ?></span> <b><?= e($r['name']) ?></b></span></td><td data-label="<?= e(t('mfg.int_in')) ?>" class="num"><?= $v($r['plus'], '+', 'mf-plus') ?></td><td data-label="<?= e(t('mfg.int_out')) ?>" class="num"><?= $v($r['minus'], '−', 'mf-low') ?></td><td data-label="<?= e(t('mfg.int_left')) ?>" class="num"><span><b class="mf-tot"><?= e(mfg_q($r['stock'])) ?></b><?= e($u) ?></span></td></tr><?php endforeach; ?></tbody></table><?php endif; ?></section>
<?php endif; ?>
<?php render_footer(); ?>
