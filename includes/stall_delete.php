<?php
require_once __DIR__ . '/usermgmt.php';
/** Deleting one stall (Stalls page, super admin). Only a stall that was never used: no order, money, stock movement or other record of it. Its people, menu, categories and empty stock rows go with it.
 *  A stall with records is never deleted (the old reports need it): it can only be switched OFF. */
const STALL_RECORD_TABLES = ['orders', 'refunds', 'refund_requests', 'dine_bills', 'dine_rounds', 'user_collections', 'direct_collections', 'online_collections', 'cash_entries', 'cash_days', 'stock_orders', 'stock_returns', 'stock_first_assign',
    'stall_direct_stock', 'damage_returns', 'bhet_records', 'fund_gives', 'fund_returns', 'gdr_log', 'audits', 'items'];
function stall_tbl(string $t): bool { return schema_has("SHOW TABLES LIKE '$t'"); }
/** the table is there and has this column (a database where one update is missing must not stop the delete) */
function stall_tbl_col(string $t, string $c): bool { return stall_tbl($t) && schema_has("SHOW COLUMNS FROM $t LIKE '$c'"); }
function stall_has_records(PDO $pdo, int $sid): bool {
    foreach (STALL_RECORD_TABLES as $t) if (stall_tbl_col($t, 'stall_id')) { $q = $pdo->prepare("SELECT 1 FROM $t WHERE stall_id = ? LIMIT 1"); $q->execute([$sid]); if ($q->fetchColumn()) return true; }
    $q = $pdo->prepare('SELECT 1 FROM stall_items WHERE stall_id = ? AND stock <> 0 LIMIT 1'); $q->execute([$sid]); return (bool)$q->fetchColumn();   // goods are still in the stall
}
/** Returns [done, message] */
function stall_delete(PDO $pdo, int $sid, int $try = 1): array {
    $step = 'start';   // what it is doing now, for the error message
    try {
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');   // new MariaDB servers stop a transaction (error 1020) when another login changed a row meanwhile
        $pdo->beginTransaction();
        $q = $pdo->prepare('SELECT name FROM stalls WHERE id = ? AND event_id = ? FOR UPDATE'); $q->execute([$sid, ev()]); $name = $q->fetchColumn();   // locked: no new order can come in between
        if ($name === false) { $pdo->rollBack(); return [false, t('err.access_denied')]; }
        if (stall_has_records($pdo, $sid)) { $pdo->rollBack(); return [false, t('stall.err_has_data', ['stall' => $name])]; }
        $q = $pdo->prepare('SELECT id, name FROM users WHERE stall_id = ?'); $q->execute([$sid]); $people = $q->fetchAll();
        foreach ($people as $u) if (user_has_records($pdo, (int)$u['id'])) { $pdo->rollBack(); return [false, t('stall.err_user_data', ['stall' => $name, 'name' => $u['name']])]; }
        $run = function (string $tbl, string $sql) use ($pdo, $sid, &$step): void { $step = $tbl; if (stall_tbl($tbl)) $pdo->prepare($sql)->execute([$sid]); };
        foreach (['menu_item_sellers' => 'seller_id', 'item_sellers' => 'seller_id', 'push_subscriptions' => 'user_id', 'chat_reads' => 'user_id', 'chat_alarm_acks' => 'user_id', 'user_extra_cats' => 'user_id'] as $tb => $c) if (stall_tbl_col($tb, $c)) $run($tb, "DELETE FROM $tb WHERE $c IN (SELECT id FROM users WHERE stall_id = ?)");
        if (schema_has("SHOW COLUMNS FROM menus LIKE 'stall_id'")) {   // the stall's own menu
            $run('menu_combo_items', 'DELETE x FROM menu_combo_items x JOIN menu_combos c ON c.id = x.combo_id JOIN menus m ON m.id = c.menu_id WHERE m.stall_id = ?');
            foreach (['menu_combos', 'menu_item_sellers', 'menu_items'] as $tb) $run($tb, "DELETE x FROM $tb x JOIN menus m ON m.id = x.menu_id WHERE m.stall_id = ?");
            $run('menus', 'DELETE FROM menus WHERE stall_id = ?');
        }
        $run('chat_alarm_acks', 'DELETE FROM chat_alarm_acks WHERE alarm_id IN (SELECT id FROM chat_alarms WHERE stall_id = ?)');
        foreach (['chat_alarms', 'chat_reads', 'chat_messages', 'tech_stalls', 'auditor_stalls', 'dine_tables', 'collection_unlocks', 'cash_day_edits', 'direct_edit_requests', 'stall_stock_for', 'stall_categories', 'stall_items', 'users'] as $tb) if (stall_tbl_col($tb, 'stall_id')) $run($tb, "DELETE FROM $tb WHERE stall_id = ?");
        $step = 'stalls'; $pdo->prepare('DELETE FROM stalls WHERE id = ?')->execute([$sid]);
        $step = 'event_settings'; if (stall_tbl('event_settings')) $pdo->prepare('DELETE FROM event_settings WHERE k = ?')->execute(['alarm_off_' . $sid]);
        foreach (['self_order_stalls', 'susp_refund_stalls'] as $k) {   // stalls ticked in Settings
            $old = array_filter(array_map('intval', explode(',', (string)setting_get($k, '')))); if (in_array($sid, $old, true)) setting_set($k, implode(',', array_diff($old, [$sid])));
        }
        $pdo->commit();
        if ((int)($_SESSION['sel_stall'] ?? 0) === $sid) unset($_SESSION['sel_stall']);
        return [true, t('stall.deleted', ['stall' => $name])];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[OMS stall delete] ' . $step . ': ' . $e->getMessage());
        if ($try < 3 && $e instanceof PDOException && in_array((int)($e->errorInfo[1] ?? 0), [1020, 1205, 1213], true)) return stall_delete($pdo, $sid, $try + 1);   // another login was busy with the same rows
        return [false, t('api.server') . ' [' . $step . '] ' . mb_substr($e->getMessage(), 0, 400)];   // only the Super Admin comes here: he sees the real reason
    }
}
