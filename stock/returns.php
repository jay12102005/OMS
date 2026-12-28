<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['stock']);
$pdo = db();
$ready = sr_ready();

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $id = (int)($_POST['id'] ?? 0);
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT r.* FROM stock_returns r JOIN stalls s ON s.id = r.stall_id WHERE r.id = ? AND s.event_id = ? FOR UPDATE'); $st->execute([$id, ev()]); $o = $st->fetch();
        if (!$o) flash(t('sr.err_nf'), 'error');
        elseif ($o['status'] !== 'pending') flash(t('sr.err_done'), 'error');
        else {
            // the stock manager may change each quantity; the difference is taken from / given back to the stall stock, the verified quantity goes to the godown
            $li = $pdo->prepare('SELECT id, item_id, item_name, qty FROM stock_return_items WHERE return_id = ? ORDER BY item_id, id FOR UPDATE'); $li->execute([$id]);
            $rows = $li->fetchAll(); $post = (array)($_POST['qty'] ?? []); $final = []; $sum = 0;
            foreach ($rows as $l) {
                $v = isset($post[$l['id']]) ? trim((string)$post[$l['id']]) : (string)(int)$l['qty'];
                if (!preg_match('/^\d{1,6}$/', $v)) throw new RuntimeException(t('so.err_qty'));
                $final[(int)$l['id']] = (int)$v; $sum += (int)$v;
            }
            if ($sum < 1) throw new RuntimeException(t('sr.err_all_zero'));
            $take = $pdo->prepare('UPDATE stall_items SET stock = stock - ? WHERE item_id = ? AND stall_id = ? AND stock >= ?');
            $back = $pdo->prepare('UPDATE stall_items SET stock = stock + ? WHERE item_id = ? AND stall_id = ?');
            $wh = $pdo->prepare('UPDATE items SET warehouse_stock = warehouse_stock + ? WHERE id = ?');
            $setq = $pdo->prepare('UPDATE stock_return_items SET qty = ?, req_qty = COALESCE(req_qty, ?) WHERE id = ?');
            foreach ($rows as $l) {
                $old = (int)$l['qty']; $new = $final[(int)$l['id']]; $d = $new - $old;
                if ($d > 0) {
                    $take->execute([$d, (int)$l['item_id'], (int)$o['stall_id'], $d]);
                    if ($take->rowCount() !== 1) {
                        $left = $pdo->prepare('SELECT stock FROM stall_items WHERE item_id = ? AND stall_id = ?'); $left->execute([(int)$l['item_id'], (int)$o['stall_id']]); $left = (int)$left->fetchColumn();
                        throw new RuntimeException($left < 1 ? t('sr.err_more_none', ['name' => $l['item_name']]) : t('sr.err_more', ['name' => $l['item_name'], 'n' => $old + $left]));
                    }
                } elseif ($d < 0) $back->execute([-$d, (int)$l['item_id'], (int)$o['stall_id']]);
                if ($d !== 0) $setq->execute([$new, $old, (int)$l['id']]);
                if ($new > 0) { $wh->execute([$new, (int)$l['item_id']]); wh_log($pdo, (int)$l['item_id'], $new, 'in'); }
            }
            $pdo->prepare("UPDATE stock_returns SET status = 'verified', verified_by = ?, verified_at = NOW() WHERE id = ?")->execute([$me['id'], $id]);
            flash(t('sr.ok', ['id' => seq_no('stock_returns', $id)]));
        }
        $pdo->commit();
    } catch (RuntimeException $e) { if ($pdo->inTransaction()) $pdo->rollBack(); flash($e->getMessage(), 'error');
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS stock return verify] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
    redirect('stock/returns.php' . (($_GET['tab'] ?? '') === 'done' ? '?tab=done' : ''));
}

