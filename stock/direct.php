<?php
// Godown Admin: Direct packaging (same setting as Manufacture order). Items WITHOUT a recipe: the order goes straight to the Packaging Admin (no Manufacturer, no raw material); what is packed there comes into the godown stock.
// mfg_orders: kind 'direct', status 'waiting' -> 'packing' (accepted by the Packaging Admin) or 'rejected' / 'cancelled'; the Manufacturer and the Raw Material Godown Admin never see it.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/mfg.php';
$me = require_login(['stock']);
if (!mfg_on()) redirect('stock/index.php');
$pdo = db(); $ok = mfg_pack_item_ready(); $items = $ok ? array_diff_key(mfg_order_items($pdo), mfg_recipe_items($pdo)) : [];
if ($ok && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (($_POST['do'] ?? '') === 'cancel') {   // only while nothing is packed
        $id = (int)($_POST['id'] ?? 0); $q = $pdo->prepare("UPDATE mfg_orders o SET o.status = 'cancelled', o.reject_by = ?, o.reject_at = NOW() WHERE o.id = ? AND o.event_id = ? AND " . MFG_TO_PACK_D); $q->execute([(int)$me['id'], $id, ev()]);
        if ($q->rowCount() === 1) flash(t('dpk.cancelled', ['id' => $id])); else flash(t('dpk.err_cancel', ['id' => $id]), 'error');
        redirect('stock/direct.php');
    }
    $id = (int)($_POST['item'] ?? 0);   // Place order of ONE item, without quantity: the Packaging Admin types what is packed
    if (!isset($items[$id])) flash(t('dpk.err_item'), 'error');
    else {
        $pdo->beginTransaction();
        try {
            $u = (int)$me['id']; $pdo->prepare('SELECT id FROM items WHERE id = ? FOR UPDATE')->execute([$id]);   // a double click waits here and then finds the first order
            if (isset(mfg_direct_open($pdo)[$id])) { $pdo->rollBack(); flash(t('dpk.err_open', ['name' => $items[$id]['name']]), 'error'); }
            else {
                $pdo->prepare("INSERT INTO mfg_orders (event_id, kind, status, created_by) VALUES (?, 'direct', 'waiting', ?)")->execute([ev(), $u]); $oid = (int)$pdo->lastInsertId();
                $pdo->prepare("INSERT INTO mfg_order_items (order_id, item_id, item_name, unit, req_qty, qty) VALUES (?,?,?,?,0,0)")->execute([$oid, $id, $items[$id]['name'], is_book() ? 'pcs' : 'kg']);   /* Book stall: no weight, counted in pieces */
                $pdo->commit(); flash(t('dpk.sent', ['id' => $oid]));
            }
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS direct packing] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
    }
    redirect('stock/direct.php' . (isset($items[$id]) ? '#i' . $id : ''));   // the page stays at this item
}
$hist = $ok ? mfg_orders($pdo, "o.kind = 'direct'", [], 'o.id DESC', 30) : []; $packs = mfg_packs($pdo, array_keys($hist)); $code = []; $wait = $ok ? mfg_direct_open($pdo) : [];
$ids = []; foreach ($packs as $rows) foreach ($rows as $r) if ($r['item_id'] !== null) $ids[] = (int)$r['item_id'];
if ($ids) foreach ($pdo->query('SELECT id, name, barcode FROM items WHERE id IN (' . implode(',', array_unique($ids)) . ')')->fetchAll() as $r) $code[(int)$r['id']] = trim((string)$r['barcode']) !== '' ? $r['barcode'] : $r['name'];
render_header(t('dpk.title'), 'mfgd');
?>
<h1 class="page-title"><?= e(t('dpk.title')) ?></h1>
<?php if (!$ok): ?><div class="alert alert-error"><?= e(t(mfg_pack_ready() ? 'pack.err_sql97' : 'pack.err_sql')) ?></div><?php else: ?>
<section class="card">
  <h2><?= e(t('mfg.new')) ?></h2>
  <p class="muted small"><?= e(t('dpk.note')) ?></p>
  <div class="form-row mf-filter"><label class="field grow"><span><?= e(t('mfg.search')) ?></span><input type="search" id="mfS" placeholder="<?= e(t('rcp.search_ph')) ?>" autocomplete="off"></label>
    <label class="field"><span><?= e(t('cat.category')) ?></span><select id="mfC"><option value=""><?= e(t('common.all')) ?></option><?php foreach (cat_all() as $c): ?><option value="<?= e($c) ?>"><?= e(cat_name($c)) ?></option><?php endforeach; ?></select></label></div>
  <form method="post" id="mfForm"><?= csrf_field() ?>
  <table class="rtable" id="mfT"><thead><tr><th><?= e(t('th.item')) ?></th><th><?= e(t('cat.category')) ?></th><th></th></tr></thead><tbody>
  <?php foreach ($items as $id => $i): ?>
    <tr id="i<?= $id ?>" class="mf-dir" data-c="<?= e($i['category']) ?>" data-n="<?= e($i['name']) ?>" data-b="<?= e((string)$i['barcode']) ?>">
      <td data-label="<?= e(t('th.item')) ?>"><?php if ((string)$i['barcode'] !== ''): ?><span class="badge b-blue mono"><?= e($i['barcode']) ?></span> <?php endif; ?><b><?= e($i['name']) ?></b></td>
      <td data-label="<?= e(t('cat.category')) ?>"><?= e(cat_name((string)$i['category'])) ?></td>
      <td class="num mf-one"><?php if (isset($wait[$id])): ?><span class="badge <?= $wait[$id]['status'] === 'waiting' ? 'b-amber' : 'b-blue' ?>"><?= e(t($wait[$id]['status'] === 'waiting' ? 'mfg.st_pending' : 'pack.st')) ?> · #<?= (int)$wait[$id]['id'] ?></span><?php else: ?><button class="btn btn-primary btn-sm" name="item" value="<?= $id ?>" aria-label="<?= e($i['name'] . ' - ' . t('dpk.send')) ?>"><?= e(t('dpk.send')) ?></button><?php endif; ?></td>
    </tr>
  <?php endforeach; ?></tbody></table>
  <p class="empty" id="mfN" hidden><?= e(t('rcp.none')) ?></p>
  </form>
