<?php
/** Godown Admin: POS (sells from the godown stock) and Use for godown (the godown uses it itself, no money). Same screen as the Coupon Cashier (assets/user.js), but every item with godown stock is
 *  shown without a menu, and the pieces leave items.warehouse_stock at once. Own tables (upgrade.sql section 108): no stall report and no cash collection counts these sales. */
require_once __DIR__ . '/items.php';
require_once __DIR__ . '/cash.php';

/** kind => [page of the Godown Admin, its menu key, page of the Super Admin, its menu key, title] */
const GS_KINDS = ['pos' => ['stock/pos.php', 'gpos', 'super/pos_records.php', 'gposrec', 'gs.pos'], 'use' => ['stock/use.php', 'guse', 'super/use_records.php', 'guserec', 'gs.use']];

function gs_ready(): bool { static $r = null; if ($r === null) { try { $r = schema_has("SHOW TABLES LIKE 'godown_sales'") && schema_has("SHOW TABLES LIKE 'godown_sale_items'"); } catch (Throwable $e) { $r = false; } } return $r; }

/** the items for the page, barcode sequence. $only = these ids, also without stock. Price = the price of the home country; an item without a price can be used but not sold */
function gs_items(PDO $pdo, string $kind, array $only = []): array {
    $pos = $kind === 'pos'; $out = [];
    $q = $pdo->prepare('SELECT i.id, i.name, ' . item_code_sel() . 'i.category, i.price, i.weight, i.pack_charge, ' . (disc_ready() ? 'i.discount_pct' : '0') . ' AS discount_pct, i.warehouse_stock FROM items i WHERE i.event_id = ? AND i.is_active = 1 AND '
        . ($only ? 'i.id IN (' . implode(',', array_map('intval', $only)) . ')' : 'i.warehouse_stock > 0') . ' ORDER BY ' . code_order_sql()); $q->execute([ev()]);
    foreach (mp_rows($q->fetchAll(), 0) as $r) $out[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'code' => trim((string)($r['barcode'] ?? '')), 'category' => (string)$r['category'], 'price' => (float)$r['price'], 'weight' => (float)$r['weight'],
        'pack_charge' => $pos ? (float)$r['pack_charge'] : 0.0, 'discount_pct' => $pos && is_book() ? (float)$r['discount_pct'] : 0.0, 'counters' => [], 'stock' => max(0, (int)$r['warehouse_stock']), 'stopped' => $pos && (float)$r['price'] <= 0 ? 2 : 0] + (isset($r['prices']) ? ['prices' => $r['prices']] : []);
    return $out;
}
/** Saves one POS sale / one use; the stock leaves the godown in the same transaction. Returns its id. Throws RuntimeException with a message for the page */
function gs_place(PDO $pdo, array $me, string $kind, array $in): int {
    $pos = $kind === 'pos'; $book = $pos && is_book(); $pay = $in['payment'] ?? '';
    if ($pos && !in_array($pay, ['cash', 'online'], true)) throw new RuntimeException(t('api.pick_payment'));
    [$want, $vars] = mp_want((array)($in['items'] ?? [])); if (!$want) throw new RuntimeException(t('api.cart_empty'));
    ksort($want); $ids = array_keys($want); $pack = array_flip(array_map('intval', (array)($in['pack'] ?? [])));
    for ($try = 0; ; $try++) {
        try {
            $pdo->beginTransaction();
            $pdo->prepare('SELECT id FROM items WHERE event_id = ? AND id IN (' . implode(',', $ids) . ') ORDER BY id FOR UPDATE')->execute([ev()]);
            $db = array_column(gs_items($pdo, $kind, $ids), null, 'id'); if (count($db) !== count($want)) throw new RuntimeException(t('api.unavailable'));
            $lines = [];
            foreach ($want as $id => $q) {
                $i = $db[$id]; if ($i['stopped']) throw new RuntimeException(ctry_stop_msg($i));
                if ($q > $i['stock']) throw new RuntimeException($i['stock'] < 1 ? t('api.out_of_stock', ['name' => $i['name']]) : t('api.only_left', ['name' => $i['name'], 'n' => $i['stock']]));
                $pk = isset($pack[$id]) ? round($i['pack_charge'], 2) : 0.0;   // packing comes after the discount
                foreach (mp_parts($i, $q, $vars[$id] ?? []) as [$p, $n]) $lines[] = ['id' => $id, 'unit' => round(($book ? disc_price($p, $i['discount_pct']) : $p) + $pk, 2), 'list' => round($p, 2), 'disc' => $i['discount_pct'], 'combo' => null, 'q' => $n, 'pk' => $pk];
            }
            if ($book && book_sale_on()) $lines = cart_round($lines);   // Book: full rupees
            $tq = 0; $tw = 0.0; $ta = 0.0; foreach ($lines as $L) { $tq += $L['q']; $tw += $L['q'] * $db[$L['id']]['weight']; $ta += $L['q'] * $L['unit']; }
            $pdo->prepare('INSERT INTO godown_sales (event_id, kind, code, payment, total_qty, total_weight, total_amount, created_by) VALUES (?,?,?,?,?,?,?,?)')->execute([ev(), $kind, gen_order_code($pdo), $pos ? $pay : null, $tq, $tw, round($ta, 2), (int)$me['id']]);
            $sid = (int)$pdo->lastInsertId(); $ins = $pdo->prepare('INSERT INTO godown_sale_items (sale_id, item_id, item_name, price, list_price, discount_pct, pack_charge, weight, qty) VALUES (?,?,?,?,?,?,?,?,?)');
            foreach ($lines as $L) $ins->execute([$sid, $L['id'], mp_name($db[$L['id']], (float)$L['list'], 0), $L['unit'], $L['list'], $L['disc'], $L['pk'], $db[$L['id']]['weight'], $L['q']]);
            $dec = $pdo->prepare('UPDATE items SET warehouse_stock = warehouse_stock - ? WHERE id = ? AND event_id = ? AND warehouse_stock >= ?');
            foreach ($want as $id => $q) { $dec->execute([$q, $id, ev(), $q]); if ($dec->rowCount() !== 1) throw new RuntimeException(t('api.stock_gone', ['name' => $db[$id]['name']])); wh_log($pdo, $id, $q, 'out'); }
            $pdo->commit(); return $sid;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($try < 2 && in_array((int)($e->errorInfo[1] ?? 0), [1213, 1205, 1062], true)) { usleep(random_int(30000, 120000)); continue; }   // deadlock / lock wait / same code: once more
            throw $e;
        }
    }
}
/** records with their items, newest first, in the form OMS.printReceipt() prints. $day = day_pick(); $id = only this one */
function gs_fetch(PDO $pdo, string $kind, array $day, int $limit, int $id = 0): array {
    $par = [ev(), $kind]; $w = day_sql('g.created_at', $day, $par); if ($id) { $w .= ' AND g.id = ?'; $par[] = $id; }
    $q = $pdo->prepare('SELECT g.*, u.name AS by_name, u.username FROM godown_sales g LEFT JOIN users u ON u.id = g.created_by WHERE g.event_id = ? AND g.kind = ?' . $w . ' ORDER BY g.id DESC LIMIT ' . $limit); $q->execute($par); $out = [];
    foreach ($q->fetchAll() as $r) $out[(int)$r['id']] = ['id' => (int)$r['id'], 'stall_name' => t('gs.godown'), 'barcode' => false, 'dine' => true, 'book' => is_book(), 'code' => $r['code'], 'customer' => (string)$r['by_name'], 'username' => (string)$r['username'], 'role' => t('gs.by'), 'payment' => $r['payment'] ?? 'use',
        'total_qty' => (int)$r['total_qty'], 'total_weight' => (float)$r['total_weight'], 'total_amount' => (float)$r['total_amount'], 'created_label' => fmt_dt(strtotime($r['created_at'])), 'items' => [], 'coupons' => []];   // 'dine' = handed over at once: the receipt alone, no coupon slips
    foreach (array_chunk(array_keys($out), 500) as $p) foreach (by_code($pdo->query('SELECT * FROM godown_sale_items WHERE sale_id IN (' . implode(',', $p) . ') ORDER BY id')->fetchAll()) as $l)
        $out[(int)$l['sale_id']]['items'][] = ['name' => $l['item_name'], 'price' => (float)$l['price'], 'pack' => (float)$l['pack_charge'], 'weight' => (float)$l['weight'], 'list' => (float)$l['list_price'], 'disc' => (float)$l['discount_pct'], 'combo' => '', 'qty' => (int)$l['qty']];
    return array_values($out);
}
/** totals of ALL records of the day(s): [records, pieces, amount, cash, online] */
function gs_sum(PDO $pdo, string $kind, array $day): array {
    $par = [ev(), $kind]; $w = day_sql('g.created_at', $day, $par);
    $q = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(total_qty),0), COALESCE(SUM(total_amount),0), COALESCE(SUM(IF(payment = 'cash', total_amount, 0)),0), COALESCE(SUM(IF(payment = 'online', total_amount, 0)),0) FROM godown_sales g WHERE g.event_id = ? AND g.kind = ?" . $w); $q->execute($par);
    $r = $q->fetch(PDO::FETCH_NUM); return [(int)$r[0], (int)$r[1], (float)$r[2], (float)$r[3], (float)$r[4]];
}
function gs_sum_text(string $kind, array $s): string { return t('gs.sum', ['n' => number_format($s[0]), 'q' => number_format($s[1]), 'v' => money($s[2])]) . ($kind === 'pos' ? ' (' . t('pay.cash') . ' ' . money($s[3]) . ', ' . t('pay.online') . ' ' . money($s[4]) . ')' : ''); }

