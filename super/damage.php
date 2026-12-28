<?php
// Super Admin: damage return requests of the stall admins. Approve: the packets are added to the item's DAMAGE stock (never to the godown stock).
// Reject: the packets go back to the stall stock (they were taken out of it when the request was sent).
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/doc_export.php';
require_once __DIR__ . '/../includes/raw_entry.php';
$me = require_login(['super_admin']);
$pdo = db();
$ready = dmg_ready();

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $id = (int)($_POST['id'] ?? 0); $act = $_POST['action'] ?? '';
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT d.* FROM damage_returns d JOIN stalls s ON s.id = d.stall_id WHERE d.id = ? AND s.event_id = ? FOR UPDATE'); $st->execute([$id, ev()]); $o = $st->fetch();   // only a request of THIS event
        if (!$o) flash(t('dmg.err_nf'), 'error');
        elseif ($o['status'] !== 'pending') flash(t('dmg.err_done'), 'error');
        elseif ($act !== 'approve' && $act !== 'reject') flash(t('err.access_denied'), 'error');
        else {
            $li = $pdo->prepare('SELECT item_id, qty FROM damage_return_items WHERE return_id = ? ORDER BY item_id, id'); $li->execute([$id]);
            if ($act === 'approve') {
                $add = $pdo->prepare('UPDATE items SET damage_stock = damage_stock + ? WHERE id = ?');   // damage stock: separate from the godown stock
                foreach ($li->fetchAll() as $l) $add->execute([(int)$l['qty'], (int)$l['item_id']]);
            } else {
                $back = $pdo->prepare('UPDATE stall_items SET stock = stock + ? WHERE item_id = ? AND stall_id = ?');   // the stall gets its packets back
                foreach ($li->fetchAll() as $l) $back->execute([(int)$l['qty'], (int)$l['item_id'], (int)$o['stall_id']]);
            }
            $pdo->prepare('UPDATE damage_returns SET status = ?, decided_by = ?, decided_at = NOW() WHERE id = ?')->execute([$act === 'approve' ? 'approved' : 'rejected', $me['id'], $id]);
            flash(t($act === 'approve' ? 'dmg.ok_approved' : 'dmg.ok_rejected', ['id' => seq_no('damage_returns', $id)]));
        }
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS damage decide] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
    redirect('super/damage.php' . (($_GET['tab'] ?? '') === 'done' ? '?tab=done' : ''));
}

