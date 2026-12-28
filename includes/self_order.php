<?php
/* ===== SELF ORDER (Settings > Other setting) =====
 * OFF (default) = nothing changes anywhere. ON = the stall admin of a ticked stall has a page "Self order": he picks a date, sees the menu of that date and sells from the stock of that date.
 * A self order is handed over at once: it is saved as delivered ON THE PICKED DATE, so every report counts it on that date. The Godown admin can then also do a First assign for an earlier date.
 * No new tables: event_settings self_order_on / self_order_stalls. The money is with the stall admin already, so it counts as collected (self_sales() in includes/user_collect.php). */
require_once __DIR__ . '/orders.php';
require_once __DIR__ . '/suspect.php';

function so_on(): bool { return app_settings_ready() && setting_get('self_order_on', '0') === '1'; }
function so_stalls(): array { return array_values(array_filter(array_map('intval', explode(',', (string)setting_get('self_order_stalls', ''))))); }
function so_ok(int $stallId): bool { return $stallId > 0 && so_on() && in_array($stallId, so_stalls(), true); }
/** a real date, not later than the current business day; anything else = '' */
function so_date($d): string { return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && date('Y-m-d', (int)strtotime($d)) === $d && $d <= business_date() ? $d : ''; }
/** the categories the stall admin may sell: ON for his stall (and his own, when he manages only some) */
function so_cats(int $stallId): array { return array_values(array_filter(stall_cats_on($stallId), fn($c) => !stall_cat_pending($stallId, $c))); }

/** What came into the stall minus what went out of it, per item, in the business days $d1..$d2 (item id => pieces, can be negative) */
function so_net(PDO $pdo, int $sid, array $ids, string $d1, string $d2): array {
    $ids = array_values(array_unique(array_map('intval', $ids))); if (!$ids || $d1 > $d2) return [];
    $in = implode(',', $ids); $f = day_window($d1)[0]; $t = day_window($d2)[1]; $o = [];
    $add = function (string $sql, array $par, int $sign) use ($pdo, &$o) { $q = $pdo->prepare($sql); $q->execute($par); foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) $o[(int)$r[0]] = ($o[(int)$r[0]] ?? 0) + $sign * (int)$r[1]; };
    $add("SELECT x.item_id, SUM(x.qty) FROM stock_order_items x JOIN stock_orders so ON so.id = x.stock_order_id WHERE so.stall_id = ? AND so.status = 'dispatched' AND so.dispatched_at >= ? AND so.dispatched_at < ? AND x.item_id IN ($in) GROUP BY x.item_id", [$sid, $f, $t], 1);
    if (carry_ready()) $add("SELECT item_id, SUM(qty) FROM stock_first_assign WHERE stall_id = ? AND assign_date BETWEEN ? AND ? AND item_id IN ($in) GROUP BY item_id", [$sid, $d1, $d2], 1);
    if (dst_ready()) $add("SELECT item_id, SUM(qty) FROM stall_direct_stock WHERE stall_id = ? AND created_at >= ? AND created_at < ? AND item_id IN ($in) GROUP BY item_id", [$sid, $f, $t], 1);
    // a delivery takes from the stock of the stall of the person who gave it
    $add("SELECT oi.item_id, SUM(d.qty) FROM deliveries d JOIN order_items oi ON oi.id = d.order_item_id JOIN users u ON u.id = d.delivered_by WHERE u.stall_id = ? AND d.delivered_at >= ? AND d.delivered_at < ? AND oi.item_id IN ($in) GROUP BY oi.item_id", [$sid, $f, $t], -1);
    // refunded after delivery and not put back: gone on the day of the order, although the delivery row is gone too
    if (schema_has("SHOW TABLES LIKE 'refunds'")) $add("SELECT r.item_id, SUM(r.qty_delivered) FROM refunds r JOIN orders o ON o.id = r.order_id WHERE r.stall_id = ? AND r.stock_back = 0 AND o.created_at >= ? AND o.created_at < ? AND r.item_id IN ($in) GROUP BY r.item_id", [$sid, $f, $t], -1);
    if (schema_has("SHOW TABLES LIKE 'stock_return_items'")) $add("SELECT x.item_id, SUM(x.qty) FROM stock_return_items x JOIN stock_returns r ON r.id = x.return_id WHERE r.stall_id = ? AND r.created_at >= ? AND r.created_at < ? AND x.item_id IN ($in) GROUP BY x.item_id", [$sid, $f, $t], -1);
    if (dmg_ready()) $add("SELECT x.item_id, SUM(x.qty) FROM damage_return_items x JOIN damage_returns r ON r.id = x.return_id WHERE r.stall_id = ? AND r.status <> 'rejected' AND r.created_at >= ? AND r.created_at < ? AND x.item_id IN ($in) GROUP BY x.item_id", [$sid, $f, $t], -1);
    if (bhet_ready()) $add("SELECT x.item_id, SUM(x.qty) FROM bhet_items x JOIN bhet_records r ON r.id = x.bhet_id WHERE r.stall_id = ? AND r.created_at >= ? AND r.created_at < ? AND x.item_id IN ($in) GROUP BY x.item_id", [$sid, $f, $t], -1);
    if (gdr_ready()) $add("SELECT item_id, SUM(qty) FROM gdr_log WHERE stall_id = ? AND kind = 'return' AND day BETWEEN ? AND ? AND item_id IN ($in) GROUP BY item_id", [$sid, $d1, $d2], -1);   // went back to the godown
    return $o;
}
/** Stock of an EARLIER day that can still be sold: item id => pieces.
 *  Not carried forward (starts from 0 every day): what came in on that day minus what went out on that day.
 *  Carried forward (one stock that goes on): what the stall had at the end of that day, but never more than it really has free now. */
