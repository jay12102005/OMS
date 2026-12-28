<?php
// Stall admin: today's menu of the stall - price, serving person (seller), counter and the stock of the stall for every item.
// The Stop button keeps an item visible to the Coupon Cashier but not orderable (also when there is stock). Start allows orders again.
// A stop is valid for the current business day only (stall_items.stop_day) and ends by itself at the next day.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/items.php';
require_once __DIR__ . '/../includes/stall_menu.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['stall_admin', 'super_admin']);
$stall = stall_ctx($me, true);
$sid = (int)$stall['id'];
$pdo = db();
$today = business_date();
$self = 'stall/menu.php' . ($me['role'] === 'super_admin' ? '?stall=' . $sid : '');
$ready = stop_ready();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $iid = (int)($_POST['item_id'] ?? 0); $stop = ($_POST['do'] ?? '') === 'stop';
    $q = $pdo->prepare('SELECT i.name FROM items i JOIN stall_items si ON si.item_id = i.id AND si.stall_id = ? WHERE i.id = ? AND i.event_id = ? AND i.stock_only = 0');
    $q->execute([$sid, $iid, ev()]); $name = $q->fetchColumn();
    if (!$ready) flash(t('smenu.not_ready'), 'error');
    elseif ($name === false) flash(t('err.access_denied'), 'error');
    else {
        $pdo->prepare('UPDATE stall_items SET stop_day = ? WHERE item_id = ? AND stall_id = ?')->execute([$stop ? $today : null, $iid, $sid]);
        flash(t($stop ? 'smenu.stopped_ok' : 'smenu.started_ok', ['name' => $name]));
    }
    redirect($self);
}

