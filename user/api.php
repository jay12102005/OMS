<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/orders.php';
$me  = require_login(['user'], true);
session_release_read();
$pdo = db();
$stallId = (int)$me['stall_id']; $myCat = user_category((int)$me['id']);   // a user orders only the items of his own category
// allowed payment types come from the DB (the stall admin can change them at any time)
$pp = $pdo->prepare('SELECT pay_perm FROM users WHERE id = ?'); $pp->execute([$me['id']]);
$perm = (string)$pp->fetchColumn();
$catBlocked = !stall_cat_ok($stallId, $myCat) || !cat_is_on($myCat, $stallId) || stall_cat_pending($stallId, $myCat);   // the super admin took this category away from the user's stall
// A cashier can work with several categories of his stall (all Scan & Delivery, or all Barcode) - his items are the items of all of them (one cart; the order is split per category, see below)
$myCats = user_cats_usable((int)$me['id'], $stallId);
$catBlocked = !$myCats; if ($myCats) $myCat = $myCats[0];
$saleItems = function (string $extra, array $par) use ($pdo, $myCats, $stallId): array {   // the sale items of every category of the cashier; $par = the params after the stall id
    $o = [];
    foreach ($myCats as $mc) { $q = $pdo->prepare(stall_sale_items_sql($extra, $mc, true)); $q->execute(array_merge([$stallId], $par)); foreach ($q->fetchAll() as $r) $o[] = $r; }
    return mp_rows($o, $stallId);
};
$allCombos = function () use ($myCats): array { $o = []; foreach ($myCats as $mc) foreach (today_combos($mc) as $cb) $o[] = $cb; return $o; };
$allowedPay = $perm === 'cash' ? ['cash'] : ($perm === 'online' ? ['online'] : ['cash', 'online']);
$action = $_GET['action'] ?? '';