</section>
<section class="card"><h2><?= e(t('mfg.history')) ?></h2>
<?php if (!$hist): ?><p class="empty"><?= e(t('mfg.none')) ?></p><?php endif; foreach ($hist as $o): $id = (int)$o['id']; $pk = false; foreach ($o['lines'] as $l) if (!empty($packs[(int)$l['id']])) $pk = true; $off = in_array($o['status'], ['cancelled', 'rejected'], true); [$bc, $bk] = $pk ? ['b-green', 'dpk.st_packed'] : (['cancelled' => ['b-red', 'dpk.st_cancelled'], 'rejected' => ['b-red', 'mfg.st_rejected'], 'waiting' => ['b-amber', 'mfg.st_pending']][$o['status']] ?? ['b-blue', 'pack.st']); ?>
<div class="mf-card"><div class="mf-head"><b>#<?= $id ?></b> <span class="badge <?= $bc ?>"><?= e(t($bk)) ?></span> <span class="muted small"><?= e($o['by_name'] ?? '—') ?> · <?= e(fmt_dt(strtotime($o['created_at']))) ?><?php if ($o['status'] === 'rejected'): ?> → <?= e($o['rej_name'] ?? '—') ?> · <?= e(fmt_dt(strtotime($o['reject_at']))) ?><?php endif; ?></span></div>
  <div class="rcp-sheets"><?php foreach ($o['lines'] as $l): ?><div><?php if ((float)$l['qty'] > 0) mfg_line_sheet($o, $l); else echo '<b>' . e($l['item_name']) . '</b>'; if (!empty($packs[(int)$l['id']])): ?><p class="mf-chg small"><?php foreach ($packs[(int)$l['id']] as $r): ?><span class="rcp-chip"><?= e($code[(int)$r['item_id']] ?? '—') ?> · <?= e(mfg_q($r['size']) . ' ' . mfg_pack_unit($l['unit'])[0]) ?> × <b><?= number_format((int)$r['packets']) ?></b></span> <?php endforeach; ?></p><?php endif; ?></div><?php endforeach; ?></div>
  <?php if (!$off && !$pk): ?><form method="post" class="field-actions mf-chg"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><button class="btn btn-outline btn-sm" name="do" value="cancel" onclick="return confirm(<?= e(json_encode(t('dpk.confirm_cancel', ['id' => $id]), JSON_UNESCAPED_UNICODE)) ?>)"><?= e(t('dpk.cancel')) ?></button></form><?php endif; ?></div>
<?php endforeach; ?></section>
<?php endif; ?>
<?php render_footer($ok ? ['recipe.js', 'mfg.js'] : []); ?>
