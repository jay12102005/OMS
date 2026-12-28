<?php
require_once __DIR__ . '/event_backup.php';
/** Deleting a whole event (owner of the main panel only): password twice -> backup (Excel + PDF) and an 8 character code by e-mail -> code -> delete. */
const MAIN_DEFAULT_EMAIL = 'bhaktigu@in.smvs.org';
function main_email_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM main_admins LIKE 'email'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
function main_email(int $mainId): string {
    if (main_email_ready()) { $q = db()->prepare('SELECT email FROM main_admins WHERE id = ?'); $q->execute([$mainId]); $e = (string)$q->fetchColumn(); if (filter_var($e, FILTER_VALIDATE_EMAIL)) return $e; }
    return MAIN_DEFAULT_EMAIL;
}
function mask_email(string $e): string { [$u, $d] = explode('@', $e, 2) + ['', '']; return substr($u, 0, 2) . str_repeat('*', max(1, strlen($u) - 2)) . '@' . $d; }
/** is $pw the login password of this main login (same rule as the login page) */
function main_pw_ok(int $mainId, string $pw): bool {
    $q = db()->prepare('SELECT password FROM main_admins WHERE id = ?'); $q->execute([$mainId]); $h = (string)$q->fetchColumn();
    return $h !== '' && (password_verify($pw, $h) || password_verify(strtoupper($pw), $h));
}
/** 8 characters: lower case, UPPER case and digits mixed (at least one of each) */
function evdel_code(): string {
    $set = ['abcdefghijkmnpqrstuvwxyz', 'ABCDEFGHJKLMNPQRSTUVWXYZ', '23456789'];   // (look-alike characters left out: l I O 0 1)
    $all = implode('', $set); $c = [];
    foreach ($set as $s) $c[] = $s[random_int(0, strlen($s) - 1)];
    while (count($c) < 8) $c[] = $all[random_int(0, strlen($all) - 1)];
    for ($i = 7; $i > 0; $i--) { $j = random_int(0, $i); [$c[$i], $c[$j]] = [$c[$j], $c[$i]]; }
    return implode('', $c);
}
/** Everything of one event, in an order that respects the foreign keys. Returns the number of rows removed per table. */
function evdel_purge(int $eid): array {
    $tw = []; if (function_exists('section_ready') && section_ready()) { $q = db()->prepare('SELECT id FROM events WHERE parent_id = ?'); $q->execute([$eid]); $tw = $q->fetchAll(PDO::FETCH_COLUMN); }
    $n = []; foreach ($tw as $t) foreach (evdel_purge_one((int)$t) as $k => $v) $n[$k] = ($n[$k] ?? 0) + $v;   // the Book twin goes with its event
    foreach (evdel_purge_one($eid) as $k => $v) $n[$k] = ($n[$k] ?? 0) + $v;
    return $n;
}
function evdel_purge_one(int $eid): array {
    $pdo = db(); $n = [];
    $S = 'SELECT id FROM stalls WHERE event_id = ?';
    $photos = [];   // Bhet photos of this event (files are removed after the rows)
    if (evb_table_exists('bhet_records')) { $pq = $pdo->prepare("SELECT photo FROM bhet_records WHERE stall_id IN ($S)"); $pq->execute([$eid]); $photos = $pq->fetchAll(PDO::FETCH_COLUMN); }
    if (evb_table_exists('godown_bhet_records')) { $pq = $pdo->prepare('SELECT photo FROM godown_bhet_records WHERE event_id = ?'); $pq->execute([$eid]); $photos = array_merge($photos, $pq->fetchAll(PDO::FETCH_COLUMN)); }
    $steps = [
        ['dine_lines',        "DELETE x FROM dine_lines x JOIN dine_bills b ON b.id = x.bill_id WHERE b.stall_id IN ($S)"],
        ['dine_rounds',       "DELETE FROM dine_rounds WHERE stall_id IN ($S)"],
        ['dine_bills',        "DELETE FROM dine_bills WHERE stall_id IN ($S)"],
        ['dine_tables',       "DELETE FROM dine_tables WHERE stall_id IN ($S)"],
        ['order_gives',       "DELETE x FROM order_gives x JOIN orders o ON o.id = x.order_id WHERE o.stall_id IN ($S)"],
        ['order_coupons',     "DELETE x FROM order_coupons x JOIN orders o ON o.id = x.order_id WHERE o.stall_id IN ($S)"],
        ['stock_item_use',    "DELETE x FROM stock_item_use x JOIN order_items oi ON oi.id = x.order_item_id JOIN orders o ON o.id = oi.order_id WHERE o.stall_id IN ($S)"],
        ['stock_order_for',   "DELETE x FROM stock_order_for x JOIN stock_order_items i ON i.id = x.stock_order_item_id JOIN stock_orders o ON o.id = i.stock_order_id WHERE o.stall_id IN ($S)"],
        ['stock_assign_for',  "DELETE x FROM stock_assign_for x JOIN stock_first_assign a ON a.id = x.assign_id WHERE a.stall_id IN ($S)"],
        ['stall_stock_for',   "DELETE FROM stall_stock_for WHERE stall_id IN ($S) OR stock_item_id IN (SELECT id FROM items WHERE event_id = ?) OR item_id IN (SELECT id FROM items WHERE event_id = ?)"],
        ['stock_item_links',  "DELETE FROM stock_item_links WHERE stock_item_id IN (SELECT id FROM items WHERE event_id = ?) OR item_id IN (SELECT id FROM items WHERE event_id = ?)"],
        ['damage_return_items', "DELETE x FROM damage_return_items x JOIN damage_returns r ON r.id = x.return_id WHERE r.stall_id IN ($S)"],
        ['damage_returns',    "DELETE FROM damage_returns WHERE stall_id IN ($S)"],
        ['fund_claims',       "DELETE FROM fund_claims WHERE event_id = ?"],
        ['menu_combo_items',  "DELETE x FROM menu_combo_items x JOIN menu_combos c ON c.id = x.combo_id JOIN menus m ON m.id = c.menu_id WHERE m.event_id = ?"],
        ['menu_combos',       "DELETE c FROM menu_combos c JOIN menus m ON m.id = c.menu_id WHERE m.event_id = ?"],
        ['godown_sale_items', "DELETE x FROM godown_sale_items x JOIN godown_sales g ON g.id = x.sale_id WHERE g.event_id = ?"],
        ['godown_sales', "DELETE FROM godown_sales WHERE event_id = ?"],
        ['godown_bhet_items', "DELETE x FROM godown_bhet_items x JOIN godown_bhet_records r ON r.id = x.bhet_id WHERE r.event_id = ?"],
        ['godown_bhet_records', "DELETE FROM godown_bhet_records WHERE event_id = ?"],
        ['bhet_items',        "DELETE x FROM bhet_items x JOIN bhet_records r ON r.id = x.bhet_id WHERE r.stall_id IN ($S)"],
        ['audit_items',       "DELETE FROM audit_items WHERE audit_id IN (SELECT id FROM audits WHERE stall_id IN ($S))"],
        ['audits',            "DELETE FROM audits WHERE stall_id IN ($S)"],
        ['tech_stalls',       "DELETE FROM tech_stalls WHERE stall_id IN ($S)"],
        ['chat_alarm_acks',   "DELETE FROM chat_alarm_acks WHERE alarm_id IN (SELECT id FROM chat_alarms WHERE stall_id IN ($S))"],
        ['chat_alarms',       "DELETE FROM chat_alarms WHERE stall_id IN ($S)"],
        ['chat_reads',        "DELETE FROM chat_reads WHERE stall_id IN ($S)"],
        ['chat_messages',     "DELETE FROM chat_messages WHERE stall_id IN ($S)"],
        ['auditor_stalls',    "DELETE FROM auditor_stalls WHERE stall_id IN ($S)"],
        ['bhet_records',      "DELETE FROM bhet_records WHERE stall_id IN ($S)"],
        ['deliveries',        "DELETE d FROM deliveries d JOIN order_items oi ON oi.id = d.order_item_id JOIN orders o ON o.id = oi.order_id WHERE o.stall_id IN ($S)"],
        ['refund_request_items', "DELETE x FROM refund_request_items x JOIN refund_requests r ON r.id = x.request_id WHERE r.stall_id IN ($S)"],
        ['refund_requests',   "DELETE FROM refund_requests WHERE stall_id IN ($S)"],
        ['push_subscriptions',"DELETE p FROM push_subscriptions p JOIN users u ON u.id = p.user_id WHERE u.event_id = ?"],
        ['refunds',           "DELETE FROM refunds WHERE stall_id IN ($S)"],
        ['order_items',       "DELETE oi FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE o.stall_id IN ($S)"],
        ['orders',            "DELETE FROM orders WHERE stall_id IN ($S)"],
        ['stock_return_items',"DELETE x FROM stock_return_items x JOIN stock_returns r ON r.id = x.return_id WHERE r.stall_id IN ($S)"],
        ['stock_returns',     "DELETE FROM stock_returns WHERE stall_id IN ($S)"],
        ['stock_order_items', "DELETE x FROM stock_order_items x JOIN stock_orders o ON o.id = x.stock_order_id WHERE o.stall_id IN ($S)"],
        ['stock_orders',      "DELETE FROM stock_orders WHERE stall_id IN ($S)"],
        ['stock_first_assign',"DELETE FROM stock_first_assign WHERE stall_id IN ($S)"],
        ['fund_returns',      "DELETE FROM fund_returns WHERE stall_id IN ($S)"],
        ['fund_gives',        "DELETE FROM fund_gives WHERE stall_id IN ($S)"],
        ['user_collections',  "DELETE FROM user_collections WHERE stall_id IN ($S)"],
        ['direct_edit_requests', "DELETE FROM direct_edit_requests WHERE stall_id IN ($S)"],
        ['direct_collections',"DELETE FROM direct_collections WHERE stall_id IN ($S)"],
        ['online_collections',"DELETE FROM online_collections WHERE stall_id IN ($S)"],
        ['collection_unlocks',"DELETE FROM collection_unlocks WHERE stall_id IN ($S)"],
        ['cash_day_edits',    "DELETE FROM cash_day_edits WHERE stall_id IN ($S)"],
        ['cash_entries',      "DELETE FROM cash_entries WHERE stall_id IN ($S)"],
        ['cash_days',         "DELETE FROM cash_days WHERE stall_id IN ($S)"],
        ['stall_categories',  "DELETE FROM stall_categories WHERE stall_id IN ($S)"],
        ['menu_item_sellers', "DELETE x FROM menu_item_sellers x JOIN menus m ON m.id = x.menu_id WHERE m.event_id = ?"],
        ['menu_items',        "DELETE x FROM menu_items x JOIN menus m ON m.id = x.menu_id WHERE m.event_id = ?"],
        ['menus',             "DELETE FROM menus WHERE event_id = ?"],
        ['stall_items',       "DELETE x FROM stall_items x JOIN items i ON i.id = x.item_id WHERE i.event_id = ? OR i.stall_id IN ($S)"],
        ['item_sellers',      "DELETE x FROM item_sellers x JOIN items i ON i.id = x.item_id WHERE i.event_id = ? OR i.stall_id IN ($S)"],
        ['mfg_packs',         "DELETE x FROM mfg_packs x JOIN mfg_orders o ON o.id = x.order_id WHERE o.event_id = ?"],
        ['mfg_needs',         "DELETE x FROM mfg_needs x JOIN mfg_orders o ON o.id = x.order_id WHERE o.event_id = ?"],
        ['mfg_order_items',   "DELETE x FROM mfg_order_items x JOIN mfg_orders o ON o.id = x.order_id WHERE o.event_id = ?"],
        ['mfg_orders',        "DELETE FROM mfg_orders WHERE event_id = ?"],
        ['mfg_dispatch_orders', "DELETE x FROM mfg_dispatch_orders x JOIN mfg_dispatches d ON d.id = x.dispatch_id WHERE d.event_id = ?"],
        ['mfg_dispatch_items', "DELETE x FROM mfg_dispatch_items x JOIN mfg_dispatches d ON d.id = x.dispatch_id WHERE d.event_id = ?"],
        ['mfg_internal_log',  "DELETE FROM mfg_internal_log WHERE event_id = ?"],
        ['mfg_internal',      "DELETE FROM mfg_internal WHERE event_id = ?"],
        ['raw_entry_items', "DELETE x FROM raw_entry_items x JOIN raw_entries g ON g.id = x.entry_id WHERE g.event_id = ?"],
        ['raw_entries', "DELETE FROM raw_entries WHERE event_id = ?"],
        ['mfg_stock_log',     "DELETE FROM mfg_stock_log WHERE event_id = ?"],
        ['mfg_dispatches',    "DELETE FROM mfg_dispatches WHERE event_id = ?"],
        ['recipe_items',      "DELETE x FROM recipe_items x JOIN recipes r ON r.id = x.recipe_id WHERE r.event_id = ?"],
        ['recipes',           "DELETE FROM recipes WHERE event_id = ?"],
        ['bom_items',         "DELETE FROM bom_items WHERE event_id = ?"],
        ['item_prices',       "DELETE x FROM item_prices x JOIN items i ON i.id = x.item_id WHERE i.event_id = ? OR i.stall_id IN ($S)"],
        ['godown_log',        "DELETE FROM godown_log WHERE event_id = ?"],
        ['item_multi_prices', "DELETE x FROM item_multi_prices x JOIN items i ON i.id = x.item_id WHERE i.event_id = ? OR i.stall_id IN ($S)"],
        ['items',             "DELETE FROM items WHERE event_id = ? OR stall_id IN ($S)"],
        ['users',             "DELETE FROM users WHERE event_id = ? OR stall_id IN ($S)"],
        ['stalls',            "DELETE FROM stalls WHERE event_id = ?"],
        ['countries',         "DELETE FROM countries WHERE event_id = ?"],
        ['categories',        "DELETE FROM categories WHERE event_id = ?"],
        ['event_rounds',      "DELETE FROM event_rounds WHERE event_id = ?"],
        ['free_coupons',      "DELETE FROM free_coupons WHERE event_id = ?"],
        ['event_settings',    "DELETE FROM event_settings WHERE event_id = ?"],
        ['app_meta',          "DELETE FROM app_meta WHERE k = ?"],   // the password reset marker of the event
        ['events',            "DELETE FROM events WHERE id = ?"],
    ];
    $pdo->beginTransaction();
    try {
        foreach ($steps as [$tbl, $sql]) {
            if (!evb_table_exists($tbl)) continue;
            $st = $pdo->prepare($sql); $st->execute($tbl === 'app_meta' ? ['pw_reset_slot_' . $eid] : array_fill(0, substr_count($sql, '?'), $eid));   // (app_meta.k can be latin1 on some hosting: the key is built here, not with CONCAT in SQL, to avoid a collation clash) $n[$tbl] = $st->rowCount();
        }
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    foreach ($photos as $ph) if (preg_match('/^[a-f0-9]{24}\.jpg$/', (string)$ph)) @unlink(__DIR__ . '/../uploads/bhet/' . $ph);
    @unlink(__DIR__ . '/../uploads/splash/event_' . (int)$eid . '.png');   // the event's splash picture goes with it
    return $n;
}
