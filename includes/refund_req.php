<?php
/** Refund REQUESTS: the Coupon Cashier no longer refunds by himself. He sends a request; the Stall Admin of that stall accepts it
 *  (the real refund is given at that moment, with the cashier's name, exactly as if he had done it) or rejects it. Everybody who is allowed to decide gets a phone/browser notification. */
require_once __DIR__ . '/cash.php';
require_once __DIR__ . '/refund.php';
require_once __DIR__ . '/push.php';
function rfq_ready(): bool {
    static $r = null;
    if ($r === null) { try { db()->query('SELECT 1 FROM refund_requests LIMIT 1'); db()->query('SELECT 1 FROM refund_request_items LIMIT 1'); $r = true; } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** Creates a request from the cashier's chosen quantities (order_item_id => packets). Returns the request id. Throws RuntimeException with a user message. */
function rfq_create(PDO $pdo, array $me, string $code, array $qtys, bool $stockBack): int {
    $o = refund_find_order($pdo, (int)$me['id'], $code);
    if (!$o) throw new RuntimeException(t('rf.err_order'));
    if (!user_refund_ok((int)$me['id']) || $o['payment_method'] !== 'cash') throw new RuntimeException(t('rf.err_online'));
    if (!refund_order_open($o)) throw new RuntimeException(t('rf.err_old'));
    $grp = refund_group_orders($pdo, $o); $gids = array_map(fn($x) => (int)$x['id'], $grp);   // a combined order: one request for all its parts
    foreach ($grp as $go) if (!refund_order_open($go)) throw new RuntimeException(t('rf.err_old'));
    $st = $pdo->prepare('SELECT 1 FROM refund_requests WHERE order_id IN (' . implode(',', $gids) . ') AND status = \'pending\' LIMIT 1'); $st->execute();
    if ($st->fetchColumn()) throw new RuntimeException(t('rq.err_pending'));
    $o = $grp[0];   // the first part: its code is the one the customer holds
    $lines = array_column(refund_group_lines($pdo, $grp), null, 'id');
    $do = []; $tq = 0; $ta = 0.0;
    foreach ($qtys as $id => $q) {
        $id = (int)$id; $q = (int)$q; if ($q < 1) continue;
        if (!isset($lines[$id])) throw new RuntimeException(t('rf.err_order'));
        if ($q > (int)$lines[$id]['qty']) throw new RuntimeException(t('rf.err_qty', ['name' => $lines[$id]['item_name'], 'n' => (int)$lines[$id]['qty']]));
        $do[$id] = $q; $tq += $q; $ta += round($q * (float)$lines[$id]['price'], 2);
    }
    if (!$do) throw new RuntimeException(t('rf.err_none'));
    refund_check_locked($lines, $do, refund_locked($pdo, array_keys($lines)));   // what Serving has delivered is final
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO refund_requests (stall_id, order_id, order_code, user_id, total_qty, total_amount, stock_back) VALUES (?,?,?,?,?,?,?)')
            ->execute([(int)$o['stall_id'], (int)$o['id'], $o['order_code'], (int)$me['id'], $tq, number_format($ta, 2, '.', ''), $stockBack ? 1 : 0]);
        $rid = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare('INSERT INTO refund_request_items (request_id, order_item_id, item_name, qty, unit_price, amount) VALUES (?,?,?,?,?,?)');
        foreach ($do as $id => $q) $ins->execute([$rid, $id, $lines[$id]['item_name'], $q, $lines[$id]['price'], number_format($q * (float)$lines[$id]['price'], 2, '.', '')]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    // notify the stall admins of this stall
    push_to_users_later(rfq_recipients($pdo, (int)$o['stall_id'], rfq_req_cats($pdo, ['order_id' => (int)$o['id']])), [
        'title' => t('rq.push_title'), 'body' => t('rq.push_body', ['code' => $o['order_code'], 'amt' => money($ta), 'n' => $tq]),
        'url' => url('stall/refund_requests.php'), 'tag' => 'rfq-' . $rid, 'icon' => url('assets/logo.png')]);
    return $rid;
}
/** Categories a request is about: the category of the order - for a combined order the categories of ALL its parts */
function rfq_req_cats(PDO $pdo, array $r): array {
    try {
        $st = $pdo->prepare('SELECT DISTINCT o.category FROM orders o WHERE o.id = ?' . (ogrp_ready() ? ' OR (o.group_id IS NOT NULL AND o.group_id = (SELECT g.group_id FROM orders g WHERE g.id = ?))' : ''));
        $st->execute(ogrp_ready() ? [(int)$r['order_id'], (int)$r['order_id']] : [(int)$r['order_id']]);
        return array_values(array_filter($st->fetchAll(PDO::FETCH_COLUMN), 'strlen'));
    } catch (Throwable $e) { return []; }
}
/** Stall admins who get a request of these categories: the admins limited to categories that cover ALL of them (a combined order goes to the admin of the combination);
 *  if there is none, the admins without a category limit; then those who cover some; then every admin of the stall (a request never gets stuck). */
function rfq_recipients(PDO $pdo, int $stallId, array $cats): array {
    $st = $pdo->prepare("SELECT id" . (admincats_ready() ? ', admin_cats' : ', NULL AS admin_cats') . " FROM users WHERE is_active = 1 AND role = 'stall_admin' AND stall_id = ?"); $st->execute([$stallId]);
    $all = []; $lim = []; $free = []; $some = [];
    foreach ($st->fetchAll() as $a) {
        $id = (int)$a['id']; $all[] = $id;
        if ($a['admin_cats'] === null || !$cats) { $free[] = $id; continue; }
        $n = count(array_intersect($cats, array_filter(explode(',', (string)$a['admin_cats']), 'strlen')));
        if ($n === count($cats)) $lim[] = $id; elseif ($n > 0) $some[] = $id;
    }
    return $lim ?: ($free ?: ($some ?: $all));   // admins limited to these categories first; then admins without a limit
}
/** Does this stall admin get this request? */
function rfq_mine(PDO $pdo, array $me, array $r): bool {
    if (!empty($r['decided_by']) && (int)$r['decided_by'] === (int)$me['id']) return true;   // what he decided himself stays in his list
    return in_array((int)$me['id'], rfq_recipients($pdo, (int)$r['stall_id'], rfq_req_cats($pdo, $r)), true);
}
/** Requests the stall admin may see: only those of his own stall */
function rfq_scope_sql(array $me): array {
    return ['r.stall_id = ?', [(int)$me['stall_id']]];   // a stall admin decides only the requests of his own stall
}
function rfq_pending_count(array $me): int {
    if (!rfq_ready()) return 0;
    [$w, $p] = rfq_scope_sql($me);
    $st = db()->prepare("SELECT r.id, r.stall_id, r.order_id FROM refund_requests r WHERE r.status = 'pending' AND $w"); $st->execute($p);
    $n = 0; foreach ($st->fetchAll() as $r) if (rfq_mine(db(), $me, $r)) $n++;   // only the requests of his categories
    return $n;
}
function rfq_list(PDO $pdo, array $me, bool $pending, int $limit = 60): array {
    [$w, $p] = rfq_scope_sql($me); $H = (int)DAY_ROLLOVER_HOUR;
    $day = $pending ? '' : " AND r.created_at >= DATE_ADD('" . business_date() . "', INTERVAL $H HOUR)";
    $st = $pdo->prepare("SELECT r.*, u.username, u.name AS user_name, s.name AS stall_name FROM refund_requests r JOIN users u ON u.id = r.user_id JOIN stalls s ON s.id = r.stall_id
                         WHERE r.status " . ($pending ? "= 'pending'" : "<> 'pending'") . " AND $w$day ORDER BY r.id DESC LIMIT " . (int)$limit);
    $st->execute($p); $rows = array_values(array_filter($st->fetchAll(), fn($r) => rfq_mine($pdo, $me, $r)));   // only the requests of his categories (a combined order goes to the admin of the combination)
    foreach ($rows as &$r) { $i = $pdo->prepare('SELECT x.*, oi.item_id FROM refund_request_items x LEFT JOIN order_items oi ON oi.id = x.order_item_id WHERE x.request_id = ? ORDER BY x.id'); $i->execute([(int)$r['id']]); $r['items'] = by_code($i->fetchAll()); }
    return $rows;
}
/** Accept (real refund) or reject. Returns a message for the decider. Throws RuntimeException. */
function rfq_decide(PDO $pdo, array $me, int $rid, bool $accept): string {
    [$w, $p] = rfq_scope_sql($me);
    $st = $pdo->prepare("SELECT r.* FROM refund_requests r WHERE r.id = ? AND $w"); $st->execute(array_merge([$rid], $p)); $r = $st->fetch();
    if (!$r || !rfq_mine($pdo, $me, $r)) throw new RuntimeException(t('rq.err_gone'));
    // claim it first (one decision only, even if two admins press at the same time)
    $c = $pdo->prepare("UPDATE refund_requests SET status = ?, decided_by = ?, decided_at = NOW() WHERE id = ? AND status = 'pending'");
    $c->execute([$accept ? 'accepted' : 'rejected', (int)$me['id'], $rid]);
    if ($c->rowCount() !== 1) throw new RuntimeException(t('rq.err_done'));
    if (!$accept) return t('rq.rejected_ok', ['code' => $r['order_code']]);
    try {
        $its = $pdo->prepare('SELECT order_item_id, qty FROM refund_request_items WHERE request_id = ?'); $its->execute([$rid]);
        $q = []; foreach ($its->fetchAll() as $x) $q[(int)$x['order_item_id']] = (int)$x['qty'];
        $res = do_refund($pdo, ['id' => (int)$r['user_id']], $r['order_code'], $q, (bool)$r['stock_back']);   // the refund is booked on the cashier, as if he had given it
        return t('rq.accepted_ok', ['amt' => money($res['total']), 'n' => $res['packets'], 'code' => $res['order']]);
    } catch (Throwable $e) {
        $pdo->prepare("UPDATE refund_requests SET status = 'pending', decided_by = NULL, decided_at = NULL WHERE id = ?")->execute([$rid]);   // refund could not be given: the request stays open
        throw ($e instanceof RuntimeException) ? $e : new RuntimeException(t('api.server'));
    }
}
