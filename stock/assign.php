<?php
// Stock manager: FIRST ASSIGN. Pick a stall; for every item that is on that stall's menu today, give it stock from the godown.
// STOCK-ONLY items are listed too (every stall that carries their category) and can be assigned any number of times.
// One first assign per (sold) item: items that are carried forward only once (their stock stays on the stall from day to day),
// items that are not carried forward once every day (their stall stock starts from 0 each day).
// DATE (only when Settings > Other setting > Self order is ON): an earlier date can be picked for a stall that has the Self order page; it gets the stock of that date, which the stall admin sells there. No date = today, as always.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/self_order.php';
$me = require_login(['stock']);
$pdo = db();
$now = business_date(); $today = so_on() ? (so_date($_GET['date'] ?? $_POST['date'] ?? '') ?: $now) : $now;   // the date of the assign
$ready = carry_ready();
$stalls = $pdo->query("SELECT id, name, type FROM stalls WHERE event_id = " . ev() . " AND type = 'food' ORDER BY name")->fetchAll();
if (!$stalls) $stalls = $pdo->query("SELECT id, name, type FROM stalls WHERE event_id = " . ev() . " ORDER BY name")->fetchAll();
$sid = (int)($_GET['stall'] ?? $_POST['stall'] ?? 0);
$stall = null; foreach ($stalls as $s) if ((int)$s['id'] === $sid) $stall = $s;
$noOld = $today < $now && $stall && !so_ok($sid);   // an earlier date is only for the stalls that can sell on it

