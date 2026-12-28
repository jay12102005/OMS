<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/items.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['stall_admin', 'super_admin']);
$stall = stall_ctx($me);
$sid = (int)$stall['id'];
$pdo = db();
$self = 'stall/stock.php' . ($me['role'] === 'super_admin' ? '?stall=' . $sid : '');

$st = $pdo->prepare(stock_order_items_sql(true, (int)$sid)); $st->execute([$sid, $sid, $sid]);   // order page: today's menu of this stall only
$items = $st->fetchAll();
$kids = stock_children(array_column(array_filter($items, fn($x) => (int)$x['stock_only'] === 1), 'id'));   // stock item => the items it is used for
$pools = [];   // stock the stall holds of a stock item FOR each item: [stock item][item] => pieces
if (spf_ready()) { $pq = $pdo->prepare('SELECT stock_item_id, item_id, qty FROM stall_stock_for WHERE stall_id = ?'); $pq->execute([$sid]); foreach ($pq->fetchAll() as $r) $pools[(int)$r['stock_item_id']][(int)$r['item_id']] = (int)$r['qty']; }
$gdrSubj = gdr_active() ? array_flip(gdr_subject_ids()) : []; $gdrClosed = $gdrSubj && gdr_t1_passed(); $gdrT1 = gdr_t('gdr_t1');   // Godown reset: after time 1 the stall admin can no longer add stock for these items
$stallCats = stall_cats($sid);   // only the categories ticked for this stall
$items = array_values(array_filter($items, fn($x) => in_array($x['category'] ?? 'nasta', $stallCats, true)));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['act'] ?? '') === 'add') {   // DIRECT stock: for the items that are OFF in the godown the stall admin adds the stock to his own stall (nothing is taken from the godown)
    csrf_verify();
    $byId = array_column(array_filter($items, fn($x) => !gd_item_on((int)$x['id'], (string)($x['category'] ?? 'nasta')) && !($gdrClosed && isset($gdrSubj[(int)$x['id']]))), null, 'id');
    $lines = []; $forMap = [];
    foreach ((array)($_POST['addfor'] ?? []) as $id => $by) {
        $id = (int)$id; if (!isset($byId[$id]) || empty($kids[$id]) || !is_array($by)) continue;
        $names = array_column($kids[$id], 'name', 'id'); $tot = 0;
        foreach ($by as $kid => $q) {
            $kid = (int)$kid; $q = trim((string)$q);
            if ($q === '' || !isset($names[$kid])) continue;
            if (!preg_match('/^\d{1,6}$/', $q)) { $lines = null; break 2; }
            if ((int)$q > 0) { $forMap[$id][$kid] = (int)$q; $tot += (int)$q; }
        }
        if ($tot > 0) $lines[$id] = $tot;
    }
    if ($lines !== null) foreach ((array)($_POST['add'] ?? []) as $id => $q) {
        $id = (int)$id; $q = trim((string)$q);
        if ($q === '' || !isset($byId[$id]) || !empty($kids[$id])) continue;
        if (!preg_match('/^\d{1,6}$/', $q)) { $lines = null; break; }
        if ((int)$q > 0) $lines[$id] = (int)$q;
    }
    if (!dst_ready()) flash(t('gd.need_sql'), 'error');
    elseif ($lines === null) flash(t('so.err_qty'), 'error');
    elseif (!$lines) flash(t('so.err_empty'), 'error');
    else {
        $pdo->beginTransaction();
        try {
            ksort($lines);
            $give = $pdo->prepare('INSERT INTO stall_items (item_id, stall_id, stock) VALUES (?,?,?) ON DUPLICATE KEY UPDATE stock = stock + VALUES(stock)');
            $log = $pdo->prepare('INSERT INTO stall_direct_stock (stall_id, item_id, item_name, qty, added_by) VALUES (?,?,?,?,?)');
            foreach ($lines as $id => $q) {
                $give->execute([$id, $sid, $q]); $log->execute([$sid, $id, $byId[$id]['name'], $q, $me['id']]);
                if (!empty($forMap[$id])) pool_add($pdo, $sid, (int)$id, $forMap[$id]);
            }
            $pdo->commit(); flash(t('gd.added', ['n' => count($lines), 'q' => array_sum($lines)]));
        } catch (Throwable $e) { $pdo->rollBack(); error_log('[OMS direct stock] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
    }
    redirect($self);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $byId = array_column(array_filter($items, fn($x) => gd_item_on((int)$x['id'], (string)($x['category'] ?? 'nasta'))), null, 'id');   // OFF items cannot be ordered from the godown
    $lines = []; $forMap = [];
    foreach ((array)($_POST['for'] ?? []) as $id => $by) {   // a stock item that is used for items: the quantity per item (the line total = their sum)
        $id = (int)$id; if (!isset($byId[$id]) || empty($kids[$id]) || !is_array($by)) continue;
        $names = array_column($kids[$id], 'name', 'id'); $tot = 0;
        foreach ($by as $kid => $q) {
            $kid = (int)$kid; $q = trim((string)$q);
            if ($q === '' || !isset($names[$kid])) continue;
            if (!preg_match('/^\d{1,6}$/', $q)) { $lines = null; break 2; }
            if ((int)$q > 0) { $forMap[$id][$kid] = [$names[$kid], (int)$q]; $tot += (int)$q; }
        }
        if ($tot > 0) $lines[$id] = $tot;
    }
    if ($lines !== null) foreach ((array)($_POST['qty'] ?? []) as $id => $q) {
        $id = (int)$id; $q = trim((string)$q);
        if ($q === '' || !isset($byId[$id]) || !empty($kids[$id])) continue;
        if (!preg_match('/^\d{1,6}$/', $q)) { $lines = null; break; }
        if ((int)$q > 0) $lines[$id] = (int)$q;
    }
    if ($lines === null) flash(t('so.err_qty'), 'error');
    elseif (!$lines) flash(t('so.err_empty'), 'error');
    else {
        $pdo->beginTransaction();
        try {
            // the stock is taken from the central stock right now (so two stalls can never order the same packets); not enough => whole order refused
            ksort($lines);
            $take = $pdo->prepare('UPDATE items SET warehouse_stock = warehouse_stock - ? WHERE id = ? AND warehouse_stock >= ?');
            foreach ($lines as $id => $q) {
                $take->execute([$q, $id, $q]);
                if ($take->rowCount() !== 1) {
                    $left = $pdo->prepare('SELECT warehouse_stock FROM items WHERE id = ?'); $left->execute([$id]); $left = (int)$left->fetchColumn();
                    throw new RuntimeException($left < 1 ? t('so.err_wh_none', ['name' => $byId[$id]['name']]) : t('so.err_wh_only', ['name' => $byId[$id]['name'], 'n' => $left]));
                }
                wh_log($pdo, (int)$id, (int)$q, 'out');
            }
            $pdo->prepare('INSERT INTO stock_orders (stall_id, created_by) VALUES (?,?)')->execute([$sid, $me['id']]);
            $oid = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare('INSERT INTO stock_order_items (stock_order_id, item_id, item_name, qty) VALUES (?,?,?,?)');
            $insF = sil_ready() ? $pdo->prepare('INSERT INTO stock_order_for (stock_order_item_id, item_id, item_name, qty) VALUES (?,?,?,?)') : null;
            foreach ($lines as $id => $q) {
                $ins->execute([$oid, $id, $byId[$id]['name'], $q]); $lid = (int)$pdo->lastInsertId();
                if ($insF) foreach ($forMap[$id] ?? [] as $kid => $fx) $insF->execute([$lid, $kid, $fx[0], $fx[1]]);
            }
            $pdo->commit();
            flash(t('so.placed', ['id' => seq_no('stock_orders', $oid)]));
            // phone / browser notification to the Godown Admin(s) of this event: a new stock order is waiting
            require_once __DIR__ . '/../includes/push.php';
            $sn = $pdo->prepare('SELECT name FROM stalls WHERE id = ?'); $sn->execute([$sid]);
            push_to_users_later(section_staff_ids('stock', ev()), ['title' => t('so.push_title'), 'body' => t('so.push_body', ['stall' => (string)$sn->fetchColumn(), 'id' => seq_no('stock_orders', $oid), 'n' => count($lines), 'q' => array_sum($lines)]),
                'url' => url('stock/index.php'), 'tag' => 'so-' . $oid, 'icon' => url('assets/logo.png')]);
        } catch (RuntimeException $e) { $pdo->rollBack(); flash($e->getMessage(), 'error');
        } catch (Throwable $e) { $pdo->rollBack(); error_log('[OMS stock order] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
    }
    redirect($self);
}

$day = day_pick(); $par = [$sid]; $dw = day_sql('COALESCE(so.dispatched_at, so.created_at)', $day, $par, "so.status = 'pending'");   // an order still waiting is always shown
$st = $pdo->prepare('SELECT so.*, u.name AS by_name, d.name AS disp_name FROM stock_orders so JOIN users u ON u.id = so.created_by LEFT JOIN users d ON d.id = so.dispatched_by
                     WHERE so.stall_id = ?' . $dw . ' ORDER BY so.id DESC LIMIT 200');
$st->execute($par); $orders = $st->fetchAll();
$lines = [];
if ($orders) {
    $ids = array_column($orders, 'id');
    $q = $pdo->prepare('SELECT * FROM stock_order_items WHERE stock_order_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id'); $q->execute($ids);
    foreach (by_code($q->fetchAll()) as $r) $lines[$r['stock_order_id']][] = $r;
}
$forBy = so_for_map(array_map(fn($l) => (int)$l['id'], array_merge([], ...array_values($lines))));
$dirHist = []; if (dst_ready()) { $par2 = [$sid]; $dw2 = day_sql('d.created_at', $day, $par2); $dq = $pdo->prepare('SELECT d.*, u.name AS by_name FROM stall_direct_stock d JOIN users u ON u.id = d.added_by WHERE d.stall_id = ?' . $dw2 . ' ORDER BY d.id DESC LIMIT 200'); $dq->execute($par2); $dirHist = $dq->fetchAll(); }
$flow = stall_item_flow($pdo, [$sid], $day[0] === 'all' ? '' : $day[0], $day[0] === 'all' ? '' : $day[0]);   // sold / unsold / suspected of every item of this stall: of the picked date (All dates = whole event)
render_header(t('nav.stock_order'), 'stock');
render_stall_bar($me, $stall, 'stock');
?>
<h1 class="page-title"><?= e(t('nav.stock_order')) ?></h1>
<div class="toolbar"><div class="pills"><a class="pill active" href="<?= e(url($self)) ?>"><?= e(t('nav.stock_order')) ?></a><a class="pill" href="<?= e(url('stall/stock_return.php' . ($me['role'] === 'super_admin' ? '?stall=' . $sid : ''))) ?>">↩ <?= e(t('nav.stock_return')) ?></a></div></div>

<section class="card tblkeep">
  <h2><?= e(t('so.flow_title')) ?></h2>
  <?= day_bar($day) ?>
  <?php if (!$items): ?><p class="empty"><?= e(t('items.empty')) ?></p><?php else: ?>
  <?php foreach ($stallCats as $c): $ci = array_values(array_filter($items, fn($x) => ($x['category'] ?? 'nasta') === $c)); if (!$ci) continue; ?>
  <details class="so-cat card-lite">
    <summary class="sub-title"><span><?= cat_icon($c) ?> <?= e(cat_name($c)) ?> <span class="muted">(<?= count($ci) ?>)</span></span></summary>
    <div class="st-wrap"><table class="rtable flow-table">
      <thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('so.flow_godown')) ?></th><th class="num"><?= e(t('so.flow_stall')) ?></th><th class="num"><?= e(t('so.flow_sold')) ?></th><th class="num"><?= e(t('so.flow_unsold')) ?></th><?php if (suspect_on()): ?><th class="num"><?= e(t('so.flow_susp')) ?></th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach ($ci as $i): $f = $flow[(int)$i['id']] ?? ['sold' => 0, 'unsold' => 0, 'susp' => 0]; ?>
        <tr><td data-label="<?= e(t('th.item')) ?>"><b><?= e($i['name']) ?></b></td>
          <td data-label="<?= e(t('so.flow_godown')) ?>" class="num"><?= number_format((int)$i['warehouse_stock']) ?></td>
          <td data-label="<?= e(t('so.flow_stall')) ?>" class="num"><?= number_format((int)$i['stock']) ?></td>
          <td data-label="<?= e(t('so.flow_sold')) ?>" class="num"><?= number_format($f['sold']) ?></td>
          <td data-label="<?= e(t('so.flow_unsold')) ?>" class="num"><?= number_format($f['unsold']) ?></td>
          <?php if (suspect_on()): ?><td data-label="<?= e(t('so.flow_susp')) ?>" class="num"><?= number_format($f['susp']) ?></td><?php endif; ?></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </details>
  <?php endforeach; ?>
  <p class="muted small"><?= e(t('so.flow_note')) ?></p>
  <?php endif; ?>
</section>

<section class="card tblkeep">
  <h2><?= e(t('so.new_title')) ?></h2>
  <?php if (!$items): ?><p class="empty"><?= e(t('items.empty')) ?></p><?php else: ?>
  <form method="post">
    <?= csrf_field() ?>
    <?php foreach ($stallCats as $c): $ci = array_values(array_filter($items, fn($x) => ($x['category'] ?? 'nasta') === $c));
      $__menuI = array_values(array_filter($ci, fn($x) => empty($x['stock_only']))); $__soI = array_values(array_filter($ci, fn($x) => !empty($x['stock_only']))); $ci = array_merge($__menuI, $__soI); $__both = $__menuI && $__soI; ?>
    <details class="so-cat card-lite">
    <summary class="sub-title"><span><?= cat_icon($c) ?> <?= e(cat_name($c)) ?> <span class="muted">(<?= count($ci) ?>)</span></span> <span class="badge b-green so-sel" hidden></span></summary>
    <?php if (!$ci): ?><p class="empty"><?= e(t('items.empty')) ?></p><?php else: ?>
    <?php if ($__both): /* the menu items are shown first; the stock-only items are one tap away */ ?>
    <div class="so-tabs"><button type="button" class="on" data-so="m" aria-pressed="true"><?= e(t('so.grp_menu')) ?> (<?= count($__menuI) ?>)<b hidden></b></button><button type="button" data-so="s" aria-pressed="false"><?= e(t('so.grp_stock')) ?> (<?= count($__soI) ?>)<b hidden></b></button></div>
    <?php endif; ?>
    <table class="rtable so-table so-priced">
      <thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.price')) ?></th><th class="num"><?= e(t('so.current_stock')) ?></th><th class="num"><?= e(t('so.available')) ?></th><th class="num"><?= e(t('so.order_qty')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($ci as $i): ?>
        <tr<?php if ($__both): ?> data-sog="<?= $i['stock_only'] ? 's' : 'm' ?>"<?= $i['stock_only'] ? ' hidden' : '' ?><?php endif; ?>>
          <td data-label="<?= e(t('th.item')) ?>"><b><?= e($i['name']) ?></b><?= item_code_tag($i) ?><?= $i['stock_only'] ? ' <span class="badge b-grey">' . e(t('so.stock_only_badge')) . '</span>' : '' ?></td>
          <td data-label="<?= e(t('th.price')) ?>" class="num"><?= (float)$i['price'] > 0 ? '<b>' . e(money($i['price']) . mp_more((int)$i['id'], (float)$i['price'], ctry_alt($sid))) . '</b>' : '–' ?></td>
          <td data-label="<?= e(t('so.current_stock')) ?>" class="num"><?= number_format((int)$i['stock']) ?></td>
          <?php $__direct = !gd_item_on((int)$i['id'], (string)($i['category'] ?? 'nasta')); $__anyDirect = ($__anyDirect ?? false) || $__direct; ?>
          <?php if ($__direct && $gdrClosed && isset($gdrSubj[(int)$i['id']])): ?>
          <td data-label="<?= e(t('so.available')) ?>" class="num"><span class="badge b-blue"><?= e(t('gd.direct')) ?></span></td>
          <td data-label="<?= e(t('so.order_qty')) ?>" class="num"><span class="badge b-grey"><?= e(t('gdr.closed', ['t' => $gdrT1])) ?></span></td>
          <?php elseif ($__direct): ?>
          <td data-label="<?= e(t('so.available')) ?>" class="num"><span class="badge b-blue"><?= e(t('gd.direct')) ?></span></td>
          <td data-label="<?= e(t('so.order_qty')) ?>" class="num"><?php if (!empty($kids[(int)$i['id']])): ?><div class="so-for" data-max="999999"><div class="muted small"><?= e(t('gd.direct_for')) ?></div>
              <?php foreach ($kids[(int)$i['id']] as $k): ?><label class="so-for-row"><span><?= e($k['name']) ?></span><input class="so-qty so-fq gd-add" type="number" name="addfor[<?= (int)$i['id'] ?>][<?= (int)$k['id'] ?>]" min="0" max="999999" step="1" inputmode="numeric" placeholder="0"></label><?php endforeach; ?></div>
            <?php else: ?><input class="so-qty gd-add" type="number" name="add[<?= (int)$i['id'] ?>]" min="0" max="999999" step="1" inputmode="numeric" placeholder="0" aria-label="<?= e(t('gd.direct_add')) ?>"><?php endif; ?></td>
          <?php else: ?>
          <td data-label="<?= e(t('so.available')) ?>" class="num"><?= (int)$i['warehouse_stock'] > 0 ? '<b>' . number_format((int)$i['warehouse_stock']) . '</b>' : '<span class="badge b-grey">' . e(t('so.wh_out')) . '</span>' ?></td>
          <td data-label="<?= e(t('so.order_qty')) ?>" class="num"><?php if ((int)$i['warehouse_stock'] < 1): ?><span class="muted small"><?= e(t('so.cannot_order')) ?></span>
            <?php elseif (!empty($kids[(int)$i['id']])): ?><div class="so-for" data-max="<?= (int)$i['warehouse_stock'] ?>"><div class="muted small"><?= e(t('sf.which')) ?></div>
              <?php foreach ($kids[(int)$i['id']] as $k): ?><label class="so-for-row"><span><?= e($k['name']) ?><?php if (isset($pools[(int)$i['id']][(int)$k['id']])): ?> <small class="muted">(<?= e(t('so.current_stock')) ?>: <?= (int)$pools[(int)$i['id']][(int)$k['id']] ?>)</small><?php endif; ?></span><input class="so-qty so-fq" type="number" name="for[<?= (int)$i['id'] ?>][<?= (int)$k['id'] ?>]" min="0" max="<?= (int)$i['warehouse_stock'] ?>" step="1" inputmode="numeric" placeholder="0" aria-label="<?= e($k['name']) ?>"></label><?php endforeach; ?></div>
            <?php else: ?><input class="so-qty" type="number" name="qty[<?= (int)$i['id'] ?>]" min="0" max="<?= (int)$i['warehouse_stock'] ?>" step="1" inputmode="numeric" placeholder="0" data-max="<?= (int)$i['warehouse_stock'] ?>" aria-label="<?= e(t('so.order_qty')) ?>: <?= e($i['name']) ?>"><?php endif; ?></td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
    </details>
    <?php endforeach; ?>
    <div class="so-actions"><button class="btn btn-primary btn-lg" name="act" value="order"><?= e(t('so.place')) ?></button><?php if (!empty($__anyDirect)): ?> <button class="btn btn-lg gd-addbtn" name="act" value="add"><?= e(t('gd.add_btn')) ?></button><?php endif; ?></div>
  </form>
  <?php endif; ?>
</section>

<section class="card tblkeep">
  <h2><?= e(t('so.history')) ?></h2>
<?= day_bar($day) ?>
  <?php if (!$orders): ?><p class="empty"><?= e(t('so.none')) ?></p><?php endif; ?>
  <?php foreach ($orders as $o): ?>
  <details class="ocard">
    <summary>
      <span class="oc-code mono">#<?= seq_no('stock_orders', (int)$o['id']) ?></span>
      <span class="oc-cust"><?= e($o['by_name']) ?><small><?= e(fmt_dt(strtotime($o['created_at']))) ?></small></span>
      <span class="badge <?= $o['status'] === 'dispatched' ? 'b-green' : ($o['status'] === 'rejected' ? 'b-red' : 'b-amber') ?>"><?= e(t('so.status_' . $o['status'])) ?></span>
    </summary>
    <div class="ocard-body">
      <table class="rtable"><thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.qty')) ?></th></tr></thead><tbody>
        <?php foreach ($lines[$o['id']] ?? [] as $l): ?><tr><td data-label="<?= e(t('th.item')) ?>"><?= e($l['item_name']) ?><?= so_for_html($forBy[(int)$l['id']] ?? null) ?></td><td data-label="<?= e(t('th.qty')) ?>" class="num"><?= (int)$l['qty'] ?><?php if (so_req_ready() && $l['req_qty'] !== null && (int)$l['req_qty'] !== (int)$l['qty']): ?> <span class="muted small">(<?= e(t('so.asked')) ?>: <?= (int)$l['req_qty'] ?>)</span><?php endif; ?></td></tr><?php endforeach; ?>
      </tbody></table>
      <?php if ($o['status'] === 'rejected'): ?><p class="muted small"><?= e(t('so.rejected_by', ['name' => $o['disp_name'] ?? '', 'at' => fmt_dt(strtotime($o['dispatched_at']))])) ?></p><?php endif; ?>
      <?php if ($o['status'] === 'dispatched'): ?><p class="muted small"><?= e(t('so.dispatched_by', ['name' => $o['disp_name'] ?? '', 'at' => fmt_dt(strtotime($o['dispatched_at']))])) ?></p><?php endif; ?>
    </div>
  </details>
  <?php endforeach; ?>
</section>
<?php if ($dirHist): ?>
<section class="card tblkeep">
  <h2><?= e(t('gd.hist')) ?></h2>
  <table class="rtable"><thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.qty')) ?></th><th><?= e(t('gd.by')) ?></th></tr></thead><tbody>
  <?php foreach ($dirHist as $d): ?><tr><td data-label="<?= e(t('th.item')) ?>"><?= e($d['item_name']) ?></td><td data-label="<?= e(t('th.qty')) ?>" class="num"><?= (int)$d['qty'] ?></td><td data-label="<?= e(t('gd.by')) ?>"><?= e($d['by_name']) ?> <small class="muted"><?= e(fmt_dt(strtotime($d['created_at']))) ?></small></td></tr><?php endforeach; ?>
  </tbody></table>
</section>
<?php endif; ?>
<script>
function soCount(d) { var n = 0; d.querySelectorAll('input.so-qty').forEach(function (i) { if (parseInt(i.value, 10) > 0) n++; }); var b = d.querySelector('.so-sel'); if (b) { b.hidden = n === 0; b.textContent = n + ' ✓'; }
  d.querySelectorAll('.so-tabs button').forEach(function (t) { var k = 0, c = t.querySelector('b'); d.querySelectorAll('tr[data-sog="' + t.dataset.so + '"] input.so-qty').forEach(function (i) { if (parseInt(i.value, 10) > 0) k++; }); c.hidden = k === 0; c.textContent = ' ' + k + ' ✓'; }); }
function soTab(d, g) {   // stock-only items / menu items of one category; typed quantities of the other list stay and are ordered too (its button shows how many)
  d.querySelectorAll('.so-tabs button').forEach(function (t) { var on = t.dataset.so === g; t.classList.toggle('on', on); t.setAttribute('aria-pressed', on ? 'true' : 'false'); });
  d.querySelectorAll('tr[data-sog]').forEach(function (r) { r.hidden = r.dataset.sog !== g; });
}
document.querySelectorAll('.so-tabs button').forEach(function (t) { t.addEventListener('click', function () { soTab(t.closest('details'), t.dataset.so); }); });
document.querySelectorAll('input.so-qty').forEach(function (i) { i.addEventListener('invalid', function () { var d = i.closest('details'), r = i.closest('tr'); if (d) { d.open = true; if (r && r.dataset.sog) soTab(d, r.dataset.sog); } }); });   // a wrong number in the hidden list: show it
document.querySelectorAll('details.so-cat').forEach(function (d) { d.addEventListener('input', function () { soCount(d); }); soCount(d); });
document.querySelectorAll('.so-for').forEach(function (g) {   // per-item quantities: their SUM can never be more than the central stock
  var m = parseInt(g.dataset.max, 10);
  g.addEventListener('input', function (ev) { var t = 0, el = ev.target; g.querySelectorAll('input').forEach(function (i) { t += parseInt(i.value, 10) || 0; }); if (t > m) { el.value = Math.max(0, (parseInt(el.value, 10) || 0) - (t - m)); } });
});
document.querySelectorAll('input.so-qty:not(.so-fq)').forEach(function (el) {   // never more than the central stock: the number is cut to the available stock while typing
  el.addEventListener('input', function () { var m = parseInt(el.dataset.max, 10); if (el.value !== '' && parseInt(el.value, 10) > m) { el.value = m; el.title = <?= json_encode(t('so.max_hint')) ?>.replace('{n}', m); } });
});
</script>
<?php render_footer(); ?>
