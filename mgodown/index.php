<?php
// Raw Material Godown Admin: ONE combined list of the raw items of every accepted order and separate order that still have to be sent (of any day). He may change the quantity to send (+ / -); it leaves the raw material stock.
// Every item has its own buttons: Partial accept = the typed quantity is sent and the rest of this item stays in the list; Full accept = the typed quantity is sent and this item is finished, even when it was less than ordered. An order is finished when all its items are.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/mfg.php';
$me = require_login(['mgodown']);
$pdo = db(); $mine = mfg_ready() ? mfg_link_sql((int)$me['id']) : '';   // only the Manufacturers he is connected with (Users page)
$sr = mfg_stock_ready(); $pr = mfg_part_ready(); $ir = mfg_int_ready();
if ($pr && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify(); [$do, $key] = array_pad(explode(':', is_string($_POST['do'] ?? null) ? $_POST['do'] : '', 2), 2, ''); $post = (array)($_POST['qty'] ?? []); $str = fn($x) => is_string($x) ? trim($x) : '';
    $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $str($_POST['ids'][$key] ?? null)))))); sort($ids);   // exactly the orders behind the row he saw: one that was accepted a second ago waits for the next click
    $keep = array_filter(array_map($str, $post), fn($x) => $x !== '');   // the other typed quantities stay in their boxes
    if (!$ids || !in_array($do, ['partial', 'full'], true)) flash(t('mfg.err_changed'), 'error');
    else {
        $in = implode(',', $ids); $part = $do === 'partial'; $pdo->beginTransaction();
        try {
            $q = $pdo->prepare("SELECT o.id FROM mfg_orders o WHERE o.event_id = ? AND o.status = 'accepted' AND o.dispatch_id IS NULL$mine AND o.id IN ($in) ORDER BY o.id FOR UPDATE"); $q->execute([ev()]);
            $r = null; if (count($q->fetchAll()) === count($ids)) foreach (mfg_combined($pdo, $ids, true) as $x) if ($x['bom_item_id'] . '-' . $x['unit'] === $key) $r = $x;
            if (!$r || $r['ids'] !== $in || mfg_q($r['left']) !== $str($_POST['left'][$key] ?? null)) throw new RuntimeException(t('mfg.err_changed'));   // another accept in the meantime (double click, second person)
            $bid = (int)$r['bom_item_id']; $need = (float)$r['left']; $v = $str($post[$key] ?? null); if ($v === '') $v = '0';
            if (!is_numeric($v) || $v < 0 || $v > 9999999) throw new RuntimeException(t('mfg.err_qty'));
            $v = round((float)$v, 3); if ($part && $v <= 0) throw new RuntimeException(t('mfg.err_zero'));   // Full accept with 0 = finish the item without sending
            $give = mfg_q($v) === mfg_q($need) ? $need : $v; if ($need - $give < 0.0005) $part = false;   // the box shows 3 decimals: the same number = everything that is left
            $pdo->prepare('INSERT INTO mfg_dispatches (event_id, created_by, is_partial) VALUES (?,?,?)')->execute([ev(), (int)$me['id'], (int)$part]); $did = (int)$pdo->lastInsertId();
            $pdo->prepare('INSERT INTO mfg_dispatch_items (dispatch_id, bom_item_id, name, unit, need_qty, qty) VALUES (?,?,?,?,?,?)')->execute([$did, $bid, $r['name'], $r['unit'], $need, $v]);
            if ($v > 0) {
                $take = $pdo->prepare('UPDATE bom_items SET stock = stock - ? WHERE id = ? AND event_id = ? AND stock >= ?'); $take->execute([$v, $bid, ev(), $v]);
                if ($take->rowCount() !== 1) { $s = $pdo->prepare('SELECT stock FROM bom_items WHERE id = ?'); $s->execute([$bid]); throw new RuntimeException(t('rms.err_short', ['name' => $r['name'], 'n' => mfg_q($s->fetchColumn()) . ' ' . bom_unit($r['unit'])])); }
                $pdo->prepare('INSERT INTO mfg_stock_log (event_id, bom_item_id, qty, user_id, dispatch_id) VALUES (?,?,?,?,?)')->execute([ev(), $bid, -$v, (int)$me['id'], $did]);
            }
            // the oldest order gets its quantity first; more than ordered goes to the last one
            $q = $pdo->prepare("SELECT n.id, n.order_id, n.qty, COALESCE(n.sent_qty, 0) AS sent, o.decided_by FROM mfg_needs n JOIN mfg_orders o ON o.id = n.order_id WHERE n.order_id IN ($in) AND n.bom_item_id = ? AND n.unit = ? AND " . MFG_OPEN_NEED . ' ORDER BY n.order_id, n.id'); $q->execute([$bid, $r['unit']]); $ns = $q->fetchAll();
            $up = $pdo->prepare('UPDATE mfg_needs SET sent_qty = ?, is_closed = ? WHERE id = ?'); $g = $give; $to = $from = $miss = 0.0;
            foreach ($ns as $i => $n) { $x = $i === count($ns) - 1 ? $g : min($g, (float)$n['qty'] - (float)$n['sent']); $g = max(0, $g - $x); $up->execute([round((float)$n['sent'] + $x, 4), $part ? 0 : 1, (int)$n['id']]);
                $d = round((float)$n['sent'] + $x - (float)$n['qty'], 4); if (!$ir || $part || abs($d) < 0.0005) continue;   // internal godown of the Manufacturer: more than needed goes in, what is missing comes out
                $mv = mfg_int_move($pdo, (int)$n['decided_by'], $bid, $d, (int)$n['id'], (int)$n['order_id'], $did); if ($d > 0) $to += $mv; else { $from -= $mv; $miss += -$d + $mv; }
            }
            $lk = $pdo->prepare('INSERT INTO mfg_dispatch_orders (dispatch_id, order_id) VALUES (?,?)'); foreach ($ids as $i) $lk->execute([$did, $i]);
            $pdo->prepare("UPDATE mfg_orders o SET o.dispatch_id = ? WHERE o.event_id = ? AND o.id IN ($in) AND NOT EXISTS (SELECT 1 FROM mfg_needs n WHERE n.order_id = o.id AND " . MFG_OPEN_NEED . ')')->execute([$did, ev()]);   // every item is finished = the order is finished
            $pdo->commit(); unset($keep[$key]); $u = ' ' . bom_unit($r['unit']); flash(t($part ? 'mfg.item_part' : 'mfg.item_full', ['name' => $r['name'], 'a' => mfg_q($v) . $u, 'b' => mfg_q($need - $give) . $u])
                . ($to > 0 ? ' ' . t('mfg.int_to', ['n' => mfg_q($to) . $u]) : '') . ($from > 0 ? ' ' . t('mfg.int_from', ['n' => mfg_q($from) . $u]) : '') . ($from > 0 && $miss > 0.0005 ? ' ' . t('mfg.int_miss', ['n' => mfg_q($miss) . $u]) : ''));
        } catch (RuntimeException $e) { if ($pdo->inTransaction()) $pdo->rollBack(); $dbe = $e instanceof PDOException; if ($dbe) error_log('[OMS mfg accept raw] ' . $e->getMessage()); flash($dbe ? t('api.server') : $e->getMessage(), 'error');
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS mfg accept raw] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
    }
    $_SESSION['mg_keep'] = $keep; redirect('mgodown/index.php');
}
$keep = (array)($_SESSION['mg_keep'] ?? []); unset($_SESSION['mg_keep']);
$open = $sum = $done = $stk = $int = [];
if (mfg_ready()) {
    $open = mfg_orders($pdo, "o.status = 'accepted' AND o.dispatch_id IS NULL" . $mine, [], 'o.id', 2000); $sum = mfg_combined($pdo, array_keys($open), true);
    $int = mfg_int_stock($pdo, array_unique(array_column($open, 'decided_by')));
    if ($sr) $stk = array_map(fn($r) => (float)$r['stock'], mfg_stock_rows($pdo));
    $lq = fn($d) => $pr ? "SELECT o.id FROM mfg_dispatch_orders x JOIN mfg_orders o ON o.id = x.order_id WHERE x.dispatch_id = $d" : "SELECT o.id FROM mfg_orders o WHERE o.dispatch_id = $d";   // the orders of a dispatch
    $q = $pdo->prepare('SELECT d.*, u.name AS by_name FROM mfg_dispatches d LEFT JOIN users u ON u.id = d.created_by WHERE d.event_id = ?' . ($mine !== '' ? ' AND EXISTS (' . $lq('d.id') . $mine . ')' : '') . ' ORDER BY d.id DESC LIMIT 50'); $q->execute([ev()]);
    foreach ($q->fetchAll() as $d) {
        $oi = array_map('intval', $pdo->query($lq((int)$d['id']) . ' ORDER BY o.id')->fetchAll(PDO::FETCH_COLUMN));
        $it = $sr ? by_code($pdo->query('SELECT bom_item_id, name, unit, need_qty, qty FROM mfg_dispatch_items WHERE dispatch_id = ' . (int)$d['id'] . ' ORDER BY name')->fetchAll(), 'bom_item_id', '', 'bom_items') : [];
        if (!$it) $it = array_map(fn($r) => ['name' => $r['name'], 'unit' => $r['unit'], 'need_qty' => $r['q'], 'qty' => $r['q']], mfg_combined($pdo, $oi));   // sent before the stock was used
        $done[] = $d + ['orders' => $oi, 'items' => $it, 'part' => !empty($d['is_partial'])];
    }
}
$got = (bool)array_filter($sum, fn($r) => (float)$r['got'] > 0);   // something was accepted before: show what is already sent and what is left
$v = fn($n) => (float)$n > 0.0004 ? e(mfg_q($n)) : '<span class="muted">—</span>';
render_header(t('mfg.combined'), 'mgd');
?>
<h1 class="page-title"><?= e(t('mfg.combined')) ?></h1>
<?php if (!mfg_ready()): ?><div class="alert alert-error"><?= e(t('mfg.err_sql')) ?></div><?php else: ?>
<section class="card"><h2><?= e(t('mfg.to_send')) ?> <span class="muted">(<?= e(t('mfg.n_orders', ['n' => count($open)])) ?>)</span></h2>
  <p>🏭 <?= e(t('role.maker')) ?>: <b><?= e(mfg_link_names((int)$me['id'])) ?></b></p>
  <p class="muted small"><?= e(t('mfg.comb_note')) ?></p>
  <?php if (!$pr): ?><p class="alert alert-error"><?= e(t($sr ? 'mfg.err_sql93' : 'rms.err_sql')) ?></p><?php endif; ?>
  <?php if ($ir): ?><p class="muted small"><?= e(t('mfg.int_raw')) ?></p><?php elseif ($pr): ?><p class="alert alert-info">ℹ️ <?= e(t('mfg.int_sql')) ?></p><?php endif; ?>
  <?php if (!$open): ?><p class="empty"><?= e(t('mfg.none_send')) ?></p><?php else: ?>
  <form method="post" id="mfSend" data-all="<?= e(t('mfg.confirm_all')) ?>" data-partial="<?= e(t('mfg.confirm_part')) ?>" data-full="<?= e(t('mfg.confirm_full')) ?>" data-into="<?= e(t('mfg.int_to')) ?>" data-from="<?= e(t('mfg.int_from')) ?>"><?= csrf_field() ?>
  <table class="rtable mf-full"><thead><tr><th>#</th><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('mfg.from_orders')) ?></th><th class="num"><?= e(t('mfg.separate')) ?></th><th class="num"><?= e(t('common.total')) ?></th><?php if ($got): ?><th class="num"><?= e(t('mfg.th_got')) ?></th><th class="num"><?= e(t('mfg.th_left')) ?></th><?php endif; ?><?php if ($pr): ?><th class="num"><?= e(t('rms.stock')) ?></th><?php if ($ir): ?><th class="num"><?= e(t('mfg.int')) ?></th><?php endif; ?><th class="num"><?= e(t('mfg.send_qty')) ?></th><th class="num"><?= e(t('mfg.accept')) ?></th><?php endif; ?></tr></thead><tbody>
  <?php foreach ($sum as $k => $r): $st = (float)($stk[(int)$r['bom_item_id']] ?? 0); $u = bom_unit($r['unit']); $key = $r['bom_item_id'] . '-' . $r['unit']; $left = mfg_q($r['left']); ?><tr<?= $pr ? ' class="mf-send" data-int="' . ($ir ? e(mfg_q($int[(int)$r['bom_item_id']] ?? 0)) : '') . '" data-stock="' . e(mfg_q($st)) . '" data-left="' . e($left) . '" data-name="' . e($r['name']) . '" data-unit="' . e($u) . '"' : '' ?>><td data-label="#"><?= $k + 1 ?></td><td data-label="<?= e(t('th.item')) ?>"><b><?= e($r['name']) ?></b></td><td data-label="<?= e(t('mfg.from_orders')) ?>" class="num"><?= $v($r['o']) ?></td><td data-label="<?= e(t('mfg.separate')) ?>" class="num"><?= $v($r['s']) ?></td><td data-label="<?= e(t('common.total')) ?>" class="num"><span><b class="<?= $got ? '' : 'mf-tot' ?>"><?= e(mfg_q($r['q'])) ?></b> <?= e($u) ?></span></td>
    <?php if ($got): ?><td data-label="<?= e(t('mfg.th_got')) ?>" class="num"><?= $v($r['got']) ?></td><td data-label="<?= e(t('mfg.th_left')) ?>" class="num"><span><b class="mf-tot"><?= e($left) ?></b> <?= e($u) ?></span></td><?php endif; ?>
    <?php if ($pr): ?><td data-label="<?= e(t('rms.stock')) ?>" class="num"><span class="mf-stk"><?= e(mfg_q($st) . ' ' . $u) ?></span></td><?php if ($ir): ?><td data-label="<?= e(t('mfg.int')) ?>" class="num"><?= ($is = $int[(int)$r['bom_item_id']] ?? 0) > 0.0004 ? e(mfg_q($is) . ' ' . $u) : '<span class="muted">—</span>' ?></td><?php endif; ?><td data-label="<?= e(t('mfg.send_qty')) ?>" class="num"><span class="mf-step"><button type="button" class="btn btn-outline" data-d="-1" aria-label="−1 <?= e($r['name']) ?>">−</button><input type="number" name="qty[<?= e($key) ?>]" value="<?= e($keep[$key] ?? $left) ?>" min="0" max="9999999" step="0.001" inputmode="decimal" aria-label="<?= e($r['name'] . ' - ' . t('mfg.send_qty')) ?>"><button type="button" class="btn btn-outline" data-d="1" aria-label="+1 <?= e($r['name']) ?>">+</button> <?= e($u) ?></span></td>
    <td data-label="<?= e(t('mfg.accept')) ?>" class="num"><input type="hidden" name="ids[<?= e($key) ?>]" value="<?= e($r['ids']) ?>"><input type="hidden" name="left[<?= e($key) ?>]" value="<?= e($left) ?>"><span class="mf-acc"><button class="btn btn-outline btn-sm" name="do" value="partial:<?= e($key) ?>" formnovalidate aria-label="<?= e($r['name'] . ' - ' . t('mfg.part')) ?>"><?= e(t('mfg.part')) ?></button><button class="btn btn-primary btn-sm" name="do" value="full:<?= e($key) ?>" formnovalidate aria-label="<?= e($r['name'] . ' - ' . t('mfg.full')) ?>"><?= e(t('mfg.full')) ?></button></span></td><?php endif; ?></tr>
  <?php endforeach; ?></tbody></table>
  <p class="rcp-err" id="mfShort" hidden><?= e(t('rms.short')) ?></p></form>
  <details class="mf-det"><summary><?= e(t('mfg.which')) ?></summary><?php mfg_history($open); ?></details><?php endif; ?>
