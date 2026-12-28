<?php
/* ===== GODOWN RESET (upgrade.sql section 77) =====
 * Items that are NOT carried forward (stall stock starts from 0 every business day) of the ticked categories:
 *  - time 1: the stall admin can add stock to his own stall only until this time,
 *  - time 2: what is left in the stall (unsold; stock that open orders still need stays) goes back to the godown, the stall stock becomes 0,
 *  - a key on the Settings page makes the godown stock of those items 0.
 * Everything is logged in gdr_log; the report shows godown / given / stall added / sold / returned. Stock-only items are not touched (as the daily reset). */
function gdr_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW TABLES LIKE 'gdr_log'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
function gdr_cats(): array { $v = (string)setting_get('gdr_cats', ''); return $v === '' ? [] : array_values(array_filter(explode(',', $v), 'cat_valid')); }
function gdr_t(string $k): string { $v = (string)setting_get($k, ''); return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : ''; }
/** minutes since the business day started (DAY_ROLLOVER_HOUR) for a clock time "HH:MM" */
function gdr_off(string $hm): int { [$h, $m] = array_map('intval', explode(':', $hm)); return (($h - DAY_ROLLOVER_HOUR) * 60 + $m + 1440) % 1440; }
function gdr_now_off(): int { $n = now_ts(); return (((int)date('G', $n) - DAY_ROLLOVER_HOUR) * 60 + (int)date('i', $n) + 1440) % 1440; }
function gdr_active(): bool { return gdr_ready() && carry_ready() && gdr_cats() !== []; }
/** time 1 is over: the stall admin can no longer add stock for the items of this feature */
function gdr_t1_passed(): bool { $t = gdr_t('gdr_t1'); return $t !== '' && gdr_now_off() >= gdr_off($t); }
/** ids of the items this feature works on: ticked categories, not carried forward, normal (sold) items */
function gdr_subject_ids(): array {
    static $c = []; $k = ev() . '|' . implode(',', gdr_cats());
    if (!isset($c[$k])) {
        $cats = gdr_cats(); $c[$k] = [];
        if ($cats && carry_ready()) {
            $in = implode(',', array_map(fn($x) => db()->quote($x), $cats));
            $c[$k] = array_map('intval', array_column(db()->query("SELECT id FROM items WHERE event_id = " . ev() . " AND carry_forward = 0 AND stock_only = 0 AND category IN ($in)")->fetchAll(), 'id'));
        }
    }
    return $c[$k];
}
function gdr_window(string $day): array { $f = strtotime($day) + DAY_ROLLOVER_HOUR * 3600; return [date('Y-m-d H:i:s', $f), date('Y-m-d H:i:s', $f + 86400)]; }
/** [stall][item] => [given, added, sold] of one business day (given = dispatched stock orders + first assign; added = stall admin direct; sold = delivered) */
function gdr_figures(PDO $pdo, string $day): array {
    [$f, $t] = gdr_window($day); $o = [];
    $add = function ($rows, $k) use (&$o) { foreach ($rows as $r) { $o[(int)$r['s']][(int)$r['i']][$k] = ($o[(int)$r['s']][(int)$r['i']][$k] ?? 0) + (int)$r['q']; } };
    $q = $pdo->prepare("SELECT so.stall_id s, soi.item_id i, SUM(soi.qty) q FROM stock_order_items soi JOIN stock_orders so ON so.id = soi.stock_order_id JOIN stalls st ON st.id = so.stall_id
        WHERE st.event_id = ? AND so.status = 'dispatched' AND so.dispatched_at >= ? AND so.dispatched_at < ? GROUP BY so.stall_id, soi.item_id"); $q->execute([ev(), $f, $t]); $add($q->fetchAll(), 'given');
    if (carry_ready()) { $q = $pdo->prepare("SELECT a.stall_id s, a.item_id i, SUM(a.qty) q FROM stock_first_assign a JOIN stalls st ON st.id = a.stall_id WHERE st.event_id = ? AND a.assign_date = ? GROUP BY a.stall_id, a.item_id"); $q->execute([ev(), $day]); $add($q->fetchAll(), 'given'); }
    if (dst_ready()) { $q = $pdo->prepare("SELECT d.stall_id s, d.item_id i, SUM(d.qty) q FROM stall_direct_stock d JOIN stalls st ON st.id = d.stall_id WHERE st.event_id = ? AND d.created_at >= ? AND d.created_at < ? GROUP BY d.stall_id, d.item_id"); $q->execute([ev(), $f, $t]); $add($q->fetchAll(), 'added'); }
    $q = $pdo->prepare("SELECT o.stall_id s, oi.item_id i, SUM(d.qty) q FROM deliveries d JOIN order_items oi ON oi.id = d.order_item_id JOIN orders o ON o.id = oi.order_id JOIN stalls st ON st.id = o.stall_id
        WHERE st.event_id = ? AND d.delivered_at >= ? AND d.delivered_at < ? AND oi.item_id IS NOT NULL GROUP BY o.stall_id, oi.item_id"); $q->execute([ev(), $f, $t]); $add($q->fetchAll(), 'sold');
    return $o;
}
/** the return: leftover stall stock of the items -> godown (once per business day). $force = ignore time 2 (used by the daily reset for the day that just ended) */
function gdr_run(string $day, bool $force = false): int {
    try {
        if (!gdr_active()) return 0;
        if (!$force) { $t2 = gdr_t('gdr_t2'); if ($t2 === '' || gdr_now_off() < gdr_off($t2)) return 0; }
        $ids = gdr_subject_ids(); if (!$ids) return 0;
        $pdo = db(); $eid = ev();
        $pdo->prepare("INSERT IGNORE INTO event_settings (event_id, k, v) VALUES (?, 'gdr_done', '')")->execute([$eid]);
        $claim = $pdo->prepare("UPDATE event_settings SET v = ? WHERE event_id = ? AND k = 'gdr_done' AND v <> ?"); $claim->execute([$day, $eid, $day]);
        if ($claim->rowCount() !== 1) return 0;   // already done for this day (only one request does it)
        $in = implode(',', $ids);
        $res = [];
        foreach ($pdo->query("SELECT o.stall_id s, oi.item_id i, SUM(oi.qty - oi.delivered_qty) q FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE oi.is_open = 1 AND o.created_at >= '" . gdr_window($day)[0] . "' AND oi.item_id IN ($in) GROUP BY o.stall_id, oi.item_id")->fetchAll() as $r) $res[(int)$r['s']][(int)$r['i']] = (int)$r['q'];   // stock the open (not yet delivered) orders of this day still need stays in the stall (older coupons hold nothing)
        $fig = gdr_figures($pdo, $day); $n = 0;
        $rows = $pdo->query("SELECT si.stall_id, si.item_id, si.stock, i.name FROM stall_items si JOIN items i ON i.id = si.item_id WHERE si.item_id IN ($in) AND si.stock > 0")->fetchAll();
        $take = $pdo->prepare('UPDATE stall_items SET stock = stock - ? WHERE stall_id = ? AND item_id = ? AND stock >= ?');
        $give = $pdo->prepare('UPDATE items SET warehouse_stock = warehouse_stock + ? WHERE id = ?');
        $log = $pdo->prepare("INSERT INTO gdr_log (event_id, day, kind, stall_id, item_id, item_name, qty, given, added, sold, own) VALUES (?, ?, 'return', ?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($rows as $r) {
            $s = (int)$r['stall_id']; $i = (int)$r['item_id']; $avail = (int)$r['stock'] - ($res[$s][$i] ?? 0); if ($avail < 1) continue;   // open orders keep their stock
            $f = $fig[$s][$i] ?? []; $own = max(0, (int)($f['added'] ?? 0) - (int)($f['sold'] ?? 0));   // what the stall admin added himself is sold first: what is left of it is HIS, it does not go to the godown
            $ret = max(0, min($avail, (int)$r['stock'] - $own)); $lost = $avail - $ret;   // $lost = his own stock that becomes 0 without going to the godown
            $pdo->beginTransaction();
            try {
                $take->execute([$avail, $s, $i, $avail]);
                if ($take->rowCount() === 1) { if ($ret > 0) { $give->execute([$ret, $i]); wh_log($pdo, $i, $ret, 'in'); } $log->execute([$eid, $day, $s, $i, $r['name'], $ret, (int)($f['given'] ?? 0), (int)($f['added'] ?? 0), (int)($f['sold'] ?? 0), $lost]); $n++; }
                $pdo->commit();
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS gdr row] ' . $e->getMessage()); }
        }
        return $n;
    } catch (Throwable $e) { error_log('[OMS gdr] ' . $e->getMessage()); return 0; }
}
/** time 3: godown stock of the items of the ticked categories becomes 0 (what was there is logged); once per business day. $force = used by the daily reset for the day that just ended */
function gdr_zero_run(string $day, bool $force = false): int {
    try {
        if (!gdr_active()) return 0;
        if (!$force) { $t3 = gdr_t('gdr_t3'); if ($t3 === '' || gdr_now_off() < gdr_off($t3)) return 0; }
        $pdo = db(); $eid = ev();
        $pdo->prepare("INSERT IGNORE INTO event_settings (event_id, k, v) VALUES (?, 'gdr_zero_done', '')")->execute([$eid]);
        $claim = $pdo->prepare("UPDATE event_settings SET v = ? WHERE event_id = ? AND k = 'gdr_zero_done' AND v <> ?"); $claim->execute([$day, $eid, $day]);
        if ($claim->rowCount() !== 1) return 0;
        return gdr_zero(0, $day);
    } catch (Throwable $e) { error_log('[OMS gdr zero run] ' . $e->getMessage()); return 0; }
}
function gdr_zero(int $userId, ?string $day = null): int {
    if (!gdr_active()) return 0;
    $ids = gdr_subject_ids(); if (!$ids) return 0; $pdo = db(); $n = 0; $day = $day ?? business_date();
    $rows = $pdo->query("SELECT id, name, warehouse_stock FROM items WHERE id IN (" . implode(',', $ids) . ") AND warehouse_stock <> 0")->fetchAll();
    $log = $pdo->prepare("INSERT INTO gdr_log (event_id, day, kind, item_id, item_name, qty, by_user) VALUES (?, ?, 'zero', ?, ?, ?, ?)");
    foreach ($rows as $r) {
        $pdo->beginTransaction();
        try { $pdo->prepare('UPDATE items SET warehouse_stock = 0 WHERE id = ?')->execute([(int)$r['id']]); wh_log($pdo, (int)$r['id'], (int)$r['warehouse_stock'], 'out'); $log->execute([ev(), $day, (int)$r['id'], $r['name'], (int)$r['warehouse_stock'], $userId > 0 ? $userId : null]); $pdo->commit(); $n++; }
        catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS gdr zero] ' . $e->getMessage()); }
    }
    return $n;
}
