<?php
// Raw Material Godown Admin: Arrival purchase. Every BOM item whose stock is equal to or below its reminder quantity; when the purchase arrives he types it here, and the item leaves the list as soon as its stock is above the reminder.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/mfg.php';
$me = require_login(['mgodown']); $pdo = db(); $ok = mfg_stock_ready();
if ($ok && $_SERVER['REQUEST_METHOD'] === 'POST') mfg_stock_post($pdo, $me, 'mgodown/arrival.php');
$rows = $ok ? mfg_stock_rows($pdo, true) : [];
render_header(t('rms.arrival'), 'rma');
?>
<h1 class="page-title"><?= e(t('rms.arrival')) ?></h1>
<?php if (!$ok): ?><div class="alert alert-error"><?= e(t('rms.err_sql')) ?></div><?php else: ?>
<section class="card"><h2><?= e(t('rms.arr_title')) ?> <span class="muted">(<?= count($rows) ?>)</span></h2><p class="muted small"><?= e(t('rms.arr_note')) ?></p>
  <?php if (!$rows): ?><p class="empty"><?= e(t('rms.arr_none')) ?></p><?php else: mfg_stock_form($rows, mfg_waiting($pdo, mfg_link_sql((int)$me['id'])), false); endif; ?></section>
<?php endif; ?>
<?php render_footer(['recipe.js', 'mfg.js']); ?>