$raw = mfg_stock_ready() && ($_GET['tab'] ?? '') === 'raw';   // tab Raw material: the Damage return entries of the Raw Material Godown Admin, nothing to approve
$tab = $raw ? 'raw' : (($_GET['tab'] ?? '') === 'done' ? 'done' : 'pending');
$rows = []; $lines = []; $day = range_pick($tab === 'pending'); $more = false;   // Waiting: every open request until dates are picked
if ($raw) raw_export($pdo, 'damage', $day, t('dmg.menu') . ' - ' . t('raw.tab'), 'raw-material-damage');
if ($ready && !$raw) {
    $par = [ev()]; $dw = day_sql($tab === 'pending' ? 'd.created_at' : 'COALESCE(d.decided_at, d.created_at)', $day, $par); $max = doc_requested() !== '' ? 20000 : 300;
    $q = $pdo->prepare('SELECT d.*, s.name AS stall_name, u.name AS by_name, v.name AS dec_name FROM damage_returns d JOIN stalls s ON s.id = d.stall_id JOIN users u ON u.id = d.created_by LEFT JOIN users v ON v.id = d.decided_by
                        WHERE s.event_id = ? AND d.status ' . ($tab === 'pending' ? "= 'pending'" : "<> 'pending'") . $dw . ' ORDER BY d.id DESC LIMIT ' . ($max + 1));
    $q->execute($par); $rows = $q->fetchAll(); if (count($rows) > $max) { $more = true; array_pop($rows); }
    if ($rows) {
        $lines = dmg_lines($pdo, array_column($rows, 'id'));
    }
}
$pc = dmg_pending_count(); $none = $day[0] !== 'all' ? t('gs.none') : t('dmg.none_pending');
if ($ready && !$raw && ($f = doc_requested()) !== '') {   // Word / PDF of the requests of the open tab
    $blocks = [];
    foreach ($rows as $o) $blocks[] = ['title' => '#' . seq_no('damage_returns', (int)$o['id']) . ' - ' . $o['stall_name'] . ' - ' . $o['by_name'] . ' - ' . fmt_dt(strtotime($o['created_at'])) . ' - ' . t('dmg.status_' . $o['status'])
        . ($o['status'] !== 'pending' && $o['decided_at'] ? ' (' . t('dmg.decided_' . $o['status'], ['name' => $o['dec_name'] ?? '', 'at' => fmt_dt(strtotime($o['decided_at']))]) . ')' : ''),
        'head' => [t('th.item'), t('th.qty'), t('th.price'), t('th.amount')], 'align' => ['L', 'R', 'R', 'R'],
        'rows' => array_merge(array_map(fn($l) => [$l['item_name'], (int)$l['qty'], (float)$l['unit'], (float)$l['total']], $lines[$o['id']] ?? []),
            [['c' => [t('common.total'), array_sum(array_map(fn($l) => (int)$l['qty'], $lines[$o['id']] ?? [])), '', (float)array_sum(array_column($lines[$o['id']] ?? [], 'total'))], 'b' => true]])];
    if (!$rows) $blocks[] = ['k' => 'text', 'text' => $none];
    doc_send($f, t('dmg.menu'), t($tab === 'pending' ? 'dmg.tab_pending' : 'dmg.tab_done') . ($day[0] === 'all' ? '' : ' | ' . range_text($day)), $blocks, 'damage-' . $tab . '-' . ($day[0] === 'all' ? 'all-dates' : $day[0]));
}
render_header(t('dmg.menu'), 'dmg');
?>
<div class="page-head"><h1 class="page-title">💥 <?= e(t('dmg.menu')) ?></h1><?= ($raw ? raw_ready() : $ready) ? doc_bar('super/damage.php') : '' ?></div>
<?= range_bar($day) ?>
<?php if (!$ready): ?><p class="alert alert-error"><?= e(t('dmg.sql_needed')) ?></p><?php else: ?>
<?php $dq = $tab !== 'pending' && array_intersect_key($_GET, ['date' => 1, 'from' => 1, 'to' => 1]) ? '&from=' . $day[3] . '&to=' . $day[4] : '';   // Done <-> Raw material keep the dates ?>
<div class="toolbar"><div class="pills">
  <a class="pill <?= $tab === 'pending' ? 'active' : '' ?>" href="<?= e(url('super/damage.php')) ?>"><?= e(t('dmg.tab_pending')) ?><?= $pc > 0 ? ' (' . $pc . ')' : '' ?></a>
  <a class="pill <?= $tab === 'done' ? 'active' : '' ?>" href="<?= e(url('super/damage.php?tab=done' . $dq)) ?>"><?= e(t('dmg.tab_done')) ?></a>
  <?php if (mfg_stock_ready()): ?><a class="pill <?= $raw ? 'active' : '' ?>" href="<?= e(url('super/damage.php?tab=raw' . $dq)) ?>"><?= e(t('raw.tab')) ?></a><?php endif; ?>
</div></div>
<?php if ($raw) { raw_admin_list($pdo, 'damage', $day); render_footer(); return; } ?>
<p class="muted small"><?= e(t('dmg.admin_note')) ?></p>
<?php if ($more): ?><p class="alert alert-info"><?= e(t('gs.newest', ['n' => $max])) ?></p><?php endif; ?>
<section class="card tblkeep">
  <?php if (!$rows): ?><p class="empty"><?= e($none) ?></p><?php endif; ?>
  <?php foreach ($rows as $o): $bc = $o['status'] === 'approved' ? 'b-green' : ($o['status'] === 'rejected' ? 'b-red' : 'b-amber'); ?>
  <details class="ocard" <?= $o['status'] === 'pending' ? 'open' : '' ?>>
    <summary>
      <span class="oc-code mono">#<?= seq_no('damage_returns', (int)$o['id']) ?></span>
      <span class="oc-cust"><?= e($o['stall_name']) ?> · <?= e($o['by_name']) ?><small><?= e(fmt_dt(strtotime($o['created_at']))) ?></small></span>
      <span class="badge <?= $bc ?>"><?= e(t('dmg.status_' . $o['status'])) ?></span>
    </summary>
    <div class="ocard-body">
      <?php $dq = 0; $da = 0.0; ?>
      <table class="rtable"><thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.qty')) ?></th><th class="num"><?= e(t('th.price')) ?></th><th class="num"><?= e(t('th.amount')) ?></th></tr></thead><tbody>
        <?php foreach ($lines[$o['id']] ?? [] as $l): $dq += (int)$l['qty']; $da += $l['total']; ?><tr><td data-label="<?= e(t('th.item')) ?>"><?= e($l['item_name']) ?></td><td data-label="<?= e(t('th.qty')) ?>" class="num"><?= (int)$l['qty'] ?></td><td data-label="<?= e(t('th.price')) ?>" class="num"><?= e(money($l['unit'])) ?></td><td data-label="<?= e(t('th.amount')) ?>" class="num"><?= e(money($l['total'])) ?></td></tr><?php endforeach; ?>
        <tr class="dmg-total"><td><b><?= e(t('common.total')) ?></b></td><td class="num"><b><?= $dq ?></b></td><td></td><td class="num"><b><?= e(money($da)) ?></b></td></tr>
      </tbody></table>
      <?php if ($o['status'] === 'pending'): ?>
      <form method="post" class="dmg-act"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
        <button class="btn btn-primary" name="action" value="approve"><?= e(t('dmg.approve')) ?></button>
        <button class="btn btn-ghost" name="action" value="reject"><?= e(t('dmg.reject')) ?></button>
      </form>
      <?php elseif ($o['decided_at']): ?><p class="muted small"><?= e(t('dmg.decided_' . $o['status'], ['name' => $o['dec_name'] ?? '', 'at' => fmt_dt(strtotime($o['decided_at']))])) ?></p><?php endif; ?>
    </div>
  </details>
  <?php endforeach; ?>
</section>
<?php endif; ?>
<?php render_footer(); ?>