// the categories of this stall that have a menu / sellers (ON); every category is shown with its own table
$cats = stall_cats($sid);   // every category (an OFF category can also have a menu, without Serving)
$data = []; $dnOn = dn_on($sid);   // cat => rows
foreach ($cats as $c) {
    $isBc = cat_is_barcode($c, $sid) || !cat_is_on($c, $sid) || $dnOn;   // no Serving / counters: barcode and OFF categories, and a stall with an Order person
    $q = $pdo->prepare($isBc ? ($dnOn ? dn_items_sql('', $c) : stall_barcode_items_sql('', $c)) : stall_sale_items_sql(sale_items_order(), $c, true));   // true = with the "unsold" count, the same figure as on the Coupon Cashier page (stock = stall_stock then)
    $q->execute([$sid]);
    $rows = $q->fetchAll();
    if (!$rows) continue;
    $sell = [];   // item id => [[seller, counter], ...]
    if (!$isBc) {
        $cnt = menu_counter_ready()
            ? '(SELECT es.counter FROM menus em JOIN menu_item_sellers es ON es.menu_id = em.id WHERE em.event_id = ' . (int)ev() . " AND em.menu_date = '$today' AND em.category = '$c' AND es.item_id = i.id AND es.seller_id = u.id LIMIT 1)"
            : 'NULL';
        $sq = $pdo->prepare("SELECT i.id AS item_id, u.username, COALESCE($cnt, u.counter) AS counter FROM items i JOIN users u ON u.role = 'seller' AND u.stall_id = ? AND u.category = i.category AND u.is_active = 1
                             WHERE i.event_id = " . (int)ev() . " AND i.category = ? AND i.stock_only = 0 AND i.is_active = 1 AND " . eff_seller_sql('i.id', "'$today'", 'u.id') . ' ORDER BY u.id');
        $sq->execute([$sid, $c]);
        foreach ($sq->fetchAll() as $r) $sell[(int)$r['item_id']][] = [$r['username'], $r['counter'] === null ? null : (int)$r['counter']];
    }
    $data[$c] = ['rows' => $rows, 'sell' => $sell, 'bc' => $isBc];
}

render_header(t('nav.stall_menu'), 'smenu');
render_stall_bar($me, $stall, 'menu');
?>
<h1 class="page-title"><?= e(t('smenu.title')) ?> <span class="muted small"><?= e(date('d-m-Y', strtotime($today))) ?></span></h1>
<p class="muted small"><?= e(t('smenu.hint')) ?></p>
<?php if (!$ready): ?><div class="alert alert-error"><?= e(t('smenu.not_ready')) ?></div><?php endif; ?>
<?php smk_link_card($me); ?>
<?php if (!$data): ?><p class="empty card"><?= e(t('smenu.none')) ?></p><?php endif; ?>
<?php foreach ($data as $c => $d): ?>
<section class="card">
  <h2><?= cat_icon($c) ?> <?= e(cat_name($c)) ?> <span class="muted">(<?= count($d['rows']) ?>)</span></h2>
  <div class="sm-wrap sm-menu"><table class="sm-table">
    <thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.price')) ?></th><th><?= e(t('th.sellers')) ?></th><th><?= e(t('th.counter')) ?></th><th class="num"><?= e(t('th.stock')) ?></th><?php if (!$d['bc']): ?><th class="num"><?= e(t('so.flow_unsold')) ?></th><th class="num"><?= e(t('smenu.diff')) ?></th><?php endif; ?><th class="sm-act"><?= e(t('smenu.th_stop')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($d['rows'] as $r): $iid = (int)$r['id']; $stopped = (int)$r['stopped'] === 1; $ss = $d['sell'][$iid] ?? []; ?>
      <tr class="<?= $stopped ? 'sm-off' : '' ?>">
        <td><b><?= e($r['name']) ?></b><?= $stopped ? ' <span class="badge b-red">' . e(t('js.stopped')) . '</span>' : '' ?></td>
        <td class="num"><?= (float)$r['price'] > 0 || !ctry_ready() ? e(cur_pre(cur_sym()) . rtrim(rtrim(number_format((float)$r['price'], 2, '.', ''), '0'), '.') . mp_more($iid, (float)$r['price'], ctry_alt($sid))) : '<span class="badge b-amber">' . e(t('cp.not_set')) . '</span>' ?></td>
        <td><?php if ($ss): ?><span class="sm-lns"><?php foreach ($ss as $x): ?><span class="sm-ln"><?= e($x[0]) ?></span><?php endforeach; ?></span><?php else: ?><span class="muted">–</span><?php endif; ?></td>
        <td><?php if ($ss): ?><span class="sm-lns"><?php foreach ($ss as $x): ?><span class="sm-ln"><?= $x[1] === null ? '<span class="muted">–</span>' : (int)$x[1] ?></span><?php endforeach; ?></span><?php else: ?><span class="muted">–</span><?php endif; ?></td>
        <td class="num"><?= number_format((int)($r['stall_stock'] ?? $r['stock'])) ?></td>
        <?php if (!$d['bc']): $df = (int)($r['stall_stock'] ?? $r['stock']) - (int)($r['unsold'] ?? 0);   /* what can still be sold: the stock goes down only at the delivery */ ?><td class="num"><b><?= number_format((int)($r['unsold'] ?? 0)) ?></b></td><td class="num"><b class="<?= $df > 0 ? 'mf-plus' : 'mf-low' ?>"><?= ($df < 0 ? '−' : '') . number_format(abs($df)) ?></b></td><?php endif; ?>
        <td class="sm-act">
          <form method="post"><?= csrf_field() ?><input type="hidden" name="item_id" value="<?= $iid ?>"><input type="hidden" name="do" value="<?= $stopped ? 'start' : 'stop' ?>">
            <button class="btn btn-sm <?= $stopped ? 'btn-primary' : 'btn-danger' ?>" <?= $ready ? '' : 'disabled' ?>><?= e(t($stopped ? 'smenu.btn_start' : 'smenu.btn_stop')) ?></button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</section>
<?php endforeach; ?>
<?php render_footer(); ?>
