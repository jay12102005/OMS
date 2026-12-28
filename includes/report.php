<?php
require_once __DIR__ . '/orders.php';
require_once __DIR__ . '/cash.php';

/** All data of the admin report (filters from $g = $_GET). Used by both the page and the export.
 *  Every figure is calculated from the order lines that match ALL filters, so the numbers (and the exports) show only what is selected. */
function report_data(PDO $pdo, array $g, int $stallId, int $limit = 200): array {
    $valid = fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d) && strtotime($d) !== false;
    $date = $valid($g['date'] ?? '') ? $g['date'] : '';
    // no dates chosen = today's business day only (fast; pick From / To for a longer period)
    $from = $date ?: ($valid($g['from'] ?? '') ? $g['from'] : business_date());
    $to   = $date ?: ($valid($g['to'] ?? '')   ? $g['to']   : max(business_date(), $from));
    $pay  = in_array($g['pay'] ?? '', ['online', 'cash'], true) ? $g['pay'] : '';
    $stat = in_array($g['status'] ?? '', ['pending', 'partial', 'delivered'], true) ? $g['status'] : '';
    $q    = trim((string)($g['q'] ?? ''));
    $userId = (int)($g['user_id'] ?? 0);
    $sellerId = (int)($g['seller_id'] ?? 0);
    $item = trim((string)($g['item'] ?? ''));
    $cat = cat_is_on((string)($g['cat'] ?? ''), (int)$stallId) ? (string)$g['cat'] : '';   // '' = every category that is ON

    // Conditions that apply to the order itself (same for the ordered side and the sold side)
    $oc = cat_pick_sql('o.category', $cat, (int)$stallId); $op = [];
    if ($pay)  { $oc .= ' AND o.payment_method = ?'; $op[] = $pay; }
    if ($userId) { $oc .= ' AND o.user_id = ?'; $op[] = $userId; }
    if ($q !== '') { $oc .= ' AND (LOWER(o.order_code) LIKE ? OR u.name LIKE ?)'; $op[] = '%' . strtolower($q) . '%'; $op[] = '%' . $q . '%'; }
    $anyDel = 'EXISTS (SELECT 1 FROM order_items x WHERE x.order_id = o.id AND x.delivered_qty > 0)';
    $anyPen = 'EXISTS (SELECT 1 FROM order_items x WHERE x.order_id = o.id AND x.delivered_qty < x.qty)';
    if ($stat === 'pending')   $oc .= " AND NOT $anyDel";
    if ($stat === 'partial')   $oc .= " AND $anyDel AND $anyPen";
    if ($stat === 'delivered') $oc .= " AND NOT $anyPen";

    // ORDERED side: orders taken in this stall (by its users). Item / seller filters keep only the matching lines.
    $lineSql = function (string $al) use ($item, $sellerId) {
        $c = ''; $p = [];
        if ($item !== '') { $c .= " AND $al.item_name = ?"; $p[] = $item; }
        if ($sellerId)    { $c .= " AND EXISTS (SELECT 1 FROM deliveries dd WHERE dd.order_item_id = $al.id AND dd.delivered_by = ?)"; $p[] = $sellerId; }
        return [$c, $p];
    };
    [$lc, $lp] = $lineSql('oi');
    [$fc, $fp] = $lineSql('fi');
    $where = 'o.stall_id = ? AND o.created_at >= DATE_ADD(?, INTERVAL ' . (int)DAY_ROLLOVER_HOUR . ' HOUR) AND o.created_at < DATE_ADD(?, INTERVAL ' . (24 + (int)DAY_ROLLOVER_HOUR) . ' HOUR)' . $oc; $params = array_merge([$stallId, $from, $to], $op);
    $oWhere = $where; $oParams = $params;                       // orders that have at least one matching line
    if ($fc) { $oWhere .= " AND EXISTS (SELECT 1 FROM order_items fi WHERE fi.order_id = o.id$fc)"; $oParams = array_merge($params, $fp); }
    $from_ = 'FROM order_items oi JOIN orders o ON o.id = oi.order_id JOIN users u ON u.id = o.user_id';
    $W = $where . $lc; $P = array_merge($params, $lp);         // for line queries

    // SOLD side (money): deliveries of orders taken in THIS stall, whoever delivered them (even a seller of another stall), on the day of delivery
    $sFrom = 'FROM deliveries d JOIN order_items oi ON oi.id = d.order_item_id JOIN orders o ON o.id = oi.order_id JOIN users u ON u.id = o.user_id JOIN users sl ON sl.id = d.delivered_by';
    $SW = 'o.stall_id = ? AND d.delivered_at >= DATE_ADD(?, INTERVAL ' . (int)DAY_ROLLOVER_HOUR . ' HOUR) AND d.delivered_at < DATE_ADD(?, INTERVAL ' . (24 + (int)DAY_ROLLOVER_HOUR) . ' HOUR)' . $oc; $SP = array_merge([$stallId, $from, $to], $op);
    if ($item !== '')  { $SW .= ' AND oi.item_name = ?'; $SP[] = $item; }
    if ($sellerId)     { $SW .= ' AND d.delivered_by = ?'; $SP[] = $sellerId; }
    // DELIVERY RECORDS of this stall's sellers: every delivery they made. The price counts only for orders of this stall.
    $DW = 'sl.stall_id = ? AND d.delivered_at >= DATE_ADD(?, INTERVAL ' . (int)DAY_ROLLOVER_HOUR . ' HOUR) AND d.delivered_at < DATE_ADD(?, INTERVAL ' . (24 + (int)DAY_ROLLOVER_HOUR) . ' HOUR)' . $oc; $DP = array_merge([$stallId, $from, $to], $op);
    if ($item !== '')  { $DW .= ' AND oi.item_name = ?'; $DP[] = $item; }
    if ($sellerId)     { $DW .= ' AND d.delivered_by = ?'; $DP[] = $sellerId; }

    $st = $pdo->prepare("SELECT COUNT(DISTINCT o.id) c, COALESCE(SUM(oi.qty*oi.price),0) amt, COALESCE(SUM(oi.qty),0) q, COALESCE(SUM(oi.qty*oi.weight),0) w $from_ WHERE $W");
    $st->execute($P); $sum = $st->fetch();

    $st = $pdo->prepare("SELECT o.payment_method m, COUNT(DISTINCT o.id) c, SUM(oi.qty*oi.price) amt $from_ WHERE $W GROUP BY o.payment_method");
    $st->execute($P); $byPay = array_column($st->fetchAll(), null, 'm');

    // item-wise: ordered here (qty, amount, pending) + sold by this stall's sellers (sq, samt)
    $st = $pdo->prepare("SELECT oi.item_name n, SUM(oi.qty) q, SUM(oi.qty*oi.price) amt, SUM(oi.qty*oi.weight) w, SUM(oi.qty-oi.delivered_qty) pq
                         $from_ WHERE $W GROUP BY oi.item_name");
    $st->execute($P); $byItemMap = array_column($st->fetchAll(), null, 'n');
    $st = $pdo->prepare("SELECT oi.item_name n, SUM(d.qty) sq, SUM(d.qty*oi.price) samt, SUM(d.qty*oi.weight) sw $sFrom WHERE $SW GROUP BY oi.item_name");
    $st->execute($SP);
    foreach ($st->fetchAll() as $r) {
        $byItemMap[$r['n']] = ($byItemMap[$r['n']] ?? ['n' => $r['n'], 'q' => 0, 'amt' => 0, 'w' => 0, 'pq' => 0]) + ['sq' => 0, 'samt' => 0];
        $byItemMap[$r['n']]['sq'] = (int)$r['sq']; $byItemMap[$r['n']]['samt'] = (float)$r['samt'];
    }
    foreach ($byItemMap as &$r) { $r += ['sq' => 0, 'samt' => 0]; } unset($r);
    $byItem = array_values($byItemMap);
    usort($byItem, fn($a, $b) => code_name_cmp((string)$a['n'], (string)$b['n']));

    $st = $pdo->prepare("SELECT DATE(DATE_SUB(o.created_at, INTERVAL " . (int)DAY_ROLLOVER_HOUR . " HOUR)) d, COUNT(DISTINCT o.id) c, SUM(oi.qty*oi.price) amt $from_ WHERE $W GROUP BY DATE(DATE_SUB(o.created_at, INTERVAL " . (int)DAY_ROLLOVER_HOUR . " HOUR)) ORDER BY d DESC");
    $st->execute($P); $byDay = $st->fetchAll();
    $maxDay = max(array_merge([1], array_map(fn($r) => (float)$r['amt'], $byDay)));

    // pending = ordered in this stall but nobody has come to take it yet
    $st = $pdo->prepare("SELECT COALESCE(SUM((oi.qty-oi.delivered_qty)*oi.price),0) pamt, COALESCE(SUM(oi.qty-oi.delivered_qty),0) pq,
                                COUNT(DISTINCT CASE WHEN oi.delivered_qty < oi.qty THEN o.id END) po $from_ WHERE $W");
    $st->execute($P); $pend = $st->fetch();
    // sold = delivered orders of this stall (money stays in the stall that took the order)
    $st = $pdo->prepare("SELECT COALESCE(SUM(d.qty*oi.price),0) samt, COALESCE(SUM(d.qty),0) sq $sFrom WHERE $SW");
    $st->execute($SP); $pend += $st->fetch();

    // per order taker: how many orders and how much money they created
    $st = $pdo->prepare("SELECT u.name n, COUNT(DISTINCT o.id) c, SUM(oi.qty*oi.price) amt,
                                SUM(CASE WHEN o.payment_method='cash' THEN oi.qty*oi.price ELSE 0 END) cash,
                                SUM(CASE WHEN o.payment_method='online' THEN oi.qty*oi.price ELSE 0 END) online
                         $from_ WHERE $W GROUP BY o.user_id, u.name ORDER BY amt DESC");
    $st->execute($P); $byUser = $st->fetchAll();

    // per seller of this stall: how many items he delivered (all deliveries) and the value of those that belong to this stall's own orders
    $st = $pdo->prepare("SELECT sl.name n, COUNT(DISTINCT oi.order_id) c, SUM(d.qty) q,
                                SUM(CASE WHEN o.stall_id = ? THEN d.qty*oi.price ELSE 0 END) amt, SUM(CASE WHEN o.stall_id <> ? THEN d.qty ELSE 0 END) oq
                         $sFrom WHERE $DW GROUP BY d.delivered_by, sl.name ORDER BY amt DESC, q DESC");
    $st->execute(array_merge([$stallId, $stallId], $DP)); $bySeller = $st->fetchAll();

    $orders = $limit > 0 ? fetch_orders($pdo, $oWhere, $oParams, 'o.created_at DESC', $limit) : [];

    // lists for the filter drop-downs
    $ucat = cat_pick_sql('category', $cat, (int)$stallId);
    $st = $pdo->prepare("SELECT id, name FROM users WHERE role = 'user' AND stall_id = ?$ucat ORDER BY name"); $st->execute([$stallId]); $userList = $st->fetchAll();
    $st = $pdo->prepare("SELECT id, name FROM users WHERE role = 'seller' AND stall_id = ?$ucat ORDER BY name"); $st->execute([$stallId]); $sellerList = $st->fetchAll();
    $st = $pdo->prepare("SELECT DISTINCT oi.item_name FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE o.stall_id = ?" . cat_pick_sql('o.category', $cat, (int)$stallId) . " ORDER BY oi.item_name"); $st->execute([$stallId]);
    $itemList = $st->fetchAll(PDO::FETCH_COLUMN); usort($itemList, fn($a, $b) => code_name_cmp((string)$a, (string)$b));
    $userName = ''; foreach ($userList as $r) if ((int)$r['id'] === $userId) $userName = $r['name'];
    $sellerName = ''; foreach ($sellerList as $r) if ((int)$r['id'] === $sellerId) $sellerName = $r['name'];

    return compact('stallId', 'cat', 'date', 'from', 'to', 'pay', 'stat', 'q', 'userId', 'sellerId', 'item', 'userName', 'sellerName', 'userList', 'sellerList', 'itemList',
                   'sum', 'byPay', 'byItem', 'byDay', 'maxDay', 'orders', 'pend', 'byUser', 'bySeller');
}