function so_day_stock(PDO $pdo, int $sid, array $ids, string $day): array {
    $ids = array_values(array_unique(array_map('intval', $ids))); if (!$ids) return [];
    $in = implode(',', $ids); $daily = []; $carry = []; $out = [];
    foreach ($pdo->query('SELECT id, ' . (carry_ready() ? 'carry_forward' : '1') . " AS cf FROM items WHERE id IN ($in)")->fetchAll() as $r) if ((int)$r['cf']) $carry[] = (int)$r['id']; else $daily[] = (int)$r['id'];
    if ($daily) { $n = so_net($pdo, $sid, $daily, $day, $day); foreach ($daily as $i) $out[$i] = max(0, $n[$i] ?? 0); }
    if ($carry) {
        $n = so_net($pdo, $sid, $carry, date('Y-m-d', strtotime($day . ' +1 day')), business_date()); $cin = implode(',', $carry);
        $q = $pdo->prepare("SELECT item_id, stock FROM stall_items WHERE stall_id = ? AND item_id IN ($cin)"); $q->execute([$sid]); $live = array_map('intval', array_column($q->fetchAll(), 'stock', 'item_id'));
        $q = $pdo->prepare("SELECT oi.item_id i, SUM(oi.qty - oi.delivered_qty) q FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE oi.item_id IN ($cin) AND o.stall_id = ? AND oi.delivered_qty < oi.qty" . held_sql('o') . ' GROUP BY oi.item_id'); $q->execute([$sid]); $held = array_column($q->fetchAll(), 'q', 'i');
        foreach ($carry as $i) $out[$i] = max(0, min(($live[$i] ?? 0) - (int)($held[$i] ?? 0), ($live[$i] ?? 0) - ($n[$i] ?? 0)));
    }
    return $out;
}

