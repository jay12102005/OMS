<?php
// Manufacturer: the requests of the Godown Admin. He changes the quantity (+ / -): the raw items of the recipe follow; Accept sends them to the Raw Material Godown Admin, Reject closes the request.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/mfg.php';
$me = require_login(['maker']);
$pdo = db();
if (mfg_ready() && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify(); $id = (int)($_POST['id'] ?? 0); $acc = ($_POST['do'] ?? '') === 'accept';
    if (($_POST['do'] ?? '') === 'pack') {   // the order is made: it goes to the Packaging Admin
        $ok = false; if (mfg_pack_ready()) { $q = $pdo->prepare("UPDATE mfg_orders SET packing_at = NOW(), packing_by = ? WHERE id = ? AND event_id = ? AND kind = 'order' AND status = 'accepted' AND dispatch_id IS NOT NULL AND packing_at IS NULL"); $q->execute([(int)$me['id'], $id, ev()]); $ok = $q->rowCount() === 1; }
        flash(t($ok ? 'pack.sent' : 'pack.err_sent', ['id' => $id]), $ok ? 'success' : 'error'); redirect('maker/index.php');
    }
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare("SELECT * FROM mfg_orders WHERE id = ? AND event_id = ? AND kind = 'order' FOR UPDATE"); $q->execute([$id, ev()]); $o = $q->fetch();
        if (!$o) throw new RuntimeException(t('mfg.err_nf'));
        if ($o['status'] !== 'pending') throw new RuntimeException(t('mfg.err_done'));
        if ($acc) {
            $rec = mfg_recipes($pdo); $qty = mfg_post_qty($_POST['qty'] ?? [], true); if ($qty === null) throw new RuntimeException(t('mfg.err_qty'));
            $li = $pdo->prepare('SELECT * FROM mfg_order_items WHERE order_id = ? ORDER BY id'); $li->execute([$id]); $n = 0;
            $up = $pdo->prepare('UPDATE mfg_order_items SET qty = ?, unit = ? WHERE id = ?'); $ins = $pdo->prepare('INSERT INTO mfg_needs (order_id, line_id, bom_item_id, name, unit, qty) VALUES (?,?,?,?,?,?)');
            foreach ($li->fetchAll() as $l) {
                $lid = (int)$l['id']; $v = $qty[$lid] ?? 0.0; $r = $rec[(int)$l['item_id']] ?? null;   // an emptied box = 0 = this item is not made
                if ($v > 0 && !$r) throw new RuntimeException(t('mfg.err_no_recipe', ['name' => $l['item_name']]));
                $up->execute([$v, $r ? $r['unit'] : $l['unit'], $lid]);
                if ($v > 0) {
                    $n++; $f = $v / $r['main']; foreach (mfg_sheet_rows($r) as $x) $ins->execute([$id, $lid, $x[3], $x[0], $x[2], round($x[1] * $f, 4)]);
                    if ($r['est'] !== null && mfg_est_ready()) $pdo->prepare('UPDATE mfg_order_items SET est_qty = ? WHERE id = ?')->execute([round($r['est'] * $f, 4), $lid]);
                }
            }
            if (!$n) throw new RuntimeException(t('mfg.err_zero'));
        } elseif (($_POST['do'] ?? '') !== 'reject') throw new RuntimeException(t('err.access_denied'));
        $pdo->prepare('UPDATE mfg_orders SET status = ?, decided_by = ?, decided_at = NOW() WHERE id = ?')->execute([$acc ? 'accepted' : 'rejected', (int)$me['id'], $id]);
        $pdo->commit(); flash(t($acc ? 'mfg.accepted' : 'mfg.rejected', ['id' => $id]));
    } catch (RuntimeException $e) { if ($pdo->inTransaction()) $pdo->rollBack(); flash($e instanceof PDOException ? t('api.server') : $e->getMessage(), 'error'); if ($e instanceof PDOException) error_log('[OMS mfg accept] ' . $e->getMessage());
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS mfg accept] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
    redirect('maker/index.php');
}
$open = $hist = $rec = $done = []; $pk = mfg_ready() && mfg_pack_ready();
if (mfg_ready()) { $rec = mfg_recipes($pdo); $open = mfg_orders($pdo, "o.kind = 'order' AND o.status = 'pending'", [], 'o.id', 100); $hist = mfg_orders($pdo, "o.kind = 'order' AND o.status " . ($pk ? "= 'accepted' AND o.packing_at IS NULL" : "<> 'pending'"), [], 'o.decided_at DESC, o.id DESC', $pk ? 100 : 30);
    if ($pk) $done = mfg_orders($pdo, "o.kind = 'order' AND (o.status = 'rejected' OR o.packing_at IS NOT NULL)", [], 'COALESCE(o.packing_at, o.decided_at) DESC, o.id DESC', 30); }
