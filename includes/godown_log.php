<?php
/** Godown stock history (upgrade.sql section 107): one row for every change of items.warehouse_stock, for the Godown Admin's Reports page (opening + inward - outward = closing).
 *  kind 'in' = stock added or returned (a minus = a typed correction), 'out' = stock sent (a minus = given back), 'start' = the moment the counting began (item 0).
 *  Every place that changes warehouse_stock must call wh_log() in the same transaction. A change that is not written here never makes the closing stock wrong: it falls into the opening. */

function wh_log_ready(): bool { static $r = null; if ($r === null) { try { $r = schema_has("SHOW TABLES LIKE 'godown_log'"); } catch (Throwable $e) { $r = false; } } return $r; }
/** $qty = packets, plus as well as minus; see 'kind' above */
function wh_log(PDO $pdo, int $item, int $qty, string $kind): void {
    if ($qty === 0 || !wh_log_ready()) return;
    $pdo->prepare('INSERT INTO godown_log (event_id, item_id, qty, kind) VALUES (?,?,?,?)')->execute([ev(), $item, $qty, $kind]);
}
/** rows of the period in barcode sequence. The closing is counted back from the real godown stock of now, so it always agrees with the Godown stock page */
function wh_report(PDO $pdo, string $from, string $to): array {
    $a = day_window($from)[0]; $b = day_window($to)[1]; $mv = [];
    $q = $pdo->prepare("SELECT item_id, SUM(IF(created_at >= ?, IF(kind = 'out', -qty, qty), 0)) later, SUM(IF(created_at < ? AND kind = 'in', qty, 0)) i, SUM(IF(created_at < ? AND kind = 'out', qty, 0)) o FROM godown_log WHERE event_id = ? AND created_at >= ? AND kind <> 'start' GROUP BY item_id");
    $q->execute([$b, $b, $b, ev(), $a]); foreach ($q->fetchAll() as $r) $mv[(int)$r['item_id']] = [(int)$r['later'], (int)$r['i'], (int)$r['o']];
    $q = $pdo->prepare('SELECT i.id, i.name, ' . item_code_sel() . 'i.warehouse_stock, i.is_active FROM items i WHERE i.event_id = ? ORDER BY ' . code_order_sql()); $q->execute([ev()]); $out = [];
    foreach ($q->fetchAll() as $r) {
        [$later, $in, $o] = $mv[(int)$r['id']] ?? [0, 0, 0]; $close = (int)$r['warehouse_stock'] - $later; $open = $close - $in + $o;
        if ($o < 0) { $in -= $o; $o = 0; } if ($in < 0) { $o -= $in; $in = 0; }   // more given back than sent = inward; more taken off than added = outward
        if (!(int)$r['is_active'] && !$open && !$in && !$o && !$close) continue;
        $out[] = $r + ['open' => $open, 'in' => $in, 'out' => $o, 'close' => $close];
    }
    return $out;
}
/** first business day of the history of this event, null = not known */
function wh_log_from(PDO $pdo): ?string { $q = $pdo->prepare('SELECT MIN(created_at) FROM godown_log WHERE event_id = ?'); $q->execute([ev()]); $d = $q->fetchColumn(); return $d ? business_date(strtotime($d)) : null; }
