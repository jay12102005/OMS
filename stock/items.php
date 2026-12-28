<?php
// Stock manager: the central stock of every item a stall admin can order (stock-only items and normal items). Stall admins can order only up to this stock.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['stock']);
$pdo = db(); $canAdd = !gd_add_locked();   // Settings > Godown reset: OFF = the Godown admin adds the godown stock himself
$list = "SELECT i.id, i.name, " . item_code_sel() . "i.category, i.stock_only, i.warehouse_stock, " . (pred_ready() ? 'i.stock_prediction' : 'NULL AS stock_prediction') . " FROM items i
         WHERE i.event_id = " . ev() . " AND i.is_active = 1 AND (i.stock_only = 1 OR (" . in_menu_from_today_sql() . " AND (" . off_cats_sql('i.category') . " OR " . dn_event_cats_sql('i.category') . " OR EXISTS (SELECT 1 FROM item_sellers x JOIN users u ON u.id = x.seller_id AND u.is_active = 1 AND u.stall_id IS NOT NULL WHERE x.item_id = i.id)" . (menu_alloc_ready() ? " OR EXISTS (SELECT 1 FROM menu_item_sellers mis JOIN menus mm ON mm.id = mis.menu_id JOIN users u3 ON u3.id = mis.seller_id AND u3.is_active = 1 AND u3.stall_id IS NOT NULL WHERE mis.item_id = i.id AND mm.menu_date >= '" . business_date() . "')" : '') . ")))
         ORDER BY " . code_order_sql();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $a = (string)($_POST['action'] ?? '');
    if ($a === 'cat_tog' && cat_valid((string)($_POST['cat'] ?? ''))) {
        $c = (string)$_POST['cat']; $on = !gd_cat_on($c);
        $ids = array_column($pdo->query("SELECT id FROM items WHERE event_id = " . ev() . " AND category = " . $pdo->quote($c))->fetchAll(), 'id');
        gd_set_cat($c, $on, $ids); flash(t($on ? 'gd.cat_on_done' : 'gd.cat_off_done', ['c' => cat_name($c)]));
    } elseif ($a === 'item_tog') {
        $q = $pdo->prepare('SELECT id, category, name FROM items WHERE id = ? AND event_id = ?'); $q->execute([(int)($_POST['id'] ?? 0), ev()]); $it = $q->fetch();
        if ($it && gd_cat_on((string)$it['category'])) { $on = !gd_item_on((int)$it['id'], (string)$it['category']); gd_set_item((int)$it['id'], $on); flash(t($on ? 'gd.item_on_done' : 'gd.item_off_done', ['n' => $it['name']])); }
    }
    elseif ($a === 'add_stock') {
        $nonce = (string)($_POST['nonce'] ?? ''); $fresh = in_array($nonce, $_SESSION['gda_nonce'] ?? [], true);
        $_SESSION['gda_nonce'] = array_values(array_diff($_SESSION['gda_nonce'] ?? [], [$nonce]));   // one-time key: a double click or a refresh can not add the same stock twice
        $add = []; $bad = false; $okIds = $canAdd ? array_flip(array_map('intval', array_column($pdo->query($list)->fetchAll(), 'id'))) : [];
        foreach ((array)($_POST['add'] ?? []) as $id => $v) { $v = is_string($v) ? trim($v) : 'x'; if ($v === '') continue; if (!preg_match('/^\d{1,6}$/', $v)) { $bad = true; break; } if ((int)$v > 0 && isset($okIds[(int)$id])) $add[(int)$id] = (int)$v; }
        if (!$canAdd) flash(t('gdl.err_locked'), 'error');
        elseif (!$fresh) flash(t('gdl.err_dup'), 'error');
        elseif ($bad) flash(t('so.err_qty'), 'error');
        elseif (!$add) flash(t('so.err_empty'), 'error');
        else {
            ksort($add); $pdo->beginTransaction();
            try {
                $up = $pdo->prepare('UPDATE items SET warehouse_stock = warehouse_stock + ? WHERE id = ? AND event_id = ?');
                foreach ($add as $id => $v) { $up->execute([$v, $id, ev()]); wh_log($pdo, (int)$id, (int)$v, 'in'); }
                $pdo->commit(); flash(t('gdl.added', ['n' => count($add), 'q' => array_sum($add)]));
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS godown add] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
        }
    }
    redirect('stock/items.php');
}