/** the list under the page of the Godown Admin */
function gs_list_html(PDO $pdo, string $kind, array $day): string {
    $rows = gs_fetch($pdo, $kind, $day, 300); if (!$rows) return '<p class="empty">' . e(t('gs.none')) . '</p>';
    $pos = $kind === 'pos'; $td = fn($l, $v, $c = '') => '<td data-label="' . e($l) . '"' . ($c ? ' class="' . $c . '"' : '') . '>' . $v . '</td>'; $h = '';
    foreach ($rows as $o) $h .= '<tr>' . $td(t('rf.order'), '<span><b class="mono">' . e($o['code']) . '</b> <span class="muted small">' . e($o['created_label'] . ' · ' . $o['customer']) . '</span></span>')
        . $td(t('th.item'), e(implode(', ', array_map(fn($l) => $l['name'] . ' × ' . $l['qty'], $o['items'])))) . ($pos ? $td(t('sum.payment'), e(t('pay.' . $o['payment']))) : '') . $td(t('sum.total_amount'), e(money($o['total_amount'])), 'num')
        . '<td class="num"><button type="button" class="btn btn-outline btn-sm" data-gsprint="' . $o['id'] . '">🖨 ' . e(t('sum.print')) . '</button></td></tr>';
    return '<p><b>' . e(gs_sum_text($kind, gs_sum($pdo, $kind, $day))) . '</b></p><div class="st-wrap"><table class="rtable"><thead><tr><th>' . e(t('rf.order')) . '</th><th>' . e(t('th.item')) . '</th>' . ($pos ? '<th>' . e(t('sum.payment')) . '</th>' : '') . '<th class="num">' . e(t('sum.total_amount')) . '</th><th></th></tr></thead><tbody>' . $h . '</tbody></table></div>';
}