render_header(t('mfg.orders'), 'mfgq');
?>
<h1 class="page-title"><?= e(t('mfg.orders')) ?></h1>
<?php if (!mfg_ready()): ?><div class="alert alert-error"><?= e(t('mfg.err_sql')) ?></div><?php else: ?>
<section class="card"><h2><?= e(t('mfg.waiting')) ?> <span class="muted">(<?= count($open) ?>)</span></h2>
<?php if (!$open): ?><p class="empty"><?= e(t('mfg.none_wait')) ?></p><?php endif; ?>
<?php foreach ($open as $o): ?>
  <form method="post" class="mf-card mf-order"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
    <div class="mf-head"><b>#<?= (int)$o['id'] ?></b> <span class="muted small"><?= e($o['by_name'] ?? '—') ?> · <?= e(fmt_dt(strtotime($o['created_at']))) ?></span></div>
    <div class="rcp-sheets"><?php foreach ($o['lines'] as $l): $r = $rec[(int)$l['item_id']] ?? null; $u = $r ? $r['unit'] : $l['unit']; ?>
    <div class="mf-line">
      <div class="mf-top"><b class="mf-name"><?= e($l['item_name']) ?></b>
        <span class="mf-step"><button type="button" class="btn btn-outline" data-d="-1" aria-label="−1 <?= e($l['item_name']) ?>">−</button><input type="number" name="qty[<?= (int)$l['id'] ?>]" value="<?= e(mfg_q($l['qty'])) ?>" min="0" max="999999" step="0.001" inputmode="decimal" aria-label="<?= e($l['item_name'] . ' - ' . t('th.qty')) ?>"><button type="button" class="btn btn-outline" data-d="1" aria-label="+1 <?= e($l['item_name']) ?>">+</button> <?= e(bom_unit($u)) ?></span>
        <span class="muted small"><?= e(t('mfg.asked')) ?>: <?= e(mfg_q($l['req_qty'])) ?></span></div>
      <?= mfg_note_html($l) ?>
      <?php if (!$r): ?><p class="alert alert-error"><?= e(t('mfg.err_no_recipe', ['name' => $l['item_name']])) ?></p><?php else: ?>
      <div class="mf-raw"><?php bom_sheet($l['item_name'], $r['main'], $r['unit'], mfg_sheet_rows($r), $r['est'], '', null, (float)$l['qty']); ?></div><?php endif; ?>
    </div>
    <?php endforeach; ?></div>
    <div class="field-actions"><button class="btn btn-primary" name="do" value="accept"><?= e(t('mfg.accept')) ?></button><button class="btn btn-danger" name="do" value="reject" formnovalidate onclick="return confirm(<?= e(json_encode(t('mfg.confirm_reject', ['id' => (int)$o['id']]), JSON_UNESCAPED_UNICODE)) ?>)"><?= e(t('mfg.reject')) ?></button></div>
  </form>
<?php endforeach; ?></section>
<section class="card"><h2><?= e(t('pack.pending_mfg')) ?><?php if ($pk): ?> <span class="muted">(<?= count($hist) ?>)</span><?php endif; ?></h2><?php if (!$pk): ?><p class="alert alert-info">ℹ️ <?= e(t('pack.err_sql')) ?></p><?php endif; mfg_history($hist, $pk); ?></section>
<?php if ($done): ?><section class="card"><details class="mf-det"><summary><b><?= e(t('pack.done_list')) ?></b> <span class="muted">(<?= count($done) ?>)</span></summary><?php mfg_history($done); ?></details></section><?php endif; ?>
<?php endif; ?>
<?php render_footer(['mfg.js']); ?>