$tab = ($_GET['tab'] ?? '') === 'done' ? 'done' : 'pending';
$rets = []; $lines = [];
if ($ready) {
    $day = day_pick(); $par = [ev(), $tab === 'done' ? 'verified' : 'pending']; $dw = $tab === 'pending' ? '' : day_sql('COALESCE(r.verified_at, r.created_at)', $day, $par);
    $st = $pdo->prepare('SELECT r.*, s.name AS stall_name, s.type, u.name AS by_name, v.name AS ver_name FROM stock_returns r JOIN stalls s ON s.id = r.stall_id JOIN users u ON u.id = r.created_by
                         LEFT JOIN users v ON v.id = r.verified_by WHERE s.event_id = ? AND r.status = ?' . $dw . ' ORDER BY r.id ' . ($tab === 'pending' ? 'ASC' : 'DESC') . ' LIMIT 100');
    $st->execute($par); $rets = $st->fetchAll();
    if ($rets) {
        $ids = array_column($rets, 'id');
        $q = $pdo->prepare('SELECT ri.*, COALESCE(si.stock, 0) AS cur_stock FROM stock_return_items ri JOIN stock_returns r ON r.id = ri.return_id LEFT JOIN stall_items si ON si.item_id = ri.item_id AND si.stall_id = r.stall_id WHERE ri.return_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY ri.id');
        $q->execute($ids);
        foreach (by_code($q->fetchAll()) as $r) $lines[$r['return_id']][] = $r;
    }
}
render_header(t('nav.stock_return'), 'stockret');
?>
<h1 class="page-title"><?= e(t('nav.stock_return')) ?></h1>
<?php if (!$ready): ?><p class="alert alert-error"><?= e(t('sr.sql_needed')) ?></p><?php else: ?>
<div class="toolbar"><div class="pills">
  <a class="pill <?= $tab === 'pending' ? 'active' : '' ?>" href="<?= e(url('stock/returns.php')) ?>"><?= e(t('so.tab_pending')) ?></a>
  <a class="pill <?= $tab === 'done' ? 'active' : '' ?>" href="<?= e(url('stock/returns.php?tab=done')) ?>"><?= e(t('sr.tab_done')) ?></a>
</div></div>
<?php if ($tab === 'done') echo day_bar($day); ?>
<?php if (!$rets): ?><p class="empty card"><?= e(t('sr.none')) ?></p><?php endif; ?>
<div class="order-list">
<?php foreach ($rets as $o): $pend = $o['status'] === 'pending'; ?>
  <section class="card order-card">
    <div class="order-card-head">
      <div><div class="oc-code mono big">#<?= seq_no('stock_returns', (int)$o['id']) ?> · <?= e($o['stall_name']) ?></div>
        <div class="muted small"><?= e($o['by_name']) ?> · <?= e(fmt_dt(strtotime($o['created_at']))) ?></div></div>
      <div class="oc-badges"><span class="badge <?= $o['type'] === 'food' ? 'b-amber' : 'b-blue' ?>"><?= e(stall_type_t($o['type'])) ?></span>
        <span class="badge <?= $pend ? 'b-amber' : 'b-green' ?>"><?= e(t('sr.status_' . $o['status'])) ?></span></div>
    </div>
    <?php if ($pend): ?><form method="post" class="so-disp"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$o['id'] ?>"><?php endif; ?>
    <table class="rtable"><thead><tr><th><?= e(t('th.item')) ?></th><?php if ($pend): ?><th class="num"><?= e(t('sr.stall_left')) ?></th><?php endif; ?><th class="num"><?= e($pend ? t('sr.ret_qty') : t('sr.ver_qty')) ?></th></tr></thead><tbody>
      <?php foreach ($lines[$o['id']] ?? [] as $l): $rq = $l['req_qty'] !== null ? (int)$l['req_qty'] : null; ?><tr>
        <td data-label="<?= e(t('th.item')) ?>"><?= e($l['item_name']) ?></td>
        <?php if ($pend): ?><td data-label="<?= e(t('sr.stall_left')) ?>" class="num"><?= (int)$l['cur_stock'] ?></td>
        <td data-label="<?= e(t('sr.ret_qty')) ?>" class="num"><span class="qty-step"><button type="button" data-step="-1">−</button><input type="number" name="qty[<?= (int)$l['id'] ?>]" value="<?= (int)$l['qty'] ?>" min="0" max="999999" inputmode="numeric" data-orig="<?= (int)$l['qty'] ?>" data-max="<?= (int)$l['qty'] + (int)$l['cur_stock'] ?>"><button type="button" data-step="1">+</button></span></td>
        <?php else: ?><td data-label="<?= e(t('sr.ver_qty')) ?>" class="num"><b><?= (int)$l['qty'] ?></b><?php if ($rq !== null && $rq !== (int)$l['qty']): ?> <span class="muted small">(<?= e(t('so.asked')) ?>: <?= $rq ?>)</span><?php endif; ?></td><?php endif; ?>
      </tr><?php endforeach; ?>
    </tbody></table>
    <div class="order-card-foot">
      <?php if ($pend): ?>
        <span class="muted small"><?= e(t('sr.verify_note')) ?></span>
        <button class="btn btn-success">✔ <?= e(t('sr.verify')) ?></button>
      <?php else: ?><span class="muted small"><?= e(t('sr.verified_by', ['name' => $o['ver_name'] ?? '', 'at' => fmt_dt(strtotime($o['verified_at']))])) ?></span><?php endif; ?>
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
<?php endif; ?>
<?php render_footer(); ?>