/** the items the stall admin can sell on $day (menu, price, sellers: same rules as the Coupon Cashier), ready for the page. $only = just these item ids */
function so_items(PDO $pdo, int $sid, array $cats, string $day, array $only = []): array {
    sale_day($day); $rows = []; $old = $day !== business_date();
    $x = $only ? ' AND i.id IN (' . implode(',', array_map('intval', $only)) . ')' : '';
    foreach ($cats as $c) {
        $bar = cat_is_barcode($c, $sid);
        $q = $pdo->prepare(dn_on($sid) ? dn_items_sql($x, $c) : ($bar ? stall_barcode_items_sql($x, $c) : stall_sale_items_sql($x . sale_items_order(), $c, true))); $q->execute([$sid]);
        foreach ($q->fetchAll() as $r) { if ($bar) $r['pack_charge'] = 0; $rows[] = $r; }   // the barcode system has no packing charge
    }
    $ds = $old ? so_day_stock($pdo, $sid, array_column($rows, 'id'), $day) : [];
    $out = [];
    foreach (mp_rows($rows, $sid) as $r) {
        $id = (int)$r['id']; $st = $old ? (int)($ds[$id] ?? 0) : (int)$r['stock'];
        $out[] = ['id' => $id, 'name' => $r['name'], 'category' => $r['category'], 'price' => (float)$r['price'], 'weight' => (float)$r['weight'], 'pack_charge' => (float)$r['pack_charge'], 'discount_pct' => (float)($r['discount_pct'] ?? 0),
            'counters' => [], 'stock' => max(0, $st), 'stall_stock' => $old ? $st : (int)($r['stall_stock'] ?? $r['stock']), 'unsold' => $old ? 0 : (int)($r['unsold'] ?? 0), 'stopped' => (int)$r['stopped'] === 2 ? 2 : ($old ? 0 : (int)$r['stopped'])] + (isset($r['prices']) ? ['prices' => $r['prices']] : []);
    }
    return $out;
}
function so_combos(array $cats, string $day): array { sale_day($day); $o = []; if (book_sale_on()) foreach ($cats as $c) foreach (today_combos($c) as $cb) $o[] = $cb; return $o; }

