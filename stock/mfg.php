<?php
// Godown Admin: Manufacture order (Settings > Other setting ON). He types only the quantity of an item (= its recipe's main item); the Manufacturer accepts it.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/mfg.php';
$me = require_login(['stock']);
if (!mfg_on()) redirect('stock/index.php');
$pdo = db(); $rec = mfg_recipes($pdo);
$items = mfg_order_items($pdo); if (mfg_pack_item_ready()) $items = array_intersect_key($items, mfg_recipe_items($pdo));   // items without a recipe are on the page Direct packaging
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify(); $fresh = mfg_nonce_ok(); $qty = mfg_post_qty($_POST['qty'] ?? []);
    if (!$fresh) flash(t('mfg.err_dup'), 'error');
    elseif ($qty === null) flash(t('mfg.err_qty'), 'error');
    elseif (!$qty) flash(t('mfg.err_empty'), 'error');
    elseif (array_diff_key($qty, $items) || array_diff_key($qty, $rec)) flash(t('mfg.err_recipe'), 'error');
    else {
        $pdo->beginTransaction();
        try {
            $pdo->prepare("INSERT INTO mfg_orders (event_id, kind, status, created_by) VALUES (?, 'order', 'pending', ?)")->execute([ev(), (int)$me['id']]); $oid = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare('INSERT INTO mfg_order_items (order_id, item_id, item_name, unit, req_qty, qty) VALUES (?,?,?,?,?,?)');
            $un = mfg_note_ready() ? $pdo->prepare('UPDATE mfg_order_items SET note = ? WHERE id = ?') : null;
            foreach ($qty as $id => $v) { $ins->execute([$oid, $id, $items[$id]['name'], $rec[$id]['unit'], $v, $v]); if ($un && ($n = mfg_note_clean($_POST['note'][$id] ?? '')) !== null) $un->execute([$n, (int)$pdo->lastInsertId()]); }
            $pdo->commit(); flash(t('mfg.sent', ['id' => $oid]));
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS mfg order] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
    }
    redirect('stock/mfg.php');
}
$nr = mfg_note_ready(); $nonce = mfg_nonce(); $hist = mfg_orders($pdo, "o.kind = 'order'", [], 'o.id DESC', 30);
uasort($items, fn($a, $b) => (int)isset($rec[(int)$b['id']]) <=> (int)isset($rec[(int)$a['id']]));   // items with a recipe first
render_header(t('mfg.menu'), 'mfgo');
?>
<h1 class="page-title"><?= e(t('mfg.menu')) ?></h1>
<section class="card">
  <h2><?= e(t('mfg.new')) ?></h2>
  <p class="muted small"><?= e(t('mfg.qty_note')) ?></p>
  <div class="form-row mf-filter"><label class="field grow"><span><?= e(t('mfg.search')) ?></span><input type="search" id="mfS" placeholder="<?= e(t('rcp.search_ph')) ?>" autocomplete="off"></label>
    <label class="field"><span><?= e(t('cat.category')) ?></span><select id="mfC"><option value=""><?= e(t('common.all')) ?></option><?php foreach (cat_all() as $c): ?><option value="<?= e($c) ?>"><?= e(cat_name($c)) ?></option><?php endforeach; ?></select></label></div>
  <form method="post" id="mfForm"><?= csrf_field() ?><input type="hidden" name="nonce" value="<?= e($nonce) ?>">
  <table class="rtable" id="mfT"><thead><tr><th><?= e(t('th.item')) ?></th><th><?= e(t('cat.category')) ?></th><th><?= e(t('rcp.main')) ?></th><th class="num"><?= e(t('th.qty')) ?></th><?php if ($nr): ?><th><?= e(t('mfg.note')) ?></th><?php endif; ?></tr></thead><tbody>
  <?php foreach ($items as $id => $i): $r = $rec[$id] ?? null; ?>
    <tr data-c="<?= e($i['category']) ?>" data-n="<?= e($i['name']) ?>" data-b="<?= e((string)$i['barcode']) ?>">
      <td data-label="<?= e(t('th.item')) ?>"><?php if ((string)$i['barcode'] !== ''): ?><span class="badge b-blue mono"><?= e($i['barcode']) ?></span> <?php endif; ?><b><?= e($i['name']) ?></b></td>
      <td data-label="<?= e(t('cat.category')) ?>"><?= e(cat_name((string)$i['category'])) ?></td>
      <td data-label="<?= e(t('rcp.main')) ?>"><?= $r ? e($r['main_name']) : '<span class="badge b-grey">' . e(t('mfg.no_recipe')) . '</span>' ?></td>
      <td data-label="<?= e(t('th.qty')) ?>" class="num"><?php if ($r): ?><span class="mf-in"><input type="number" name="qty[<?= $id ?>]" min="0" max="999999" step="0.001" inputmode="decimal" placeholder="0" aria-label="<?= e($i['name'] . ' - ' . t('th.qty')) ?>"> <?= e(bom_unit($r['unit'])) ?></span><?php else: ?><span class="muted">—</span><?php endif; ?></td>
      <?php if ($nr): ?><td data-label="<?= e(t('mfg.note')) ?>"><?php if ($r): ?><input type="text" class="mf-note" name="note[<?= $id ?>]" maxlength="300" data-nosum placeholder="<?= e(t('mfg.note_ph')) ?>" autocomplete="off" aria-label="<?= e($i['name'] . ' - ' . t('mfg.note')) ?>"><?php endif; ?></td><?php endif; ?>
    </tr>
  <?php endforeach; ?></tbody></table>
  <p class="empty" id="mfN" hidden><?= e(t('rcp.none')) ?></p>
  <div class="mf-bar"><span id="mfSum" class="muted" aria-live="polite"></span><button class="btn btn-primary"><?= e(t('mfg.send')) ?></button></div></form>
</section>
<section class="card"><h2><?= e(t('mfg.history')) ?></h2><?php mfg_history($hist); ?></section>
<script>window.MF=<?= json_encode(['n' => t('mfg.picked')], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;</script>
<?php render_footer(['recipe.js', 'mfg.js']); ?>