try {
    if ($action === 'stock') {   // the user page calls this every few seconds to refresh stock/price
        $rows = $catBlocked ? [] : $saleItems(sale_items_order(), []);
        foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['price'] = (float)$r['price']; $r['weight'] = (float)$r['weight']; $r['stock'] = (int)$r['stock']; $r['stall_stock'] = (int)($r['stall_stock'] ?? $r['stock']); $r['unsold'] = (int)($r['unsold'] ?? 0); $r['stopped'] = (int)$r['stopped']; $r['pack_charge'] = (float)$r['pack_charge']; $r['discount_pct'] = (float)($r['discount_pct'] ?? 0); $r['counters'] = $r['counters'] === null ? [] : array_map('intval', explode(',', $r['counters'])); unset($r['mpos']); }
        json_out(['ok' => true, 'items' => $rows, 'combos' => $catBlocked ? [] : (book_sale_on() ? $allCombos() : []), 'gives' => $catBlocked ? [] : give_items($pdo, $stallId, $myCats)]);
    }

    // ---- Barcode system (the category of this user uses it): the user scans the barcodes, takes the money and hands the items over himself ----
    if ($action === 'bc_items' || $action === 'bc_place') {
        if (!cat_is_barcode($myCat, $stallId)) throw new RuntimeException(t('bc.not_mode'));
        if ($action === 'bc_items') {
            $rows = $catBlocked ? [] : stall_barcode_items_multi($pdo, $stallId, $myCats);
            foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['price'] = (float)$r['price']; $r['weight'] = (float)$r['weight']; $r['stock'] = (int)$r['stock']; $r['stopped'] = (int)$r['stopped']; $r['barcode'] = (string)($r['barcode'] ?? ''); $r['discount_pct'] = (float)($r['discount_pct'] ?? 0); unset($r['pack_charge'], $r['category']); }
            unset($r);
            json_out(['ok' => true, 'items' => $rows, 'combos' => $catBlocked ? [] : (book_sale_on() ? $allCombos() : []), 'gives' => $catBlocked ? [] : give_items($pdo, $stallId, $myCats)]);
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new RuntimeException(t('api.unknown'));
        csrf_verify();
        if ($catBlocked) throw new RuntimeException(t('cat.user_blocked'));
        $in  = json_input(); $pay = $in['payment'] ?? '';
        if (!in_array($pay, $allowedPay, true)) throw new RuntimeException(t('api.pick_payment'));
        [$want, $vars] = mp_want((array)($in['items'] ?? []));   // pieces per item; $vars = those at another price than the first (Multi price)
        if (!$want) throw new RuntimeException(t('api.cart_empty'));
        $book = book_sale_on();   // Book stall: item discount, combo groups and free coupons (same rules as the normal order)
        $cwant = []; $combosToday = []; $splitIn = []; $groupOf = [];
        if ($book) {
            $combosToday = array_column($allCombos(), null, 'id'); $act = free_coupons(true); $cpick = [];
            $splitIn = combo_alloc(array_values($combosToday), $want, combo_left_mode());
            foreach ($combosToday as $gid => $gr) $cpick[$gid] = intdiv(array_sum($splitIn[$gid] ?? []), $gr['pick']);   // combos formed
            foreach (($in['combos'] ?? []) as $l) {
                $gid = (int)($l['id'] ?? 0);
                $cps = array_values(array_filter(array_map('intval', (array)($l['coupons'] ?? [])), fn($x) => $x > 0));
                if (!$cps) continue;
                if (!isset($combosToday[$gid])) throw new RuntimeException(t('combo.gone'));
                foreach ($cps as $cp) if (!isset($act[$cp])) throw new RuntimeException(t('combo.err_coupon_gone'));
                $cwant[$gid] = ['coupons' => array_merge($cwant[$gid]['coupons'] ?? [], $cps)];
                if (count($cwant[$gid]['coupons']) > ($cpick[$gid] ?? 0)) throw new RuntimeException(t('combo.err_coupons'));
            }
        }
        ksort($want); $ids = array_keys($want); $ph = implode(',', array_fill(0, count($ids), '?'));
        $code = gen_order_code($pdo); $oid = 0;
        for ($try = 0; $try < 3; $try++) {
            try {
                $pdo->beginTransaction();
                if ($book && combo_limit_ready()) foreach ($myCats as $mc) if (($tmid = today_menu_id($mc)) > 0) {   // combo counts: lock the combos of today's menu, then make sure the pieces asked for inside combos are still allowed
                    $pdo->prepare('SELECT id FROM menu_combos WHERE menu_id = ? FOR UPDATE')->execute([$tmid]);
                    foreach (today_combos($mc) as $fc) foreach ($fc['items'] as $fx) if (isset($fx['left']) && (int)($splitIn[$fc['id']][$fx['item_id']] ?? 0) > (int)$fx['left']) throw new RuntimeException(t('combo.count_over', ['name' => $fx['name']]));
                }
                $pdo->prepare("SELECT item_id FROM stall_items WHERE stall_id = ? AND item_id IN ($ph) ORDER BY item_id FOR UPDATE")->execute(array_merge([$stallId], $ids));   // lock the stock rows
                $db = array_column(stall_barcode_items_multi($pdo, $stallId, $myCats, " AND i.id IN ($ph)", $ids), null, 'id');   // price / weight / discount always from the DB (items of every category of the cashier)
                if (count($db) !== count($want)) throw new RuntimeException(t('api.unavailable'));
                $lines = []; $tq = 0; $tw = 0.0; $ta = 0.0;
                $addLine = function (int $id, float $unit, float $list, float $dpct, ?string $combo, int $q) use (&$lines, &$tq, &$tw, &$ta, $db) {
                    $lines[] = ['id' => $id, 'unit' => $unit, 'list' => $list, 'disc' => $dpct, 'combo' => $combo, 'q' => $q];
                    $tq += $q; $tw += $q * (float)$db[$id]['weight']; $ta += $q * $unit;
                };
                foreach ($want as $id => $q) {
                    if (!empty($db[$id]['stopped'])) throw new RuntimeException(ctry_stop_msg($db[$id]));   // the stall admin stopped this item
                    if ($q > (int)$db[$id]['stock']) { $left = (int)$db[$id]['stock']; throw new RuntimeException($left < 1 ? t('api.out_of_stock', ['name' => $db[$id]['name']]) : t('api.only_left', ['name' => $db[$id]['name'], 'n' => $left])); }
                    $pts = mp_parts($db[$id], $q, $vars[$id] ?? []);
                    if ($book) {
                        $idisc = (float)$db[$id]['discount_pct']; $nd = []; foreach ($combosToday as $gid => $gr) if (($inC = (int)($splitIn[$gid][$id] ?? 0)) > 0) $nd[$gid] = $inC;
                        [$inP, $out] = mp_fit($pts, $nd, combo_left_mode());
                        foreach ($inP as $gid => $ps) { $gr = $combosToday[$gid]; foreach ($ps as [$price, $n]) $addLine($id, disc_price($price, (float)$gr['disc']), $price, (float)$gr['disc'], $gr['name'], $n); }   // an item can sit in several combos: one line for each combo; inside a combo: the combo discount only
                        foreach ($out as [$price, $n]) $addLine($id, disc_price($price, $idisc), $price, $idisc, null, $n);
                    } else foreach ($pts as [$price, $n]) $addLine($id, $price, $price, 0.0, null, $n);
                }
                if ($book) $lines = cart_round($lines, $stallId);   // Book: full rupees
                // A cart with items of more than one category is split exactly like on the Scan & Delivery page: every category gets its OWN order (every report by category stays exact),
                // all of them tied together by one group id. The first order keeps the code the customer sees. (Without the group column the whole cart is one order, filed under the first category.)
                $parts = [];
                foreach ($lines as $L) $parts[(string)$db[$L['id']]['category']][] = $L;
                if (!ogrp_ready() || count($parts) < 2) { $oc0 = (string)$db[$lines[0]['id']]['category']; foreach ($myCats as $mc) { foreach ($lines as $L) if ((string)$db[$L['id']]['category'] === $mc) { $oc0 = $mc; break 2; } } $parts = [$oc0 => $lines]; }
                $ins = $pdo->prepare('INSERT INTO order_items (order_id, item_id, item_name, price, weight, qty, delivered_qty, pack_charge' . ($book ? ', list_price, discount_pct, combo_name' : '') . ') VALUES (?,?,?,?,?,?,?,0' . ($book ? ',?,?,?' : '') . ')');
                $dec = $pdo->prepare('UPDATE stall_items SET stock = stock - ? WHERE item_id = ? AND stall_id = ? AND stock >= ?');
                $del = $pdo->prepare('INSERT INTO deliveries (order_item_id, qty, delivered_by) VALUES (?,?,?)');
                $oid = 0; $partIds = []; $partOf = [];
                foreach ($parts as $pCat => $pLines) {
                    $pq = 0; $pw = 0.0; $pa = 0.0;
                    foreach ($pLines as $L) { $pq += $L['q']; $pw += $L['q'] * (float)$db[$L['id']]['weight']; $pa += $L['q'] * $L['unit']; }
                    $pCode = $oid === 0 ? $code : gen_order_code($pdo);
                    $pdo->prepare('INSERT INTO orders (order_code, ' . (orders_ev_ready() ? 'event_id, ' : '') . 'stall_id, category, user_id, payment_method, total_qty, total_weight, total_amount) VALUES (?,' . (orders_ev_ready() ? '?,' : '') . '?,?,?,?,?,?,?)')->execute(array_merge([$pCode], orders_ev_ready() ? [ev()] : [], [$stallId, (string)$pCat, $me['id'], $pay, $pq, $pw, round($pa, 2)]));
                    $thisId = (int)$pdo->lastInsertId(); $partIds[] = $thisId; $partOf[(string)$pCat] = $thisId; if ($oid === 0) $oid = $thisId;
                    foreach ($pLines as $L) {
                        $id = $L['id'];
                        $dec->execute([$L['q'], $id, $stallId, $L['q']]);
                        if ($dec->rowCount() !== 1) throw new RuntimeException(t('api.stock_gone', ['name' => $db[$id]['name']]));
                        $ins->execute(array_merge([$thisId, $id, mp_name($db[$id], (float)$L['list'], $stallId), $L['unit'], $db[$id]['weight'], $L['q'], $L['q']], $book ? [$L['list'], $L['disc'], $L['combo']] : []));
                        $oiid = (int)$pdo->lastInsertId();
                        $del->execute([$oiid, $L['q'], $me['id']]);   // handed over right now, by the user himself
                        pool_use($pdo, $stallId, $oiid, (int)$id, (int)$L['q']);   // the stock item (dish) of this item goes down
                    }
                }
                if (count($partIds) > 1) $pdo->prepare('UPDATE orders SET group_id = ? WHERE id IN (' . implode(',', array_map('intval', $partIds)) . ')')->execute([$oid]);
                if ($book) {   // the free coupons given: one row each (a free coupon belongs to the order (category) of its combo)
                    $act = free_coupons(true); $insC = $pdo->prepare('INSERT INTO order_coupons (order_id, coupon_id, coupon_name, combo_name) VALUES (?,?,?,?)');
                    foreach ($cwant as $cid => $cw) { $cc0 = ''; foreach (array_keys($splitIn[$cid] ?? []) as $x0) { $cc0 = (string)($db[$x0]['category'] ?? ''); if ($cc0 !== '') break; } $tid = $partOf[$cc0] ?? $oid;
                        foreach ($cw['coupons'] as $cp) $insC->execute([$tid, $cp, $act[$cp], $combosToday[$cid]['name']]); }
                }
                give_apply($pdo, $stallId, $oid, $myCats, $in['give'] ?? []);   // Book: stock-only items given with the order (not shown on it)
                $pdo->commit(); break;
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                if (in_array(($e->errorInfo[1] ?? 0), [1213, 1205], true) && $try < 2) { usleep(random_int(30000, 120000)); continue; }   // deadlock / lock wait: just retry
                if (($e->errorInfo[1] ?? 0) == 1062 && $try < 2) { $code = gen_order_code($pdo); continue; }
                throw $e;
            }
        }
        $order = fetch_orders($pdo, 'o.id = ?', [$oid])[0];
        if (count($partIds ?? []) > 1) {   // one receipt for the customer: the items and the total of all the parts of the cart
            foreach (fetch_orders($pdo, 'o.group_id = ? AND o.id <> ?', [$oid, $oid], 'o.id', 10) as $x) { $order['items'] = array_merge($order['items'], $x['items']); $order['coupons'] = array_merge($order['coupons'] ?? [], $x['coupons'] ?? []); foreach (['total_qty', 'total_amount', 'total_weight'] as $f) if (isset($order[$f])) $order[$f] += $x[$f] ?? 0; }
        }
        json_out(['ok' => true, 'order' => $order]);
    }

    if ($action === 'new_code') {
        json_out(['ok' => true, 'code' => gen_order_code($pdo)]);
    }

    if ($action === 'place' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (dn_active($stallId)) throw new RuntimeException(t('api.dn_cashier'));   // an old page is still open: the Order person takes the orders now
        csrf_verify();
        if ($catBlocked) throw new RuntimeException(t('cat.user_blocked'));
        $in  = json_input();
        $rid = rid_clean($in['rid'] ?? ''); $ridWhat = json_encode([$in['payment'] ?? '', $in['items'] ?? [], $in['combos'] ?? [], $in['give'] ?? [], $in['pack'] ?? []]) . (isset($in['table']) ? '|' . json_encode($in['table']) : '');
        $reply = function (int $oid) use ($pdo): void {   // the order as the page prints it
            $order = fetch_orders($pdo, 'o.id = ?', [$oid])[0];
            if ((int)($order['group'] ?? 0) > 0) {   // one receipt for the customer: the items and the total of all the parts of the cart
                foreach (fetch_orders($pdo, 'o.group_id = ? AND o.id <> ?', [$oid, $oid], 'o.id', 10) as $x) { $order['items'] = array_merge($order['items'], $x['items']); $order['coupons'] = array_merge($order['coupons'] ?? [], $x['coupons'] ?? []); foreach (['total_qty', 'total_amount', 'total_weight'] as $f) if (isset($order[$f])) $order[$f] += $x[$f] ?? 0; }
            }
            json_out(['ok' => true, 'order' => $order]);
        };
        if ($done = rid_done('place', $rid, $ridWhat)) $reply($done);   // the answer of this same order was lost: give the order that was made, never a second one
        $pay = $in['payment'] ?? '';
        if (!in_array($pay, $allowedPay, true)) throw new RuntimeException(t('api.pick_payment'));
        $table = kt_table_in($stallId, $in['table'] ?? '');   // the stall works with table numbers: no order without one
        $book = book_sale_on();   // Book stall: item discount, combos and free coupons

        // If the same item comes twice, add the quantities
        [$want, $vars] = mp_want((array)($in['items'] ?? []));   // $vars = the pieces at another price than the first (Multi price)
        // Book: the menu's combo groups. Any N pieces of a group = one combo (group discount %); the pieces that do not fill a combo are sold at the item's own discount.
        // The cashier only sends the free coupon he chose for each formed combo: combos = [{id: group id, coupons: [free coupon id, ...]}]
        $cwant = []; $combosToday = []; $cpick = []; $splitIn = [];
        if ($book) {
            $combosToday = array_column($allCombos(), null, 'id'); $act = free_coupons(true);
            $splitIn = combo_alloc(array_values($combosToday), $want, combo_left_mode());
            foreach ($combosToday as $gid => $gr) $cpick[$gid] = intdiv(array_sum($splitIn[$gid] ?? []), $gr['pick']);   // combos formed
            foreach (($in['combos'] ?? []) as $l) {
                $gid = (int)($l['id'] ?? 0);
                $cps = array_values(array_filter(array_map('intval', (array)($l['coupons'] ?? [])), fn($x) => $x > 0));
                if (!$cps) continue;
                if (!isset($combosToday[$gid])) throw new RuntimeException(t('combo.gone'));
                foreach ($cps as $cp) if (!isset($act[$cp])) throw new RuntimeException(t('combo.err_coupon_gone'));
                $cwant[$gid] = ['coupons' => array_merge($cwant[$gid]['coupons'] ?? [], $cps)];
                if (count($cwant[$gid]['coupons']) > ($cpick[$gid] ?? 0)) throw new RuntimeException(t('combo.err_coupons'));
            }
        }
        if (!$want) throw new RuntimeException(t('api.cart_empty'));
        $packWant = array_flip(array_map('intval', (array)($in['pack'] ?? [])));   // item ids for which the user ticked packaging

        $need = $want;   // pieces needed from the stock = what is in the cart (combo pieces are cart items too)

        // Price/weight always come from the DB (the client is never trusted)
        $ids = array_keys($need);
        $db = $catBlocked ? [] : array_column($saleItems(' AND i.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids), null, 'id');   // the items of every category of this cashier
        $orderCat = $myCat; foreach ($myCats as $mc) { foreach ($db as $dx) if ($dx['category'] === $mc) { $orderCat = $mc; break 2; } }   // the order is filed under the first category (of the cashier) that has an item in it
        if (count($db) !== count($need)) throw new RuntimeException(t('api.unavailable'));

        ksort($need);   // always lock/update in the same order => no deadlocks
        foreach ($need as $id => $q) {
            if (!empty($db[$id]['stopped'])) throw new RuntimeException(ctry_stop_msg($db[$id]));   // the stall admin stopped this item
            if ($q > (int)$db[$id]['stock']) {
                $left = (int)$db[$id]['stock'];
                throw new RuntimeException($left < 1 ? t('api.out_of_stock', ['name' => $db[$id]['name']]) : t('api.only_left', ['name' => $db[$id]['name'], 'n' => $left]));
            }
        }

        // the lines of the order: item, unit price (after discount / with packaging), list price, discount %, combo name, quantity
        $lines = []; $tq = 0; $tw = 0.0; $ta = 0.0;
        $addLine = function (int $id, float $unit, float $list, float $dpct, ?string $combo, int $q, float $pk) use (&$lines, &$tq, &$tw, &$ta, $db) {
            $lines[] = ['id' => $id, 'unit' => $unit, 'list' => $list, 'disc' => $dpct, 'combo' => $combo, 'q' => $q, 'pk' => $pk];
            $tq += $q; $tw += $q * (float)$db[$id]['weight']; $ta += $q * $unit;
        };
        ksort($want);
        foreach ($want as $id => $q) {
            $pts = mp_parts($db[$id], $q, $vars[$id] ?? []); $pk = isset($packWant[$id]) ? round((float)$db[$id]['pack_charge'], 2) : 0.0;   // packing is added after the discount
            if ($book) {
                $idisc = (float)$db[$id]['discount_pct']; $nd = []; foreach ($combosToday as $gid => $gr) if (($inC = (int)($splitIn[$gid][$id] ?? 0)) > 0) $nd[$gid] = $inC;
                [$inP, $out] = mp_fit($pts, $nd, combo_left_mode());
                foreach ($inP as $gid => $ps) { $gr = $combosToday[$gid]; foreach ($ps as [$price, $n]) $addLine($id, round(disc_price($price, (float)$gr['disc']) + $pk, 2), $price, (float)$gr['disc'], $gr['name'], $n, $pk); }   // an item can sit in several combos: one line for each combo; inside a combo: the combo discount only (the item discount is not added)
                foreach ($out as [$price, $n]) $addLine($id, round(disc_price($price, $idisc) + $pk, 2), $price, $idisc, null, $n, $pk);
            }
            else foreach ($pts as [$price, $n]) $addLine($id, round($price + $pk, 2), $price, 0.0, null, $n, $pk);
        }

        if ($book) $lines = cart_round($lines, $stallId);   // Book: full rupees

        $code = (string)($in['code'] ?? '');
        if (!valid_order_code($code) || order_code_exists($pdo, $code)) $code = gen_order_code($pdo);

        $oid = 0;
        for ($try = 0; $try < 3; $try++) {
            try {
                $pdo->beginTransaction();
                if ($book && combo_limit_ready()) foreach ($myCats as $mc) if (($tmid = today_menu_id($mc)) > 0) {   // combo counts: lock the combos of today's menu, then make sure the pieces asked for inside combos are still allowed
                    $pdo->prepare('SELECT id FROM menu_combos WHERE menu_id = ? FOR UPDATE')->execute([$tmid]);
                    foreach (today_combos($mc) as $fc) foreach ($fc['items'] as $fx) if (isset($fx['left']) && (int)($splitIn[$fc['id']][$fx['item_id']] ?? 0) > (int)$fx['left']) throw new RuntimeException(t('combo.count_over', ['name' => $fx['name']]));
                }
                // Stock is NOT taken now (it goes down when a seller delivers). Lock the stall's stock rows and re-check what is still available.
                $ids = array_keys($need);
                $pdo->prepare('SELECT item_id FROM stall_items WHERE stall_id = ? AND item_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY item_id FOR UPDATE')->execute(array_merge([$stallId], $ids));
                $reRows = array_column($saleItems(' AND i.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids), null, 'id'); $avail = array_column($reRows, 'stock', 'id');
                foreach ($need as $id => $q) {
                    if (!empty($reRows[$id]['stopped'])) throw new RuntimeException(ctry_stop_msg($reRows[$id]));   // stopped while the order was being placed
                    if ($q > (int)($avail[$id] ?? 0)) throw new RuntimeException(t('api.stock_gone', ['name' => $db[$id]['name']]));
                }
                // A cart with items of more than one category is split: every category gets its OWN order (so every report by category stays exact),
                // all of them tied together by one group id. The first order keeps the code the customer sees; a seller who scans it finds his own part through the group.
                $parts = [];
                foreach ($lines as $L) $parts[(string)$db[$L['id']]['category']][] = $L;
                if (!ogrp_ready() || count($parts) < 2) $parts = ['' => $lines];
                $offMemo = []; $offFor = function (int $x) use (&$offMemo, $pdo, $stallId, $db): bool { return $offMemo[$x] ??= serving_clearly_off($pdo, (int)$stallId, (string)$db[$x]['category']) && !serving_counter_has($pdo, (int)$stallId, $x); };   // Serving OFF for the category of an item and no working counter holds it: no seller delivers it
                $decOff = $pdo->prepare('UPDATE stall_items SET stock = stock - ? WHERE item_id = ? AND stall_id = ? AND stock >= ?');
                $delOff = $pdo->prepare('INSERT INTO deliveries (order_item_id, qty, delivered_by) VALUES (?,?,?)');
                $oid = 0; $partIds = []; $partOf = [];
                foreach ($parts as $pCat => $pLines) {
                    $pq = 0; $pw = 0.0; $pa = 0.0; $pItems = [];
                    foreach ($pLines as $L) { $pq += $L['q']; $pw += $L['q'] * (float)$db[$L['id']]['weight']; $pa += $L['q'] * $L['unit']; $pItems[(int)$L['id']] = 1; }
                    $pCode = $oid === 0 ? $code : gen_order_code($pdo);
                    $pdo->prepare('INSERT INTO orders (order_code, ' . (orders_ev_ready() ? 'event_id, ' : '') . 'stall_id, category, user_id, payment_method, total_qty, total_weight, total_amount) VALUES (?,' . (orders_ev_ready() ? '?,' : '') . '?,?,?,?,?,?,?)')
                        ->execute(array_merge([$pCode], orders_ev_ready() ? [ev()] : [], [$stallId, $pCat !== '' ? $pCat : $orderCat, $me['id'], $pay, $pq, $pw, round($pa, 2)]));
                    $thisId = (int)$pdo->lastInsertId(); $partIds[] = $thisId; $partOf[(string)$pCat] = $thisId; if ($oid === 0) $oid = $thisId;
                    $sellerOff = false; foreach ($pItems as $x => $_q) if ($offFor((int)$x)) $sellerOff = true;   // Serving switched OFF: no seller delivers - the order counts as delivered right now and the stock of this stall goes down now
                    $ins = $pdo->prepare('INSERT INTO order_items (order_id, item_id, item_name, price, weight, qty, pack_charge' . ($book ? ', list_price, discount_pct, combo_name' : '') . ($sellerOff ? ', delivered_qty' : '') . ') VALUES (?,?,?,?,?,?,?' . ($book ? ',?,?,?' : '') . ($sellerOff ? ',?' : '') . ')');
                    foreach ($pLines as $L) {
                        $id = $L['id'];
                        $ins->execute(array_merge([$thisId, $id, mp_name($db[$id], (float)$L['list'], $stallId), $L['unit'], $db[$id]['weight'], $L['q'], $L['pk']], $book ? [$L['list'], $L['disc'], $L['combo']] : [], $sellerOff ? [$offFor((int)$id) ? $L['q'] : 0] : []));
                        $lineId = (int)$pdo->lastInsertId();   // read it right after the INSERT (an UPDATE resets it)
                        pool_use($pdo, $stallId, $lineId, (int)$id, (int)$L['q']);   // the stock item (dish) of this item goes down
                        if ($sellerOff && $offFor((int)$id)) {
                            $decOff->execute([$L['q'], $id, $stallId, $L['q']]);
                            if ($decOff->rowCount() !== 1) throw new RuntimeException(t('api.stock_gone', ['name' => $db[$id]['name']]));
                            $delOff->execute([$lineId, $L['q'], $me['id']]);   // closed by the Coupon Cashier's own order
                        }
                    }
                }
                kt_new_order($pdo, $stallId, $partIds, $table);   // a stall with a Kitchen person: the coupon goes to the kitchen first
                if (count($partIds) > 1) $pdo->prepare('UPDATE orders SET group_id = ? WHERE id IN (' . implode(',', array_map('intval', $partIds)) . ')')->execute([$oid]);
                if ($book) {   // the free coupons given: one row each (name kept on the order, so a later delete/rename of the coupon changes nothing)
                    $act = free_coupons(true); $insC = $pdo->prepare('INSERT INTO order_coupons (order_id, coupon_id, coupon_name, combo_name) VALUES (?,?,?,?)');
                    foreach ($cwant as $cid => $cw) { $cc0 = ''; foreach (array_keys($splitIn[$cid] ?? []) as $x0) { $cc0 = (string)($db[$x0]['category'] ?? ''); if ($cc0 !== '') break; } $tid = $partOf[$cc0] ?? $oid;   /* a free coupon belongs to the order (category) of its combo */
                        foreach ($cw['coupons'] as $cp) $insC->execute([$tid, $cp, $act[$cp], $combosToday[$cid]['name']]); }
                }
                give_apply($pdo, $stallId, $oid, $myCats, $in['give'] ?? []);   // Book: stock-only items given with the order (not shown on it)
                $pdo->commit();
                break;
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                if (in_array(($e->errorInfo[1] ?? 0), [1213, 1205], true) && $try < 2) { usleep(random_int(30000, 120000)); continue; }   // deadlock / lock wait: just retry
                if (($e->errorInfo[1] ?? 0) == 1062 && $try < 2) { $code = gen_order_code($pdo); continue; } // code race: new code
                throw $e;
            }
        }
        rid_save('place', $rid, $ridWhat, $oid);
        $reply($oid);
    }

    json_out(['ok' => false, 'error' => t('api.unknown')], 400);
} catch (PDOException $e) {   // a database error must never reach the screen
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[OMS user/api] ' . $e->getMessage());
    json_out(['ok' => false, 'error' => t('api.server')], 500);
} catch (RuntimeException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    json_out(['ok' => false, 'error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[OMS user/api] ' . $e->getMessage());
    json_out(['ok' => false, 'error' => t('api.server')], 500);
}