/** whole page of the Godown Admin */
function gs_page(string $kind): void {
    require_login(['stock']); [$self, $nav, , , $tk] = GS_KINDS[$kind]; $title = t($tk); $pdo = db(); $pos = $kind === 'pos';
    render_header($title, $nav);
    if (!gs_ready()) { echo '<h1 class="page-title">' . e($title) . '</h1><p class="alert alert-error">' . e(t('gs.err_sql')) . '</p>'; render_footer(); return; }
    $items = gs_items($pdo, $kind); $day = day_pick(); $have = array_unique(array_column($items, 'category')); $catn = [];
    foreach (array_unique(array_merge(array_values(array_intersect(cat_all(), $have)), array_values($have))) as $c) $catn[$c] = cat_icon($c) . ' ' . cat_name($c); ?>
<div class="shop">
  <div class="shop-main">
    <div class="page-head">
      <h1 class="page-title"><?= e($title) ?></h1>
      <input type="search" id="search" class="search" placeholder="<?= e(t('shop.search_ph')) ?>" aria-label="<?= e(t('shop.search_ph')) ?>">
    </div>
    <p class="muted small"><?= e(t($pos ? 'gs.pos_note' : 'gs.use_note')) ?></p>
    <?php if (!$items): ?><p class="empty card"><?= e(t('gbhet.no_stock')) ?></p><?php endif; ?>
    <div id="itemList" class="item-grid"></div>
  </div>
  <aside class="shop-side">
    <section class="card summary" id="summary">
      <h2 class="sum-title"><?= e(t('sum.title')) ?></h2>
      <div class="sum-controls">
        <fieldset class="pay"<?= $pos ? '' : ' hidden' ?>><legend class="sr-only"><?= e(t('sum.payment')) ?></legend>
          <?php foreach ($pos ? ['cash', 'online'] : ['use'] as $k => $pt): ?><label class="pay-opt"><input type="radio" name="payment" value="<?= $pt ?>" <?= $k === 0 ? 'checked' : '' ?>><span><?= e(t('pay.' . $pt)) ?></span></label><?php endforeach; ?>
        </fieldset>
        <div class="summary-actions">
          <button id="btnPlace" class="btn btn-primary btn-lg" disabled><?= e(t('sum.place')) ?></button>
          <button id="btnPrint" class="btn btn-outline btn-lg" disabled><?= e(t('sum.print')) ?></button>
        </div>
      </div>
      <div id="placedBox" class="alert alert-success" hidden></div>
      <div class="sum-id"><div class="sum-id-text"><span class="muted small"><?= e(t('sum.order_id')) ?></span><div id="orderCode" class="order-code mono">······</div></div><div id="qrBox" hidden></div></div>
      <div id="cartLines" class="cart-lines"></div>
      <dl class="totals">
        <div><dt><?= e(t('sum.total_qty')) ?></dt><dd id="tQty">0</dd></div>
        <div <?= wt_on() ? '' : 'hidden' ?>><dt><?= e(t('sum.total_weight')) ?></dt><dd id="tWeight">0 g</dd></div>
        <div class="grand"><dt><?= e(t('sum.total_amount')) ?></dt><dd id="tAmount"><?= e(money(0)) ?></dd></div>
      </dl>
      <div id="giveBox" class="cp-cards give-box" hidden></div>
    </section>
  </aside>
</div>
<section class="card">
  <h2><?= e(t('gs.list')) ?></h2>
  <?= day_bar($day) ?>
  <div id="gsList"><?= gs_list_html($pdo, $kind, $day) ?></div>
</section>
<script>
document.addEventListener('oms:placed', function () { OMS.get(PAGE.api + '?action=list' + PAGE.qs).then(function (r) { document.getElementById('gsList').innerHTML = r.html; }).catch(function () {}); });
document.addEventListener('click', function (e) { var b = e.target.closest('[data-gsprint]'); if (!b || b.disabled) return; b.disabled = true;
  OMS.get(PAGE.api + '?action=get' + PAGE.qs + '&id=' + b.dataset.gsprint).then(function (r) { return OMS.printReceipt(r.order); }).catch(function (x) { OMS.toast(x.message, 'error'); }).then(function () { b.disabled = false; }); });
</script>
<?php render_footer(['user.js'], ['items' => $items, 'api' => url('stock/pos_api.php'), 'qs' => '&k=' . $kind . '&day=' . $day[0], 'skey' => '_g' . $kind . '_' . ev(), 'low' => LOW_STOCK, 'wh' => true, 'book' => $pos && book_sale_on(), 'gives' => [], 'catn' => count($catn) > 1 ? $catn : (object)[], 'combos' => [], 'left' => combo_left_mode(), 'coupons' => []]);
}