/** Saves a self order: handed over at once, on the picked day. Returns the id of the (first) order. Throws RuntimeException with a message for the page. */
function so_place(PDO $pdo, array $me, int $sid, array $cats, string $day, array $in): int {
    $pay = $in['payment'] ?? ''; if (!in_array($pay, ['cash', 'online'], true)) throw new RuntimeException(t('api.pick_payment'));
    if (!$cats) throw new RuntimeException(t('cat.user_blocked'));
    [$want, $vars] = mp_want((array)($in['items'] ?? []));   // $vars = the pieces at another price than the first (Multi price)
    if (!$want) throw new RuntimeException(t('api.cart_empty'));
    ksort($want); $ids = array_keys($want); $ph = implode(',', $ids);
    $packWant = array_flip(array_map('intval', (array)($in['pack'] ?? [])));
    sale_day($day); $old = $day !== business_date(); $book = book_sale_on(); $act = $book ? free_coupons(true) : [];
    // an earlier day: the same clock time, but on that day
    $at = $old ? date('Y-m-d H:i:s', strtotime(day_window($day)[0]) + max(0, min(86399, now_ts() - strtotime(day_window(business_date())[0])))) : null;
    $daily = [];
    if ($old && carry_ready()) $daily = array_flip(array_map('intval', $pdo->query("SELECT id FROM items WHERE id IN ($ph) AND carry_forward = 0")->fetchAll(PDO::FETCH_COLUMN)));   // the stock of an earlier day of these items is not in today's stall stock
    for ($try = 0; ; $try++) {
        try {
            $pdo->beginTransaction();
            // every lock first, so all that is read afterwards is the latest
            if ($book && combo_limit_ready()) foreach ($cats as $c) if (($tm = today_menu_id($c)) > 0) $pdo->prepare('SELECT id FROM menu_combos WHERE menu_id = ? FOR UPDATE')->execute([$tm]);
            $pdo->prepare("SELECT item_id FROM stall_items WHERE stall_id = ? AND item_id IN ($ph) ORDER BY item_id FOR UPDATE")->execute([$sid]);
            $db = array_column(so_items($pdo, $sid, $cats, $day, $ids), null, 'id');   // price / weight / stock always from the DB
            if (count($db) !== count($want)) throw new RuntimeException(t('api.unavailable'));
            foreach ($want as $id => $q) {
                if ($db[$id]['stopped']) throw new RuntimeException(ctry_stop_msg($db[$id]));
                if ($q > $db[$id]['stock']) throw new RuntimeException($db[$id]['stock'] < 1 ? t('api.out_of_stock', ['name' => $db[$id]['name']]) : t('api.only_left', ['name' => $db[$id]['name'], 'n' => $db[$id]['stock']]));
            }
            $combos = []; $split = []; $cwant = [];
            if ($book) {   // Book stall: item discount, combo groups and free coupons (same rules as the Coupon Cashier)
                $combos = array_column(so_combos($cats, $day), null, 'id'); $split = combo_alloc(array_values($combos), $want, combo_left_mode());
                foreach ($combos as $gid => $g) foreach ($g['items'] as $fx) if (isset($fx['left']) && (int)($split[$gid][$fx['item_id']] ?? 0) > (int)$fx['left']) throw new RuntimeException(t('combo.count_over', ['name' => $fx['name']]));
                foreach ((array)($in['combos'] ?? []) as $l) {
                    $gid = (int)($l['id'] ?? 0); $cps = array_values(array_filter(array_map('intval', (array)($l['coupons'] ?? [])), fn($x) => $x > 0)); if (!$cps) continue;
                    if (!isset($combos[$gid])) throw new RuntimeException(t('combo.gone'));
                    foreach ($cps as $cp) if (!isset($act[$cp])) throw new RuntimeException(t('combo.err_coupon_gone'));
                    $cwant[$gid] = array_merge($cwant[$gid] ?? [], $cps);
                    if (count($cwant[$gid]) > intdiv(array_sum($split[$gid] ?? []), $combos[$gid]['pick'])) throw new RuntimeException(t('combo.err_coupons'));
                }
            }
            $parts = [];   // one order per category (as always), tied together by one group id
            $add = function (int $id, float $price, float $base, float $dpct, ?string $combo, int $q) use (&$parts, $db, $packWant) {
                $pk = isset($packWant[$id]) ? round($db[$id]['pack_charge'], 2) : 0.0;   // packing comes after the discount
                $parts[(string)$db[$id]['category']][] = ['id' => $id, 'unit' => round($base + $pk, 2), 'list' => round($price, 2), 'disc' => $dpct, 'combo' => $combo, 'q' => $q, 'pk' => $pk];
            };
            foreach ($want as $id => $q) {
                $pts = mp_parts($db[$id], $q, $vars[$id] ?? []);
                if (!$book) { foreach ($pts as [$p, $n]) $add($id, $p, $p, 0.0, null, $n); continue; }
                $idisc = $db[$id]['discount_pct']; $nd = []; foreach ($combos as $gid => $g) if (($n = (int)($split[$gid][$id] ?? 0)) > 0) $nd[$gid] = $n;
                [$inP, $rest] = mp_fit($pts, $nd, combo_left_mode());
                foreach ($inP as $gid => $ps) foreach ($ps as [$p, $n]) $add($id, $p, disc_price($p, (float)$combos[$gid]['disc']), (float)$combos[$gid]['disc'], $combos[$gid]['name'], $n);
                foreach ($rest as [$p, $n]) $add($id, $p, disc_price($p, $idisc), $idisc, null, $n);
            }
            if ($book) { $all = []; foreach ($parts as $c => $ls) foreach ($ls as $L) $all[] = $L + ['cat' => (string)$c]; $parts = []; foreach (cart_round($all, $sid) as $L) $parts[$L['cat']][] = $L; }   // Book: full rupees
            if (!ogrp_ready() && count($parts) > 1) $parts = [array_key_first($parts) => array_merge(...array_values($parts))];
            $evc = orders_ev_ready();
            $insO = $pdo->prepare('INSERT INTO orders (order_code, ' . ($evc ? 'event_id, ' : '') . 'stall_id, category, user_id, payment_method, total_qty, total_weight, total_amount' . ($at ? ', created_at' : '') . ') VALUES (?,' . ($evc ? '?,' : '') . '?,?,?,?,?,?,?' . ($at ? ',?' : '') . ')');
            $insL = $pdo->prepare('INSERT INTO order_items (order_id, item_id, item_name, price, weight, qty, delivered_qty, pack_charge' . ($book ? ', list_price, discount_pct, combo_name' : '') . ') VALUES (?,?,?,?,?,?,?,?' . ($book ? ',?,?,?' : '') . ')');
            $insD = $pdo->prepare('INSERT INTO deliveries (order_item_id, qty, delivered_by' . ($at ? ', delivered_at' : '') . ') VALUES (?,?,?' . ($at ? ',?' : '') . ')');
            $dec = $pdo->prepare('UPDATE stall_items SET stock = stock - ? WHERE item_id = ? AND stall_id = ? AND stock >= ?');
            $oids = []; $partOf = [];
            foreach ($parts as $c => $lines) {
                $pq = 0; $pw = 0.0; $pa = 0.0; foreach ($lines as $L) { $pq += $L['q']; $pw += $L['q'] * $db[$L['id']]['weight']; $pa += $L['q'] * $L['unit']; }
                $insO->execute(array_merge([gen_order_code($pdo)], $evc ? [ev()] : [], [$sid, (string)$c, $me['id'], $pay, $pq, $pw, round($pa, 2)], $at ? [$at] : []));
                $oid = (int)$pdo->lastInsertId(); $oids[] = $oid; $partOf[(string)$c] = $oid;
                foreach ($lines as $L) {
                    if (!isset($daily[$L['id']])) { $dec->execute([$L['q'], $L['id'], $sid, $L['q']]); if ($dec->rowCount() !== 1) throw new RuntimeException(t('api.stock_gone', ['name' => $db[$L['id']]['name']])); }
                    $insL->execute(array_merge([$oid, $L['id'], mp_name($db[$L['id']], (float)$L['list'], $sid), $L['unit'], $db[$L['id']]['weight'], $L['q'], $L['q'], $L['pk']], $book ? [$L['list'], $L['disc'], $L['combo']] : []));
                    $line = (int)$pdo->lastInsertId();
                    $insD->execute(array_merge([$line, $L['q'], $me['id']], $at ? [$at] : []));   // handed over by the stall admin himself
                    pool_use($pdo, $sid, $line, (int)$L['id'], (int)$L['q']);   // the stock item (dish) of this item goes down
                }
            }
            if (count($oids) > 1) $pdo->prepare('UPDATE orders SET group_id = ? WHERE id IN (' . implode(',', $oids) . ')')->execute([$oids[0]]);
            if ($cwant) {
                $insC = $pdo->prepare('INSERT INTO order_coupons (order_id, coupon_id, coupon_name, combo_name) VALUES (?,?,?,?)');
                foreach ($cwant as $gid => $cps) { $c0 = ''; foreach (array_keys($split[$gid] ?? []) as $x) if (($c0 = (string)($db[$x]['category'] ?? '')) !== '') break; foreach ($cps as $cp) $insC->execute([$partOf[$c0] ?? $oids[0], $cp, $act[$cp], $combos[$gid]['name']]); }
            }
            give_apply($pdo, $sid, $oids[0], $cats, $in['give'] ?? []);
            $pdo->commit(); return $oids[0];
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            if ($try < 2 && in_array((int)($e->errorInfo[1] ?? 0), [1213, 1205, 1062], true)) { usleep(random_int(30000, 120000)); continue; }   // deadlock / lock wait / same code: once more
            throw $e;
        }
    }
}
/** the order as the page prints it (all parts of the cart on one receipt) */
function so_receipt(PDO $pdo, int $oid): array {
    $o = fetch_orders($pdo, 'o.id = ?', [$oid])[0];
    if ((int)($o['group'] ?? 0) > 0) foreach (fetch_orders($pdo, 'o.group_id = ? AND o.id <> ?', [$oid, $oid], 'o.id', 10) as $x) { $o['items'] = array_merge($o['items'], $x['items']); $o['coupons'] = array_merge($o['coupons'] ?? [], $x['coupons'] ?? []); foreach (['total_qty', 'total_amount', 'total_weight'] as $f) if (isset($o[$f])) $o[$f] += $x[$f] ?? 0; }
    return $o;
}
/** Self order | My Orders | Refund: the three pages of the stall admin */
function so_tabs(string $on, string $day): string {
    $d = $day !== '' && $day !== business_date() ? $day : ''; $h = '';   // the picked date goes along
    foreach (['sell' => ['stall/self_order.php' . ($d ? '?date=' . $d : ''), t('nav.self_order')], 'orders' => ['stall/self_orders.php' . ($d ? '?day=' . $d : ''), t('myo.title')], 'refund' => ['stall/self_refund.php', t('nav.refund')]] as $k => [$u, $l])
        $h .= '<a href="' . e(url($u)) . '" class="' . ($k === $on ? 'on' : '') . '">' . e($l) . '</a>';
    return '<nav class="cat-tabs">' . $h . '</nav>';
}
/** the stall admin's own self orders of one day, newest first; a cart of several categories is ONE order */
function so_my_orders(PDO $pdo, array $me, int $sid, string $day): array {
    [$f, $t] = day_window($day); $out = [];
    foreach (array_reverse(fetch_orders($pdo, 'o.stall_id = ? AND o.user_id = ? AND o.created_at >= ? AND o.created_at < ?', [$sid, (int)$me['id'], $f, $t], 'o.id DESC', 1000)) as $o) {
        $k = $o['group'] ?: $o['id'];
        if (!isset($out[$k])) { $out[$k] = $o; continue; }
        $out[$k]['items'] = array_merge($out[$k]['items'], $o['items']); $out[$k]['coupons'] = array_merge($out[$k]['coupons'], $o['coupons']);
        foreach (['total_qty', 'total_amount', 'total_weight', 'refunded'] as $x) $out[$k][$x] += $o[$x];
    }
    return array_values(array_reverse($out));
}
/** the self orders of the stall on one day (table under the page) */
function so_list_html(PDO $pdo, int $sid, string $day): string {
    [$f, $t] = day_window($day);
    $rows = fetch_orders($pdo, "o.stall_id = ? AND u.role = 'stall_admin' AND o.created_at >= ? AND o.created_at < ?", [$sid, $f, $t], 'o.id DESC', 200);
    if (!$rows) return '<p class="empty">' . e(t('selfo.none')) . '</p>';
    $sum = 0.0; $h = ''; $codes = array_column($rows, 'code', 'id');   // a cart of several categories: every part shows the printed code (the one of its first part)
    foreach ($rows as $o) {
        $sum += (float)$o['total_amount'];
        $h .= '<tr><td data-label="' . e(t('rf.order')) . '"><b class="mono">' . e($codes[$o['group']] ?? $o['code']) . '</b> <span class="muted small">' . e($o['created_label']) . '</span></td><td data-label="' . e(t('th.item')) . '">' . e(implode(', ', array_map(fn($l) => $l['name'] . ' × ' . (int)$l['qty'], $o['items'])))
            . ($o['refunded'] > 0 ? ' <span class="badge b-refund">' . e(t('rf.refunded_so_far', ['amt' => money($o['refunded'])])) . '</span>' : '') . '</td><td data-label="' . e(t('sum.payment')) . '">' . e(t('pay.' . $o['payment'])) . '</td><td data-label="' . e(t('sum.total_amount')) . '" class="num">' . e(money((float)$o['total_amount'])) . '</td></tr>';
    }
    return '<div class="st-wrap"><table class="rtable"><thead><tr><th>' . e(t('rf.order')) . '</th><th>' . e(t('th.item')) . '</th><th>' . e(t('sum.payment')) . '</th><th class="num">' . e(t('sum.total_amount')) . '</th></tr></thead><tbody>' . $h
        . '</tbody><tfoot><tr class="grand-row"><td colspan="3"><b>' . e(t('common.total')) . '</b></td><td class="num"><b>' . e(money($sum)) . '</b></td></tr></tfoot></table></div>';
}
