<?php
// Manufacturer: Separate order. He orders BOM items (raw materials) directly from the Raw Material Godown Admin; they are added to the same combined list.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/mfg.php';
$me = require_login(['maker']);
$pdo = db(); $items = $hist = [];
if (mfg_ready()) { $q = $pdo->prepare('SELECT * FROM bom_items WHERE event_id = ? AND is_active = 1 ORDER BY ' . code_order_sql('')); $q->execute([ev()]); foreach ($q->fetchAll() as $r) if (isset(bom_cats()[$r['cat_key']])) $items[(int)$r['id']] = $r; }
if (mfg_ready() && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify(); $fresh = mfg_nonce_ok(); $qty = mfg_post_qty($_POST['qty'] ?? []);
    if (!$fresh) flash(t('mfg.err_dup'), 'error');
    elseif ($qty === null) flash(t('mfg.err_qty'), 'error');
    elseif (!$qty) flash(t('mfg.err_empty'), 'error');
    elseif (array_diff_key($qty, $items)) flash(t('mfg.err_item'), 'error');
    else {
        $pdo->beginTransaction();
        try {
            $pdo->prepare("INSERT INTO mfg_orders (event_id, kind, status, created_by, decided_by, decided_at) VALUES (?, 'separate', 'accepted', ?, ?, NOW())")->execute([ev(), (int)$me['id'], (int)$me['id']]); $oid = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare('INSERT INTO mfg_order_items (order_id, bom_item_id, item_name, unit, req_qty, qty) VALUES (?,?,?,?,?,?)'); $nd = $pdo->prepare('INSERT INTO mfg_needs (order_id, line_id, bom_item_id, name, unit, qty) VALUES (?,?,?,?,?,?)');
            foreach ($qty as $id => $v) { $u = bom_final_unit($items[$id]); $ins->execute([$oid, $id, $items[$id]['name'], $u, $v, $v]); $nd->execute([$oid, (int)$pdo->lastInsertId(), $id, $items[$id]['name'], $u, $v]); }
            $pdo->commit(); flash(t('mfg.sep_sent', ['id' => $oid]));
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS mfg separate] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
    }
    redirect('maker/separate.php');
}
if (mfg_ready()) { $hist = mfg_orders($pdo, "o.kind = 'separate'", [], 'o.id DESC', 30); $nonce = mfg_nonce(); }
render_header(t('mfg.separate'), 'mfgs');
?>
<h1 class="page-title"><?= e(t('mfg.separate')) ?></h1>
<?php if (!mfg_ready()): ?><div class="alert alert-error"><?= e(t('mfg.err_sql')) ?></div><?php else: ?>
<section class="card"><h2><?= e(t('mfg.sep_new')) ?></h2>
  <?php if (!$items): ?><p class="empty"><?= e(t('items.empty')) ?></p><?php else: ?>
  <div class="form-row mf-filter"><label class="field grow"><span><?= e(t('mfg.search')) ?></span><input type="search" id="mfS" placeholder="<?= e(t('rcp.search_ph')) ?>" autocomplete="off"></label></div>
  <form method="post" id="mfForm"><?= csrf_field() ?><input type="hidden" name="nonce" value="<?= e($nonce) ?>">
  <table class="rtable" id="mfT"><thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.qty')) ?></th></tr></thead><tbody>
  <?php foreach ($items as $id => $i): ?><tr data-c="" data-n="<?= e($i['name']) ?>" data-b="<?= e($i['barcode']) ?>"><td data-label="<?= e(t('th.item')) ?>"><span class="badge b-blue mono"><?= e($i['barcode']) ?></span> <b><?= e($i['name']) ?></b></td>
    <td data-label="<?= e(t('th.qty')) ?>" class="num"><span class="mf-in"><input type="number" name="qty[<?= $id ?>]" min="0" max="999999" step="0.001" inputmode="decimal" placeholder="0" aria-label="<?= e($i['name'] . ' - ' . t('th.qty')) ?>"> <?= e(bom_unit(bom_final_unit($i))) ?></span></td></tr>
  <?php endforeach; ?></tbody></table>
  <p class="empty" id="mfN" hidden><?= e(t('rcp.none')) ?></p>
  <div class="mf-bar"><span id="mfSum" class="muted" aria-live="polite"></span><button class="btn btn-primary"><?= e(t('mfg.sep_btn')) ?></button></div></form>
  <?php endif; ?>
</section>
<section class="card"><h2><?= e(t('mfg.history')) ?></h2><?php mfg_history($hist); ?></section>
<script>window.MF=<?= json_encode(['n' => t('mfg.picked')], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;</script>
<?php endif; ?>
<?php render_footer(['recipe.js', 'mfg.js']); ?>