/** SQL: the item is on the menu of its category today (no menu today = no first assign for that category) */
function fa_in_menu(string $today): string {
    return "EXISTS (SELECT 1 FROM menus m JOIN menu_items mi ON mi.menu_id = m.id WHERE m.event_id = " . ev() . " AND m.category = i.category AND m.menu_date = '" . $today . "' AND mi.item_id = i.id)";
}
/** items on the menu of the stall today (stock-only items are never sold, so no first assign) with godown / stall stock and the assign state */
function fa_items(PDO $pdo, int $sid, string $today): array {
    $cats = stall_cats($sid); if (!$cats) return [];
    $in = implode(',', array_map(fn($c) => $pdo->quote($c), $cats));
    $q = $pdo->query("SELECT DISTINCT i.id, i.name, " . item_code_sel() . "i.category, i.warehouse_stock, i.carry_forward, COALESCE(si.stock, 0) AS stall_stock
        FROM items i JOIN users u ON u.role = 'seller' AND u.is_active = 1 AND u.stall_id = " . (int)$sid . " AND u.category = i.category
        LEFT JOIN stall_items si ON si.item_id = i.id AND si.stall_id = " . (int)$sid . "
        WHERE i.event_id = " . ev() . " AND i.stock_only = 0 AND i.is_active = 1 AND i.category IN ($in) AND " . (dn_on($sid) ? '0 = 1' : off_not_sql('i.category')) . " AND " . eff_seller_sql('i.id', $pdo->quote($today), 'u.id') . " AND " . fa_in_menu($today) . " ORDER BY " . code_order_sql());
    $items = $q->fetchAll();
    $off = dn_on($sid) ? $cats : array_values(array_intersect($cats, sellerless_cats()));   // a stall with an Order person needs no Serving in any category;   // categories that are OFF have no sellers / menu: all their items
    if ($off) {
        $o = $pdo->query("SELECT i.id, i.name, " . item_code_sel() . "i.category, i.warehouse_stock, i.carry_forward, COALESCE(si.stock, 0) AS stall_stock FROM items i LEFT JOIN stall_items si ON si.item_id = i.id AND si.stall_id = " . (int)$sid . "
            WHERE i.event_id = " . ev() . " AND i.stock_only = 0 AND i.is_active = 1 AND i.category IN ('" . implode("','", $off) . "')
            AND " . fa_in_menu($today) . " ORDER BY " . code_order_sql())->fetchAll();
        $items = array_merge($items, $o);
    }
    // STOCK-ONLY items (never sold; only given to stalls): every one whose category this stall carries - they can be assigned again and again
    $soq = $pdo->query("SELECT i.id, i.name, " . item_code_sel() . "i.category, i.warehouse_stock, i.carry_forward, COALESCE(si.stock, 0) AS stall_stock FROM items i
        LEFT JOIN stall_items si ON si.item_id = i.id AND si.stall_id = " . (int)$sid . "
        WHERE i.event_id = " . ev() . " AND i.stock_only = 1 AND i.is_active = 1 AND i.category IN ($in) AND (i.stall_id IS NULL OR i.stall_id = " . (int)$sid . ") ORDER BY " . code_order_sql());
    foreach ($soq->fetchAll() as $r) { $r['multi'] = 1; $items[] = $r; }
    foreach ($items as &$i) {
        if (!empty($i['multi'])) {
            $a = $pdo->prepare('SELECT COALESCE(SUM(qty), 0) q FROM stock_first_assign WHERE stall_id = ? AND item_id = ?'); $a->execute([$sid, $i['id']]);
            $i['done'] = false; $i['done_qty'] = (int)$a->fetchColumn(); continue;   // never 'done': can be assigned many times
        }
        $a = $pdo->prepare('SELECT COALESCE(SUM(qty), 0) q, COUNT(*) n FROM stock_first_assign WHERE stall_id = ? AND item_id = ?' . ((int)$i['carry_forward'] ? '' : ' AND assign_date = ?'));
        $a->execute((int)$i['carry_forward'] ? [$sid, $i['id']] : [$sid, $i['id'], $today]); $r = $a->fetch();
        $i['done'] = (int)$r['n'] > 0; $i['done_qty'] = (int)$r['q'];
    } unset($i);
    if ($today < business_date()) { $ds = so_day_stock($pdo, $sid, array_column($items, 'id'), $today); foreach ($items as &$i) if (empty($i['multi'])) $i['stall_stock'] = $ds[(int)$i['id']] ?? 0; unset($i); }   // the stall stock of that date
    return $items;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready && $stall) {
    csrf_verify();
    if ($noOld || (isset($_POST['date']) && $_POST['date'] !== $today)) { flash(t($noOld ? 'fa.err_old' : 'selfo.err_date'), 'error'); redirect('stock/assign.php?stall=' . $sid); }   // never put it on another date than the one that was on the screen
    $items = array_column(fa_items($pdo, $sid, $today), null, 'id');
    $kids = stock_children(array_keys(array_filter($items, fn($x) => !empty($x['multi']))));
    $lines = []; $forMap = [];
    foreach ((array)($_POST['for'] ?? []) as $id => $by) {   // a stock item that is used for items: the quantity per item (the line total = their sum)
        $id = (int)$id; if (!isset($items[$id]) || empty($kids[$id]) || !is_array($by)) continue;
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
        if ($q === '' || !isset($items[$id]) || !empty($kids[$id])) continue;
        if (!preg_match('/^\d{1,6}$/', $q)) { $lines = null; break; }
        if ((int)$q > 0) $lines[$id] = (int)$q;
    }
    if ($lines === null) flash(t('so.err_qty'), 'error');
    elseif (!$lines) flash(t('so.err_empty'), 'error');
    else {
        $pdo->beginTransaction();
        try {
            ksort($lines);
            $take = $pdo->prepare('UPDATE items SET warehouse_stock = warehouse_stock - ? WHERE id = ? AND warehouse_stock >= ?');   // locks the item: two requests can never assign the same item twice
            $chk = $pdo->prepare('SELECT COUNT(*) FROM stock_first_assign WHERE stall_id = ? AND item_id = ?');
            $chkD = $pdo->prepare('SELECT COUNT(*) FROM stock_first_assign WHERE stall_id = ? AND item_id = ? AND assign_date = ?');
            $give = $pdo->prepare('INSERT INTO stall_items (item_id, stall_id, stock) VALUES (?,?,?) ON DUPLICATE KEY UPDATE stock = stock + VALUES(stock)');
            $log = $pdo->prepare('INSERT INTO stock_first_assign (stall_id, item_id, assign_date, qty, assigned_by) VALUES (?,?,?,?,?)');
            $logF = saf_ready() ? $pdo->prepare('INSERT INTO stock_assign_for (assign_id, item_id, item_name, qty) VALUES (?,?,?,?)') : null;
            foreach ($lines as $id => $q) {
                $take->execute([$q, $id, $q]);
                if ($take->rowCount() !== 1) {
                    $left = $pdo->prepare('SELECT warehouse_stock FROM items WHERE id = ?'); $left->execute([$id]); $left = (int)$left->fetchColumn();
                    throw new RuntimeException($left < 1 ? t('so.err_wh_none', ['name' => $items[$id]['name']]) : t('so.err_wh_only', ['name' => $items[$id]['name'], 'n' => $left]));
                }
                if (!empty($items[$id]['multi'])) $dup = false;   // stock-only item: any number of times
                elseif ((int)$items[$id]['carry_forward']) { $chk->execute([$sid, $id]); $dup = (int)$chk->fetchColumn() > 0; } else { $chkD->execute([$sid, $id, $today]); $dup = (int)$chkD->fetchColumn() > 0; }
                if ($dup) throw new RuntimeException(t('fa.err_done', ['name' => $items[$id]['name']]));
                // an earlier date: an item that starts from 0 every day does not get into TODAY's stall stock (only a stock row, so it can be sold on that date)
                $give->execute([$id, $sid, $today < $now && empty($items[$id]['multi']) && !(int)$items[$id]['carry_forward'] ? 0 : $q]);
                wh_log($pdo, (int)$id, (int)$q, 'out');
                $log->execute([$sid, $id, $today, $q, $me['id']]); $aid = (int)$pdo->lastInsertId();
                if ($logF && !empty($forMap[$id])) foreach ($forMap[$id] as $kid => $fx) $logF->execute([$aid, $kid, $fx[0], $fx[1]]);
                if (!empty($forMap[$id])) pool_add($pdo, $sid, (int)$id, array_map(fn($fx) => $fx[1], $forMap[$id]));
            }
            $pdo->commit();
            flash(t('fa.saved', ['n' => count($lines), 'stall' => $stall['name']]));
        } catch (RuntimeException $e) { $pdo->rollBack(); flash($e->getMessage(), 'error');
        } catch (Throwable $e) { $pdo->rollBack(); error_log('[OMS first assign] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
    }
    redirect('stock/assign.php?stall=' . $sid . ($today < $now ? '&date=' . $today : ''));
}

$items = ($ready && $stall && !$noOld) ? fa_items($pdo, $sid, $today) : [];
$kids = (saf_ready() && $items) ? stock_children(array_column(array_filter($items, fn($x) => !empty($x['multi'])), 'id')) : [];
render_header(t('nav.first_assign'), 'stockfa');
?>
<h1 class="page-title"><?= e(t('nav.first_assign')) ?> <span class="muted small">· <?= e(fmt_date(strtotime($today))) ?></span></h1>
<?php if (!$ready): ?><section class="card"><p class="empty"><?= e(t('fa.need_sql')) ?></p></section>
<?php else: ?>
<form method="get" class="card filters">
  <?php if (so_on()): ?><label class="field"><span><?= e(t('selfo.date')) ?></span><input type="date" name="date" value="<?= e($today) ?>" max="<?= e($now) ?>" onchange="if (this.value) this.form.submit()"></label><?php endif; ?>
  <label class="field grow"><span><?= e(t('common.stall')) ?></span>
    <select name="stall" onchange="this.form.submit()"><option value="">— <?= e(t('common.stall')) ?> —</option><?php foreach ($stalls as $s): ?><option value="<?= (int)$s['id'] ?>" <?= $stall && (int)$s['id'] === (int)$stall['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></label>
  <noscript><div class="field-actions"><button class="btn btn-primary"><?= e(t('common.apply')) ?></button></div></noscript>
</form>
<?php if ($stall): ?>
<section class="card">
  <h2><?= e($stall['name']) ?></h2>
  <p class="muted small"><?= e(t('fa.note')) ?></p>
  <?php if ($today < $now && !$noOld): ?><div class="alert alert-error">📅 <?= e(t('fa.old_note', ['date' => fmt_date(strtotime($today))])) ?></div><?php endif; ?>
  <?php if ($noOld): ?><p class="empty"><?= e(t('fa.err_old')) ?></p><?php elseif (!$items): ?><p class="empty"><?= e(t('fa.no_items')) ?></p><?php else: ?>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="stall" value="<?= $sid ?>"><?php if (so_on()): ?><input type="hidden" name="date" value="<?= e($today) ?>"><?php endif; ?>
    <?php foreach (stall_cats($sid) as $c): $ci = array_values(array_filter($items, fn($x) => $x['category'] === $c)); if (!$ci) continue; $pend = count(array_filter($ci, fn($x) => !$x['done'])); ?>
    <details class="so-cat card-lite" <?= $pend ? 'open' : '' ?>>
      <summary class="sub-title"><span><?= cat_icon($c) ?> <?= e(cat_name($c)) ?> <span class="muted">(<?= count($ci) ?>)</span></span> <span class="badge <?= $pend ? 'b-amber' : 'b-green' ?>"><?= $pend ? e(t('fa.pending', ['n' => $pend])) : '✓' ?></span></summary>
      <table class="rtable so-table">
        <thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('fa.godown')) ?></th><th class="num"><?= e(t('fa.stall_stock')) ?></th><th class="num"><?= e(t('fa.assign')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($ci as $i): ?>
          <tr>
            <td data-label="<?= e(t('th.item')) ?>"><b><?= e($i['name']) ?></b><?= item_code_tag($i) ?> <?php if (!empty($i['multi'])): ?><span class="badge b-blue"><?= e(t('fa.multi')) ?></span><?php if ((int)$i['done_qty'] > 0): ?> <span class="muted small"><?= e(t('fa.so_far', ['n' => number_format($i['done_qty'])])) ?></span><?php endif; ?><?php else: ?><span class="badge <?= (int)$i['carry_forward'] ? 'b-green' : 'b-grey' ?>"><?= e(t((int)$i['carry_forward'] ? 'items.carry_yes' : 'items.carry_no')) ?></span><?php endif; ?></td>
            <td data-label="<?= e(t('fa.godown')) ?>" class="num"><?= number_format((int)$i['warehouse_stock']) ?></td>
            <td data-label="<?= e(t('fa.stall_stock')) ?>" class="num"><?= number_format((int)$i['stall_stock']) ?></td>
            <td data-label="<?= e(t('fa.assign')) ?>" class="num"><?php if ($i['done']): ?><span class="badge b-green">✓ <?= e(t('fa.done', ['n' => number_format($i['done_qty'])])) ?></span>
              <?php elseif ((int)$i['warehouse_stock'] < 1): ?><span class="muted small"><?= e(t('so.cannot_order')) ?></span>
              <?php elseif (!empty($kids[(int)$i['id']])): ?><div class="so-for" data-max="<?= (int)$i['warehouse_stock'] ?>"><div class="muted small"><?= e(t('sf.which_assign')) ?></div>
                <?php foreach ($kids[(int)$i['id']] as $k): ?><label class="so-for-row"><span><?= e($k['name']) ?></span><input class="so-qty so-fq" type="number" name="for[<?= (int)$i['id'] ?>][<?= (int)$k['id'] ?>]" min="0" max="<?= (int)$i['warehouse_stock'] ?>" step="1" inputmode="numeric" placeholder="0" aria-label="<?= e($k['name']) ?>"></label><?php endforeach; ?></div>
              <?php else: ?><input class="so-qty" type="number" name="qty[<?= (int)$i['id'] ?>]" min="0" max="<?= (int)$i['warehouse_stock'] ?>" data-max="<?= (int)$i['warehouse_stock'] ?>" step="1" inputmode="numeric" placeholder="0" aria-label="<?= e(t('fa.assign')) ?>: <?= e($i['name']) ?>"><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </details>
    <?php endforeach; ?>
    <div class="so-actions"><button class="btn btn-primary btn-lg"><?= e(t('fa.btn')) ?></button></div>
  </form>
  <?php endif; ?>
</section>
<script>
document.querySelectorAll('.so-for').forEach(function (g) {   // per-item quantities: their SUM can never be more than the godown stock
  var m = parseInt(g.dataset.max, 10);
  g.addEventListener('input', function (ev) { var t = 0, el = ev.target; g.querySelectorAll('input').forEach(function (i) { t += parseInt(i.value, 10) || 0; }); if (t > m) { el.value = Math.max(0, (parseInt(el.value, 10) || 0) - (t - m)); } });
});
document.querySelectorAll('input.so-qty:not(.so-fq)').forEach(function (el) {
  el.addEventListener('input', function () { var m = parseInt(el.dataset.max, 10); if (el.value !== '' && parseInt(el.value, 10) > m) el.value = m; });
});
</script>
<?php endif; endif; ?>
<?php render_footer(); ?>
