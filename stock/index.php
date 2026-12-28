<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/report_ir.php';
$me = require_login(['stock']);
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $id = (int)($_POST['id'] ?? 0);
    $pdo->beginTransaction();
    try {
        // Lock the order; only a pending order can be dispatched (once)
        $st = $pdo->prepare('SELECT so.* FROM stock_orders so JOIN stalls s ON s.id = so.stall_id WHERE so.id = ? AND s.event_id = ? FOR UPDATE'); $st->execute([$id, ev()]); $o = $st->fetch();
        if (!$o) flash(t('so.err_nf'), 'error');
        elseif ($o['status'] !== 'pending') flash(t('so.err_done'), 'error');
        elseif (!empty($_POST['reject'])) {   // the godown cannot send this order: its packets (taken when the stall admin placed it) go back into the godown stock, the stall admin sees "Rejected"
            if (!so_reject_ready()) throw new RuntimeException(t('api.server'));
            $pdo->prepare("UPDATE stock_orders SET status = 'rejected', dispatched_by = ?, dispatched_at = NOW() WHERE id = ? AND status = 'pending'")->execute([$me['id'], $id]);
            $li = $pdo->prepare('SELECT item_id, SUM(qty) q FROM stock_order_items WHERE stock_order_id = ? AND item_id IS NOT NULL GROUP BY item_id ORDER BY item_id'); $li->execute([$id]); $give = $pdo->prepare('UPDATE items SET warehouse_stock = warehouse_stock + ? WHERE id = ?');
            foreach ($li->fetchAll() as $l) if ((int)$l['q'] > 0) { $give->execute([(int)$l['q'], (int)$l['item_id']]); if ($give->rowCount()) wh_log($pdo, (int)$l['item_id'], -(int)$l['q'], 'out'); }
            flash(t('so.rejected', ['id' => seq_no('stock_orders', $id)]));
        } else {
            // the stock manager may change the quantity of each line before dispatch; the difference is taken from / given back to the godown
            $li = $pdo->prepare('SELECT id, item_id, item_name, qty FROM stock_order_items WHERE stock_order_id = ? ORDER BY item_id, id FOR UPDATE'); $li->execute([$id]);
            $rows = $li->fetchAll(); $post = (array)($_POST['qty'] ?? []); $final = []; $bad = false; $sum = 0;
            foreach ($rows as $l) {
                $v = isset($post[$l['id']]) ? trim((string)$post[$l['id']]) : (string)(int)$l['qty'];
                if (!preg_match('/^\d{1,6}$/', $v)) { $bad = true; break; }
                $final[(int)$l['id']] = (int)$v; $sum += (int)$v;
            }
            if ($bad) throw new RuntimeException(t('so.err_qty'));
            if ($sum < 1) throw new RuntimeException(t('so.err_all_zero'));
            $hasReq = so_req_ready();
            $take = $pdo->prepare('UPDATE items SET warehouse_stock = warehouse_stock - ? WHERE id = ? AND warehouse_stock >= ?');
            $give = $pdo->prepare('UPDATE items SET warehouse_stock = warehouse_stock + ? WHERE id = ?');
            $setq = $pdo->prepare('UPDATE stock_order_items SET qty = ?' . ($hasReq ? ', req_qty = COALESCE(req_qty, ?)' : '') . ' WHERE id = ?');
            $up = $pdo->prepare('INSERT INTO stall_items (item_id, stall_id, stock) VALUES (?,?,?) ON DUPLICATE KEY UPDATE stock = stock + VALUES(stock)');
            foreach ($rows as $l) {
                $old = (int)$l['qty']; $new = $final[(int)$l['id']]; $d = $new - $old;
                if ($d > 0) {
                    $take->execute([$d, (int)$l['item_id'], $d]);
                    if ($take->rowCount() !== 1) {
                        $left = $pdo->prepare('SELECT warehouse_stock FROM items WHERE id = ?'); $left->execute([(int)$l['item_id']]); $left = (int)$left->fetchColumn();
                        throw new RuntimeException($left < 1 ? t('so.err_wh_none', ['name' => $l['item_name']]) : t('so.err_wh_only', ['name' => $l['item_name'], 'n' => $left]));
                    }
                } elseif ($d < 0) $give->execute([-$d, (int)$l['item_id']]);
                wh_log($pdo, (int)$l['item_id'], $d, 'out');   // the order itself was written when the stall admin placed it: only the difference
                if ($d !== 0) { $hasReq ? $setq->execute([$new, $old, (int)$l['id']]) : $setq->execute([$new, (int)$l['id']]); }
                if ($new > 0) $up->execute([(int)$l['item_id'], (int)$o['stall_id'], $new]);
                if ($new > 0 && spf_ready()) {   // the stall gets this stock FOR the items the stall admin named (scaled when the quantity was changed)
                    $sp = $pdo->prepare('SELECT item_id, qty FROM stock_order_for WHERE stock_order_item_id = ? AND item_id IS NOT NULL'); $sp->execute([(int)$l['id']]);
                    $parts = array_map('intval', array_column($sp->fetchAll(), 'qty', 'item_id'));
                    if ($parts) pool_add($pdo, (int)$o['stall_id'], (int)$l['item_id'], split_scale($parts, $new));
                }
            }
            $pdo->prepare("UPDATE stock_orders SET status = 'dispatched', dispatched_by = ?, dispatched_at = NOW() WHERE id = ?")->execute([$me['id'], $id]);
            flash(t('so.dispatched', ['id' => seq_no('stock_orders', $id)]));
        }
        $pdo->commit();
    } catch (RuntimeException $e) { if ($pdo->inTransaction()) $pdo->rollBack(); flash($e->getMessage(), 'error');
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS dispatch] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
    redirect('stock/index.php' . (($_GET['tab'] ?? '') === 'done' ? '?tab=done' : ''));
}