// the godown stock is put in by the super admin (Items page); the stock manager only sees it and dispatches the stall admins' orders from it (he can add to it only when the lock in Settings > Godown reset is OFF)
$items = $pdo->query($list)->fetchAll();
if ($canAdd) { $nonce = bin2hex(random_bytes(8)); $_SESSION['gda_nonce'] = array_slice(array_merge($_SESSION['gda_nonce'] ?? [], [$nonce]), -20); }
render_header(t('nav.stock_items_wh'), 'stockwh');
?>
<h1 class="page-title"><?= e(t('nav.stock_items_wh')) ?></h1>
<section class="card">
  <p class="muted small"><?= e(t($canAdd ? 'gdl.add_note' : 'so.wh_note')) ?></p>
  <?php if ($canAdd && $items): ?><form method="post" id="gdAdd" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="action" value="add_stock"><input type="hidden" name="nonce" value="<?= e($nonce) ?>"></form><?php endif; ?>
  <?php if (!$items): ?><p class="empty"><?= e(t('items.empty')) ?></p><?php else: ?>
  <div>
    <?php foreach (cat_all() as $c): $ci = array_values(array_filter($items, fn($x) => ($x['category'] ?? 'nasta') === $c)); if (!$ci) continue; ?>
    <?php $__on = gd_cat_on($c); ?>
    <h3 class="sub-title gd-head"><span><?= cat_icon($c) ?> <?= e(cat_name($c)) ?> <span class="muted">(<?= count($ci) ?>)</span></span>
      <form method="post" class="gd-sw"><?= csrf_field() ?><input type="hidden" name="action" value="cat_tog"><input type="hidden" name="cat" value="<?= e($c) ?>"><button class="gd-btn <?= $__on ? 'on' : 'off' ?>" title="<?= e(t('gd.cat_hint')) ?>"><i></i><span><?= e(t($__on ? 'gd.on' : 'gd.off')) ?></span></button></form></h3>
    <?php if (!$__on): ?><p class="muted small"><?= e(t('gd.cat_off_note')) ?></p><?php endif; ?>
    <table class="rtable so-table">
      <thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('so.available')) ?></th><th class="num"><?= e(t('items.pred')) ?></th><?php if ($canAdd): ?><th class="num"><?= e(t('gdl.col')) ?></th><?php endif; ?><?php if ($__on): ?><th class="num"><?= e(t('gd.col')) ?></th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($ci as $i): ?>
        <tr>
          <td data-label="<?= e(t('th.item')) ?>"><b><?= e($i['name']) ?></b><?= item_code_tag($i) ?><?= $i['stock_only'] ? ' <span class="badge b-grey">' . e(t('so.stock_only_badge')) . '</span>' : '' ?></td>
          <td data-label="<?= e(t('so.available')) ?>" class="num"><?= number_format((int)$i['warehouse_stock']) ?></td>
          <td data-label="<?= e(t('items.pred')) ?>" class="num"><?= $i['stock_prediction'] === null ? '<span class="muted">–</span>' : number_format((int)$i['stock_prediction']) ?></td>
          <?php if ($canAdd): ?><td data-label="<?= e(t('gdl.col')) ?>" class="num"><input form="gdAdd" class="note-in so-qty" type="number" name="add[<?= (int)$i['id'] ?>]" min="0" max="999999" step="1" inputmode="numeric" placeholder="0" aria-label="<?= e(t('gdl.col') . ' - ' . $i['name']) ?>"></td><?php endif; ?>
          <?php if ($__on): $__io = gd_item_on((int)$i['id'], $c); ?><td data-label="<?= e(t('gd.col')) ?>" class="num"><form method="post" class="gd-sw"><?= csrf_field() ?><input type="hidden" name="action" value="item_tog"><input type="hidden" name="id" value="<?= (int)$i['id'] ?>"><button class="gd-btn sm <?= $__io ? 'on' : 'off' ?>" title="<?= e(t('gd.item_hint')) ?>"><i></i><span><?= e(t($__io ? 'gd.on' : 'gd.off')) ?></span></button></form></td><?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endforeach; ?>
  </div>
  <?php if ($canAdd): ?><div class="so-actions"><button form="gdAdd" class="btn btn-primary btn-lg"><?= e(t('gdl.btn')) ?></button></div><?php endif; ?>
  <?php endif; ?>
</section>
<?php render_footer(); ?>