/** whole page of the Super Admin: Records > POS / Use for godown */
function gs_records_page(string $kind): void {
    require_login(['super_admin']); [, , $self, $nav, $tk] = GS_KINDS[$kind]; $title = t($tk); $pdo = db(); $ok = gs_ready(); $day = day_pick(); $pos = $kind === 'pos'; $max = 300;
    $f = $ok ? doc_requested() : ''; $sum = $ok ? gs_sum($pdo, $kind, $day) : [0, 0, 0.0, 0.0, 0.0]; $rows = $ok ? gs_fetch($pdo, $kind, $day, $f !== '' ? 20000 : $max) : [];
    if ($f !== '') {
        $out = []; foreach ($rows as $o) foreach ($o['items'] as $n => $l) $out[] = array_merge([$n ? '' : $o['code'], $n ? '' : $o['created_label'], $n ? '' : $o['customer']], $pos ? [$n ? '' : t('pay.' . $o['payment'])] : [], [$l['name'], $l['qty'], $l['price'], round($l['qty'] * $l['price'], 2)]);
        $blocks = [['k' => 'text', 'b' => true, 'text' => $rows ? gs_sum_text($kind, $sum) : t('gs.none')]];
        if ($rows) { $out[] = ['c' => array_merge([t('common.total'), '', ''], $pos ? [''] : [], ['', $sum[1], '', $sum[2]]), 'b' => true];
            $blocks[] = ['title' => $title, 'head' => array_merge([t('rf.order'), t('th.date'), t('gs.by')], $pos ? [t('sum.payment')] : [], [t('th.item'), t('th.qty'), t('th.price'), t('sum.total_amount')]), 'rows' => $out, 'align' => array_merge(['L', 'L', 'L'], $pos ? ['L'] : [], ['L', 'R', 'R', 'R'])]; }
        doc_send($f, $title, $day[0] === 'all' ? t('gs.all_dates') : fmt_date(strtotime($day[0])), $blocks, ($pos ? 'godown-pos-records-' : 'godown-use-records-') . ($day[0] === 'all' ? 'all-dates' : $day[0]));
    }
    render_header($title, $nav); ?>
<div class="page-head"><h1 class="page-title"><?= e($title) ?></h1><?= $ok ? doc_bar($self) : '' ?></div>
<?= day_bar($day) ?>
<?php if (!$ok): ?><p class="alert alert-error"><?= e(t('gs.err_sql')) ?></p><?php render_footer(); return; endif; ?>
<p class="muted small"><?= e(t($pos ? 'gs.pos_rec_note' : 'gs.use_rec_note')) ?></p>
<?php if ($rows): ?><p><b><?= e(gs_sum_text($kind, $sum)) ?></b></p><?php endif; ?>
<?php if ($sum[0] > $max): ?><p class="alert alert-info"><?= e(t('gs.newest', ['n' => $max])) ?></p><?php endif; ?>
<section class="card tblkeep">
  <?php if (!$rows): ?><p class="empty"><?= e(t('gs.none')) ?></p><?php endif; ?>
  <?php foreach ($rows as $o): ?>
  <details class="ocard">
    <summary><span class="oc-code mono"><?= e($o['code']) ?></span><span class="oc-cust"><?= e($o['customer']) ?><small><?= e($o['created_label']) ?></small></span><?php if ($pos): ?><span class="badge b-blue"><?= e(t('pay.' . $o['payment'])) ?></span><?php endif; ?><span class="badge b-green"><?= e(money($o['total_amount'])) ?></span></summary>
    <div class="ocard-body">
      <table class="rtable"><thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.price')) ?></th><th class="num"><?= e(t('th.qty')) ?></th><th class="num"><?= e(t('sum.total_amount')) ?></th></tr></thead><tbody>
        <?php foreach ($o['items'] as $l): ?><tr><td data-label="<?= e(t('th.item')) ?>"><?= e($l['name']) ?><?= $l['disc'] > 0 ? ' <span class="badge b-green">−' . e(trim_num(number_format($l['disc'], 2, '.', ''))) . '%</span>' : '' ?><?= $l['pack'] > 0 ? ' <span class="muted small">📦 +' . e(money($l['pack'])) . '</span>' : '' ?></td><td data-label="<?= e(t('th.price')) ?>" class="num"><?= e(money($l['price'])) ?></td><td data-label="<?= e(t('th.qty')) ?>" class="num"><?= $l['qty'] ?></td><td data-label="<?= e(t('sum.total_amount')) ?>" class="num"><?= e(money($l['qty'] * $l['price'])) ?></td></tr><?php endforeach; ?>
      </tbody><tfoot><tr><td><b><?= e(t('common.total')) ?></b></td><td></td><td class="num"><b><?= $o['total_qty'] ?></b></td><td class="num"><b><?= e(money($o['total_amount'])) ?></b></td></tr></tfoot></table>
    </div>
  </details>
  <?php endforeach; ?>
</section>
<?php render_footer(); }