$tab = ($_GET['tab'] ?? '') === 'done' ? 'done' : 'pending';
$dayE = day_pick(); $parE = [ev()]; $dwE = day_sql('so.created_at', $dayE, $parE);   // the PDF follows the picked date
if (($_GET['export'] ?? '') === 'pdf') {   // all pending orders as simple tables (browser print page = PDF, every language works)
    $q = $pdo->prepare("SELECT so.id, so.created_at, s.name stall_name, u.name by_name, soi.item_id, soi.item_name, soi.qty, COALESCE(it.warehouse_stock, 0) wh
        FROM stock_orders so JOIN stalls s ON s.id = so.stall_id JOIN users u ON u.id = so.created_by JOIN stock_order_items soi ON soi.stock_order_id = so.id LEFT JOIN items it ON it.id = soi.item_id
        WHERE s.event_id = ? AND so.status = 'pending'" . $dwE . " ORDER BY so.id, " . code_order_sql('it.') . ', soi.id');
    $q->execute($parE); $rowsP = []; $tot = []; $seen = []; $orderCount = 0;
    foreach ($q->fetchAll() as $r) {
        $first = !isset($seen[$r['id']]); $seen[$r['id']] = true; if ($first) $orderCount++;
        $rowsP[] = [$first ? '#' . seq_no('stock_orders', (int)$r['id']) : '', $first ? $r['stall_name'] : '', $first ? $r['by_name'] . ' · ' . fmt_dt(strtotime($r['created_at'])) : '', (string)$r['item_name'], (int)$r['qty']];
        $k = (int)$r['item_id'] . '|' . $r['item_name']; $tot[$k] = ['id' => (int)$r['item_id'], 'n' => (string)$r['item_name'], 'q' => ($tot[$k]['q'] ?? 0) + (int)$r['qty'], 'wh' => (int)$r['wh']];
    }
    $tot = by_code(array_values($tot), 'id');
    $rowsT = array_map(fn($x) => [$x['n'], (int)$x['q'], (int)$x['wh'], $x['wh'] >= $x['q'] ? t('so.pdf_ok') : t('so.pdf_short', ['n' => $x['q'] - $x['wh']])], $tot);
    if ($rowsT) $rowsT[] = ['c' => [t('common.total'), (int)array_sum(array_column($tot, 'q')), '', ''], 'b' => true];
    ir_print_html(t('nav.stock_orders') . ' - ' . t('so.tab_pending'), t('so.pdf_count', ['n' => $orderCount]), [
        ['title' => t('so.tab_pending'), 'head' => [t('so.pdf_order'), t('common.stall'), t('so.pdf_by'), t('th.item'), t('th.qty')], 'align' => ['L', 'L', 'L', 'L', 'R'], 'rows' => $rowsP],
        ['title' => t('so.pdf_item_total'), 'head' => [t('th.item'), t('th.qty'), t('so.pdf_godown'), t('so.pdf_status')], 'align' => ['L', 'R', 'R', 'L'], 'rows' => $rowsT],
    ], 'pending-stock-orders_' . business_date());
}
$day = day_pick(); $par = [ev()]; $dw = day_sql($tab === 'pending' ? 'so.created_at' : 'COALESCE(so.dispatched_at, so.created_at)', $day, $par);   // both tabs follow the picked date (default: today)
$st = $pdo->prepare('SELECT so.*, s.name AS stall_name, s.type, u.name AS by_name, d.name AS disp_name FROM stock_orders so JOIN stalls s ON s.id = so.stall_id JOIN users u ON u.id = so.created_by
                     LEFT JOIN users d ON d.id = so.dispatched_by WHERE s.event_id = ? AND so.status ' . ($tab === 'done' ? "IN ('dispatched','rejected')" : "= 'pending'") . $dw . ' ORDER BY so.id ' . ($tab === 'pending' ? 'ASC' : 'DESC') . ' LIMIT 100');
$st->execute($par); $orders = $st->fetchAll();
$lines = [];
if ($orders) {
    $ids = array_column($orders, 'id');
    $q = $pdo->prepare('SELECT soi.*, COALESCE(si.stock, 0) AS cur_stock, COALESCE(it.warehouse_stock, 0) AS wh_stock FROM stock_order_items soi JOIN stock_orders so ON so.id = soi.stock_order_id LEFT JOIN stall_items si ON si.item_id = soi.item_id AND si.stall_id = so.stall_id LEFT JOIN items it ON it.id = soi.item_id WHERE soi.stock_order_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY soi.id');
    $q->execute($ids);
    foreach (by_code($q->fetchAll()) as $r) $lines[$r['stock_order_id']][] = $r;
    $forBy = so_for_map(array_map(fn($l) => (int)$l['id'], array_merge([], ...array_values($lines))));
}
render_header(t('nav.stock_orders'), 'stockq');
?>
<div class="page-head"><h1 class="page-title"><?= e(t('nav.stock_orders')) ?></h1>
  <?= $tab === 'pending' ? export_bar([['PDF', url('stock/index.php?export=pdf'), true]]) : '' ?></div>
<div class="toolbar"><div class="pills">
  <a class="pill <?= $tab === 'pending' ? 'active' : '' ?>" href="<?= e(url('stock/index.php')) ?>"><?= e(t('so.tab_pending')) ?></a>
  <a class="pill <?= $tab === 'done' ? 'active' : '' ?>" href="<?= e(url('stock/index.php?tab=done')) ?>"><?= e(t('so.tab_done')) ?></a>
</div></div>
<?= day_bar($day) ?>
<?php if (!$orders): ?><p class="empty card"><?= e(t('so.none')) ?></p><?php endif; ?>
<div class="order-list">
<?php foreach ($orders as $o): ?>
  <section class="card order-card">
    <div class="order-card-head">
      <div><div class="oc-code mono big">#<?= seq_no('stock_orders', (int)$o['id']) ?> · <?= e($o['stall_name']) ?></div>
        <div class="muted small"><?= e($o['by_name']) ?> · <?= e(fmt_dt(strtotime($o['created_at']))) ?></div></div>
      <div class="oc-badges"><span class="badge <?= $o['type'] === 'food' ? 'b-amber' : 'b-blue' ?>"><?= e(stall_type_t($o['type'])) ?></span>
        <span class="badge <?= $o['status'] === 'dispatched' ? 'b-green' : ($o['status'] === 'rejected' ? 'b-red' : 'b-amber') ?>"><?= e(t('so.status_' . $o['status'])) ?></span></div>
    </div>
    <?php $pend = $o['status'] === 'pending'; $reqOn = so_req_ready(); ?>
    <?php if ($pend): ?><form method="post" class="so-disp"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$o['id'] ?>"><?php endif; ?>
    <table class="rtable"><thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('so.current_stock')) ?></th>
      <?php if ($pend): ?><th class="num"><?= e(t('so.godown')) ?></th><?php endif; ?>
      <th class="num"><?= e($pend ? t('so.order_qty') : t('so.disp_qty')) ?></th></tr></thead><tbody>
      <?php foreach ($lines[$o['id']] ?? [] as $l): $rq = ($reqOn && $l['req_qty'] !== null) ? (int)$l['req_qty'] : null; ?><tr>
        <td data-label="<?= e(t('th.item')) ?>"><?= e($l['item_name']) ?><?= so_for_html($forBy[(int)$l['id']] ?? null) ?></td>
        <td data-label="<?= e(t('so.current_stock')) ?>" class="num"><?= (int)$l['cur_stock'] ?></td>
        <?php if ($pend): ?><td data-label="<?= e(t('so.godown')) ?>" class="num"><?= (int)$l['wh_stock'] ?></td>
        <td data-label="<?= e(t('so.order_qty')) ?>" class="num"><span class="qty-step"><button type="button" data-step="-1">−</button><input type="number" name="qty[<?= (int)$l['id'] ?>]" value="<?= (int)$l['qty'] ?>" min="0" max="999999" inputmode="numeric" data-orig="<?= (int)$l['qty'] ?>" data-max="<?= (int)$l['qty'] + (int)$l['wh_stock'] ?>"><button type="button" data-step="1">+</button></span></td>
        <?php else: ?><td data-label="<?= e(t('so.disp_qty')) ?>" class="num"><b><?= (int)$l['qty'] ?></b><?php if ($rq !== null && $rq !== (int)$l['qty']): ?> <span class="muted small">(<?= e(t('so.asked')) ?>: <?= $rq ?>)</span><?php endif; ?></td><?php endif; ?>
      </tr><?php endforeach; ?>
    </tbody></table>
    <div class="order-card-foot">
      <?php if ($pend): ?>
        <span class="muted small"><?= e(t('so.dispatch_note')) ?> <?= e(t('so.edit_note')) ?></span>
        <?php if (so_reject_ready()): ?><button class="btn btn-danger" name="reject" value="1" formnovalidate onclick="return confirm(<?= e(json_encode(t('so.reject_confirm'))) ?>)"><?= e(t('so.reject')) ?></button><?php endif; ?>
        <button class="btn btn-success"><?= e(t('so.dispatch')) ?></button>
      <?php elseif ($o['status'] === 'rejected'): ?><span class="muted small"><?= e(t('so.rejected_by', ['name' => $o['disp_name'] ?? '', 'at' => fmt_dt(strtotime($o['dispatched_at']))])) ?></span>
      <?php else: ?><span class="muted small"><?= e(t('so.dispatched_by', ['name' => $o['disp_name'] ?? '', 'at' => fmt_dt(strtotime($o['dispatched_at']))])) ?></span><?php endif; ?>
    </div>
    <?php if ($pend): ?></form><?php endif; ?>
  </section>
<?php endforeach; ?>
</div>
<script>
document.querySelectorAll('.qty-step').forEach(function (w) {
  var inp = w.querySelector('input');
  w.querySelectorAll('button').forEach(function (b) { b.addEventListener('click', function () {
    var v = (parseInt(inp.value, 10) || 0) + parseInt(b.dataset.step, 10);
    var mx = parseInt(inp.dataset.max, 10); if (v > mx) v = mx; if (v < 0) v = 0; inp.value = v; inp.dispatchEvent(new Event('input'));
  }); });
  inp.addEventListener('input', function () { var o = parseInt(inp.dataset.orig, 10), v = parseInt(inp.value, 10); inp.classList.toggle('changed', !isNaN(v) && v !== o); });
});
</script>
<?php render_footer(); ?>