</section>
<section class="card"><h2><?= e(t('mfg.sent_list')) ?></h2>
  <?php if (!$done): ?><p class="empty"><?= e(t('mfg.none')) ?></p><?php endif; ?>
  <?php foreach ($done as $d): ?><details class="mf-det mf-card"><summary><b>#<?= (int)$d['id'] ?></b> <?php if ($pr): ?><span class="badge <?= $d['part'] ? 'b-amber' : 'b-green' ?>"><?= e(t($d['part'] ? 'mfg.part' : 'mfg.full')) ?></span><?php endif; ?> <?= e(fmt_dt(strtotime($d['created_at']))) ?> <span class="muted small"><?= e($d['by_name'] ?? '—') ?> · <?= e(t('mfg.n_orders', ['n' => count($d['orders'])])) ?>: <?= e(implode(', ', array_map(fn($x) => '#' . $x, $d['orders']))) ?></span><?php if (count($d['items']) === 1): $r = $d['items'][0]; ?> <span class="rcp-chip"><?= e($r['name']) ?> <b><?= e(mfg_q($r['qty'])) ?></b> <?= e(bom_unit($r['unit'])) ?></span><?php endif; ?></summary>
    <table class="rtable mf-full"><thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('mfg.th_need')) ?></th><th class="num"><?= e(t('mfg.th_sent')) ?></th><th class="num"><?= e(t($d['part'] ? 'mfg.th_left' : 'mfg.th_not')) ?></th></tr></thead><tbody>
    <?php foreach ($d['items'] as $r): $u = bom_unit($r['unit']); ?><tr><td data-label="<?= e(t('th.item')) ?>"><b><?= e($r['name']) ?></b></td><td data-label="<?= e(t('mfg.th_need')) ?>" class="num"><?= e(mfg_q($r['need_qty']) . ' ' . $u) ?></td><td data-label="<?= e(t('mfg.th_sent')) ?>" class="num"><b><?= e(mfg_q($r['qty']) . ' ' . $u) ?></b></td><td data-label="<?= e(t($d['part'] ? 'mfg.th_left' : 'mfg.th_not')) ?>" class="num"><?= $v((float)$r['need_qty'] - (float)$r['qty']) ?></td></tr><?php endforeach; ?></tbody></table></details><?php endforeach; ?>
</section>
<?php endif; ?>
<?php render_footer(['mfg.js']); ?>
