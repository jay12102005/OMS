<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/items.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['stall_admin', 'super_admin']);
$stall = stall_ctx($me);
$sid = (int)$stall['id'];
$pdo = db();
$self = 'stall/stock_return.php' . ($me['role'] === 'super_admin' ? '?stall=' . $sid : '');
$ready = sr_ready();

// the same items as on the Stock Order page (of the categories of this stall)
$st = $pdo->prepare(stock_order_items_sql(false, (int)$sid)); $st->execute([$sid, $sid, $sid, $sid]);
$stallCats = stall_cats($sid);
$items = array_values(array_filter($st->fetchAll(), fn($x) => in_array($x['category'] ?? 'nasta', $stallCats, true)));

$dready = dmg_ready();
if ($dready && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'damage') {   // DAMAGE RETURN: the packets leave the stall stock now; the super admin approves or rejects
    csrf_verify();
    $byId = array_column($items, null, 'id'); $lines = [];
    foreach ((array)($_POST['dqty'] ?? []) as $id => $q) {
        $id = (int)$id; $q = trim((string)$q);
        if ($q === '' || !isset($byId[$id])) continue;
        if (!preg_match('/^\d{1,6}$/', $q)) { $lines = null; break; }
        if ((int)$q > 0) $lines[$id] = (int)$q;
    }
    if ($lines === null) flash(t('so.err_qty'), 'error');
    elseif (!$lines) flash(t('dmg.err_empty'), 'error');
    else {
        $pdo->beginTransaction();
        try {
            ksort($lines);
            $take = $pdo->prepare('UPDATE stall_items SET stock = stock - ? WHERE item_id = ? AND stall_id = ? AND stock >= ?');
            foreach ($lines as $id => $q) {
                stall_free_guard($pdo, $sid, (int)$id, (int)$q, (string)$byId[$id]['name']);
                $take->execute([$q, $id, $sid, $q]);
                if ($take->rowCount() !== 1) {
                    $left = $pdo->prepare('SELECT stock FROM stall_items WHERE item_id = ? AND stall_id = ?'); $left->execute([$id, $sid]); $left = (int)$left->fetchColumn();
                    throw new RuntimeException($left < 1 ? t('sr.err_none', ['name' => $byId[$id]['name']]) : t('sr.err_only', ['name' => $byId[$id]['name'], 'n' => $left]));
                }
            }
            $pdo->prepare('INSERT INTO damage_returns (stall_id, created_by) VALUES (?,?)')->execute([$sid, $me['id']]);
            $rid = (int)$pdo->lastInsertId();
            $hp = dmg_price_col();
            $ins = $pdo->prepare('INSERT INTO damage_return_items (return_id, item_id, item_name, qty' . ($hp ? ', price' : '') . ') VALUES (?,?,?,?' . ($hp ? ',?' : '') . ')');
            foreach ($lines as $id => $q) $ins->execute($hp ? [$rid, $id, $byId[$id]['name'], $q, (float)($byId[$id]['price'] ?? 0)] : [$rid, $id, $byId[$id]['name'], $q]);   // the price is kept with the line
            $pdo->commit();
            flash(t('dmg.placed', ['id' => seq_no('damage_returns', $rid)]));
        } catch (RuntimeException $e) { $pdo->rollBack(); flash($e->getMessage(), 'error');
        } catch (Throwable $e) { $pdo->rollBack(); error_log('[OMS damage return] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
    }
    redirect($self . (strpos($self, '?') === false ? '?' : '&') . 'dmg=1#damage');
}
if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $byId = array_column($items, null, 'id');
    $lines = [];
    foreach ((array)($_POST['qty'] ?? []) as $id => $q) {
        $id = (int)$id; $q = trim((string)$q);
        if ($q === '' || !isset($byId[$id])) continue;
        if (!preg_match('/^\d{1,6}$/', $q)) { $lines = null; break; }
        if ((int)$q > 0) $lines[$id] = (int)$q;
    }
    if ($lines === null) flash(t('so.err_qty'), 'error');
    elseif (!$lines) flash(t('sr.err_empty'), 'error');
    else {
        $pdo->beginTransaction();
        try {
            // the stock leaves the stall right now (it cannot be sold meanwhile); not enough stock => whole request refused
            ksort($lines);
            $take = $pdo->prepare('UPDATE stall_items SET stock = stock - ? WHERE item_id = ? AND stall_id = ? AND stock >= ?');
            foreach ($lines as $id => $q) {
                stall_free_guard($pdo, $sid, (int)$id, (int)$q, (string)$byId[$id]['name']);
                $take->execute([$q, $id, $sid, $q]);
                if ($take->rowCount() !== 1) {
                    $left = $pdo->prepare('SELECT stock FROM stall_items WHERE item_id = ? AND stall_id = ?'); $left->execute([$id, $sid]); $left = (int)$left->fetchColumn();
                    throw new RuntimeException($left < 1 ? t('sr.err_none', ['name' => $byId[$id]['name']]) : t('sr.err_only', ['name' => $byId[$id]['name'], 'n' => $left]));
                }
            }
            $pdo->prepare('INSERT INTO stock_returns (stall_id, created_by) VALUES (?,?)')->execute([$sid, $me['id']]);
            $rid = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare('INSERT INTO stock_return_items (return_id, item_id, item_name, qty) VALUES (?,?,?,?)');
            foreach ($lines as $id => $q) $ins->execute([$rid, $id, $byId[$id]['name'], $q]);
            $pdo->commit();
            flash(t('sr.placed', ['id' => seq_no('stock_returns', $rid)]));
        } catch (RuntimeException $e) { $pdo->rollBack(); flash($e->getMessage(), 'error');
        } catch (Throwable $e) { $pdo->rollBack(); error_log('[OMS stock return] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
    }
    redirect($self);
}

$rets = []; $lines = []; $day = day_pick();
if ($ready) {
    $par = [$sid]; $dw = day_sql('COALESCE(r.verified_at, r.created_at)', $day, $par, "r.status = 'pending'");
    $q = $pdo->prepare('SELECT r.*, u.name AS by_name, v.name AS ver_name FROM stock_returns r JOIN users u ON u.id = r.created_by LEFT JOIN users v ON v.id = r.verified_by WHERE r.stall_id = ?' . $dw . ' ORDER BY r.id DESC LIMIT 200');
    $q->execute($par); $rets = $q->fetchAll();
    if ($rets) {
        $ids = array_column($rets, 'id');
        $q = $pdo->prepare('SELECT * FROM stock_return_items WHERE return_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id'); $q->execute($ids);
        foreach (by_code($q->fetchAll()) as $r) $lines[$r['return_id']][] = $r;
    }
}
$drets = []; $dlines = [];
if ($dready) {
    $par3 = [$sid]; $dw3 = day_sql('COALESCE(r.decided_at, r.created_at)', $day, $par3, "r.status = 'pending'");
    $q = $pdo->prepare('SELECT r.*, u.name AS by_name, v.name AS dec_name FROM damage_returns r JOIN users u ON u.id = r.created_by LEFT JOIN users v ON v.id = r.decided_by WHERE r.stall_id = ?' . $dw3 . ' ORDER BY r.id DESC LIMIT 200');
    $q->execute($par3); $drets = $q->fetchAll();
    if ($drets) {
        $ids = array_column($drets, 'id');
        $dlines = dmg_lines($pdo, $ids);
    }
}
render_header(t('nav.stock_return'), 'stockret');
render_stall_bar($me, $stall, 'stock');
?>
<h1 class="page-title"><?= e(t('nav.stock_return')) ?></h1>
<div class="toolbar"><div class="pills"><a class="pill" href="<?= e(url('stall/stock.php' . ($me['role'] === 'super_admin' ? '?stall=' . $sid : ''))) ?>"><?= e(t('nav.stock_order')) ?></a><a class="pill active" href="<?= e(url($self)) ?>">↩ <?= e(t('nav.stock_return')) ?></a><?php if ($dready): ?><a class="pill" href="#damage">💥 <?= e(t('dmg.title')) ?></a><?php endif; ?></div></div>
<?php if (!$ready): ?><p class="alert alert-error"><?= e(t('sr.sql_needed')) ?></p><?php else: ?>
<section class="card tblkeep">
  <h2><?= e(t('sr.new_title')) ?></h2>
  <p class="muted small"><?= e(t('sr.note')) ?></p>
  <?php if (!$items): ?><p class="empty"><?= e(t('items.empty')) ?></p><?php else: ?>
  <form method="post">
    <?= csrf_field() ?>
    <?php foreach ($stallCats as $c): $ci = array_values(array_filter($items, fn($x) => ($x['category'] ?? 'nasta') === $c)); ?>
    <details class="so-cat card-lite">
    <summary class="sub-title"><span><?= cat_icon($c) ?> <?= e(cat_name($c)) ?> <span class="muted">(<?= count($ci) ?>)</span></span> <span class="badge b-green so-sel" hidden></span></summary>
    <?php if (!$ci): ?><p class="empty"><?= e(t('items.empty')) ?></p><?php else: ?>
    <table class="rtable so-table">
      <thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('so.current_stock')) ?></th><th class="num"><?= e(t('sr.ret_qty')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($ci as $i): ?>
        <tr>
          <td data-label="<?= e(t('th.item')) ?>"><b><?= e($i['name']) ?></b><?= $i['stock_only'] ? ' <span class="badge b-grey">' . e(t('so.stock_only_badge')) . '</span>' : '' ?></td>
          <td data-label="<?= e(t('so.current_stock')) ?>" class="num"><?= number_format((int)$i['stock']) ?></td>
          <td data-label="<?= e(t('sr.ret_qty')) ?>" class="num"><?php if ((int)$i['stock'] < 1): ?><span class="muted small"><?= e(t('sr.no_stock')) ?></span><?php else: ?><input class="so-qty" type="number" name="qty[<?= (int)$i['id'] ?>]" min="0" max="<?= (int)$i['stock'] ?>" step="1" inputmode="numeric" placeholder="0" data-max="<?= (int)$i['stock'] ?>" aria-label="<?= e(t('sr.ret_qty')) ?>: <?= e($i['name']) ?>"><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
    </details>
    <?php endforeach; ?>
    <div class="so-actions"><button class="btn btn-primary btn-lg"><?= e(t('sr.place')) ?></button></div>
  </form>
  <?php endif; ?>
</section>

<section class="card tblkeep">
  <h2><?= e(t('sr.history')) ?></h2>
<?= day_bar($day) ?>
  <?php if (!$rets): ?><p class="empty"><?= e(t('sr.none')) ?></p><?php endif; ?>
  <?php foreach ($rets as $o): ?>
  <details class="ocard">
    <summary>
      <span class="oc-code mono">#<?= seq_no('stock_returns', (int)$o['id']) ?></span>
      <span class="oc-cust"><?= e($o['by_name']) ?><small><?= e(fmt_dt(strtotime($o['created_at']))) ?></small></span>
      <span class="badge <?= $o['status'] === 'verified' ? 'b-green' : 'b-amber' ?>"><?= e(t('sr.status_' . $o['status'])) ?></span>
    </summary>
    <div class="ocard-body">
      <table class="rtable"><thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.qty')) ?></th></tr></thead><tbody>
        <?php foreach ($lines[$o['id']] ?? [] as $l): ?><tr><td data-label="<?= e(t('th.item')) ?>"><?= e($l['item_name']) ?></td><td data-label="<?= e(t('th.qty')) ?>" class="num"><?= (int)$l['qty'] ?><?php if ($l['req_qty'] !== null && (int)$l['req_qty'] !== (int)$l['qty']): ?> <span class="muted small">(<?= e(t('so.asked')) ?>: <?= (int)$l['req_qty'] ?>)</span><?php endif; ?></td></tr><?php endforeach; ?>
      </tbody></table>
      <?php if ($o['status'] === 'verified'): ?><p class="muted small"><?= e(t('sr.verified_by', ['name' => $o['ver_name'] ?? '', 'at' => fmt_dt(strtotime($o['verified_at']))])) ?></p><?php endif; ?>
    </div>
  </details>
  <?php endforeach; ?>
</section>
<?php if ($dready): ?>
<section class="card tblkeep" id="damage">
  <h2>💥 <?= e(t('dmg.title')) ?></h2>
  <p class="muted small"><?= e(t('dmg.note')) ?></p>
  <?php if (!$items): ?><p class="empty"><?= e(t('items.empty')) ?></p><?php else: ?>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="damage">
    <?php foreach ($stallCats as $c): $ci = array_values(array_filter($items, fn($x) => ($x['category'] ?? 'nasta') === $c)); ?>
    <details class="so-cat card-lite">
    <summary class="sub-title"><span><?= cat_icon($c) ?> <?= e(cat_name($c)) ?> <span class="muted">(<?= count($ci) ?>)</span></span> <span class="badge b-green so-sel" hidden></span></summary>
    <?php if (!$ci): ?><p class="empty"><?= e(t('items.empty')) ?></p><?php else: ?>
    <table class="rtable so-table">
      <thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.price')) ?></th><th class="num"><?= e(t('so.current_stock')) ?></th><th class="num"><?= e(t('dmg.qty')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($ci as $i): ?>
        <tr>
          <td data-label="<?= e(t('th.item')) ?>"><b><?= e($i['name']) ?></b></td>
          <td data-label="<?= e(t('th.price')) ?>" class="num"><?= e(money((float)($i['price'] ?? 0))) ?></td>
          <td data-label="<?= e(t('so.current_stock')) ?>" class="num"><?= number_format((int)$i['stock']) ?></td>
          <td data-label="<?= e(t('dmg.qty')) ?>" class="num"><?php if ((int)$i['stock'] < 1): ?><span class="muted small"><?= e(t('sr.no_stock')) ?></span><?php else: ?><input class="so-qty" type="number" name="dqty[<?= (int)$i['id'] ?>]" min="0" max="<?= (int)$i['stock'] ?>" step="1" inputmode="numeric" placeholder="0" data-max="<?= (int)$i['stock'] ?>" aria-label="<?= e(t('dmg.qty')) ?>: <?= e($i['name']) ?>"><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
    </details>
    <?php endforeach; ?>
    <div class="so-actions"><button class="btn btn-primary btn-lg"><?= e(t('dmg.send')) ?></button></div>
  </form>
  <?php endif; ?>
</section>

<section class="card tblkeep">
  <h2><?= e(t('dmg.history')) ?></h2>
  <?php if (!$drets): ?><p class="empty"><?= e(t('dmg.none')) ?></p><?php endif; ?>
  <?php foreach ($drets as $o): $bc = $o['status'] === 'approved' ? 'b-green' : ($o['status'] === 'rejected' ? 'b-red' : 'b-amber'); ?>
  <details class="ocard">
    <summary>
      <span class="oc-code mono">#<?= seq_no('damage_returns', (int)$o['id']) ?></span>
      <span class="oc-cust"><?= e($o['by_name']) ?><small><?= e(fmt_dt(strtotime($o['created_at']))) ?></small></span>
      <span class="badge <?= $bc ?>"><?= e(t('dmg.status_' . $o['status'])) ?></span>
    </summary>
    <div class="ocard-body">
      <?php $dq = 0; $da = 0.0; ?>
      <table class="rtable"><thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.qty')) ?></th><th class="num"><?= e(t('th.price')) ?></th><th class="num"><?= e(t('th.amount')) ?></th></tr></thead><tbody>
        <?php foreach ($dlines[$o['id']] ?? [] as $l): $dq += (int)$l['qty']; $da += $l['total']; ?><tr><td data-label="<?= e(t('th.item')) ?>"><?= e($l['item_name']) ?></td><td data-label="<?= e(t('th.qty')) ?>" class="num"><?= (int)$l['qty'] ?></td><td data-label="<?= e(t('th.price')) ?>" class="num"><?= e(money($l['unit'])) ?></td><td data-label="<?= e(t('th.amount')) ?>" class="num"><?= e(money($l['total'])) ?></td></tr><?php endforeach; ?>
        <tr class="dmg-total"><td><b><?= e(t('common.total')) ?></b></td><td class="num"><b><?= $dq ?></b></td><td></td><td class="num"><b><?= e(money($da)) ?></b></td></tr>
      </tbody></table>
      <?php if ($o['status'] !== 'pending' && $o['decided_at']): ?><p class="muted small"><?= e(t('dmg.decided_' . $o['status'], ['name' => $o['dec_name'] ?? '', 'at' => fmt_dt(strtotime($o['decided_at']))])) ?></p><?php endif; ?>
    </div>
  </details>
  <?php endforeach; ?>
</section>
<?php endif; ?>
<script>
function soCount(d) { var n = 0; d.querySelectorAll('input.so-qty').forEach(function (i) { if (parseInt(i.value, 10) > 0) n++; }); var b = d.querySelector('.so-sel'); if (b) { b.hidden = n === 0; b.textContent = n + ' ✓'; } }
document.querySelectorAll('details.so-cat').forEach(function (d) { d.addEventListener('input', function () { soCount(d); }); });
document.querySelectorAll('input.so-qty').forEach(function (el) {
  el.addEventListener('input', function () { var m = parseInt(el.dataset.max, 10); if (el.value !== '' && parseInt(el.value, 10) > m) { el.value = m; } });
});
</script>
<?php endif; ?>
<?php render_footer(); ?>
