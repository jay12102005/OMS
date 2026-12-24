<?php
/** Rules of the money collected from users (stall admin) + the cash person's Edit permission.
 *  Settings > Multi collection: for Cash and for Online - ON = collected as many times as needed, OFF = only ONE entry per user and day (it can be corrected only after the cash person unlocks it with Edit).
 *  Table collection_unlocks (upgrade.sql section 21): one correction per stall + day + mode. */
const COLLECT_MODES = ['cash', 'online'];
/** $cat: for Online the setting is per category (multi_online_<cat>); a category without its own setting follows the general multi_online (default ON) */
/** Gap between two collections of the same user / category (Settings > Multi collection), minutes; 0 = no gap */
function multi_gap(): int { return max(0, min(1440, (int)setting_get('multi_gap', '0'))); }
/** seconds still to wait before the next collection; $lastSql = SQL returning the time of the last entry (or NULL) */
function multi_gap_wait(string $sql, array $par): int {
    $g = multi_gap(); if ($g <= 0) return 0;
    $st = db()->prepare($sql); $st->execute($par); $age = $st->fetchColumn();
    if ($age === false || $age === null) return 0;
    return max(0, $g * 60 - (int)$age);
}
function multi_gap_msg(int $sec): string { $m = (int)ceil($sec / 60); return t('mc.err_gap', ['min' => $m, 'gap' => multi_gap()]); }
function multi_on(string $mode, string $cat = ''): bool {
    if (!cash_role_on()) return true;   // no cash person to press Edit: collection is always allowed many times
    if ($mode === 'online' && $cat !== '') { $v = setting_get('multi_online_' . $cat, null); if ($v !== null) return $v !== '0'; }
    return setting_get('multi_' . $mode, '1') !== '0';
}
function mode_label(string $key): string {
    if (str_starts_with($key, 'online:')) { $c = substr($key, 7); return t('pay.online') . (cat_valid($c) ? ' (' . cat_name($c) . ')' : ''); }
    return t('pay.' . $key);
}
function unlock_key_valid(string $key): bool { return $key === 'cash' || $key === 'online' || (str_starts_with($key, 'online:') && cat_valid(substr($key, 7))); }
function unlock_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW TABLES LIKE 'collection_unlocks'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
function is_unlocked(int $sid, string $date, string $mode): bool {
    if (!cash_role_on()) return true;   // Cash Collection OFF: the stall admin can correct his entries himself
    if (!unlock_ready()) return false;
    $q = db()->prepare('SELECT 1 FROM collection_unlocks WHERE stall_id = ? AND entry_date = ? AND mode = ?'); $q->execute([$sid, $date, $mode]); return (bool)$q->fetchColumn();
}
function unlock_consume(int $sid, string $date, array $modes): void {
    if (!unlock_ready() || !$modes) return;
    $q = db()->prepare('DELETE FROM collection_unlocks WHERE stall_id = ? AND entry_date = ? AND mode = ?'); foreach ($modes as $m) $q->execute([$sid, $date, $m]);
}
/** What the stall admin collected for a stall + business date: cash and online (from the users + the direct collection) */
function stall_collected(PDO $pdo, int $sid, string $date, string $cat = ''): array {
    $mem = $cat !== '' ? cgrp_cats($sid, $cat) : []; $mq = fn() => implode(',', array_map([$pdo, 'quote'], $mem));
    $uc = $mem ? ' AND user_id IN (SELECT id FROM users WHERE category IN (' . $mq() . '))' : '';   // a cashier with several categories is filed under his first one, which is always a member of the group
    $q = $pdo->prepare('SELECT COALESCE(SUM(cash_total),0) c, COALESCE(SUM(online_amount),0) o FROM user_collections WHERE stall_id = ? AND entry_date = ?' . $uc); $q->execute([$sid, $date]); $r = $q->fetch();
    $c = (float)$r['c']; $o = (float)$r['o'];
    require_once __DIR__ . '/user_collect.php';
    foreach (admin_money($pdo, $date, $date, [$sid], $mem ? ' AND o.category IN (' . $mq() . ')' : '') as $x) { if ($x['pm'] === 'online') $o += (float)$x['s']; else $c += (float)$x['s']; }   // the stall admin's self orders and his refunds of suspected coupons
    if (function_exists('direct_ready') && direct_ready()) { $q = $pdo->prepare('SELECT COALESCE(SUM(cash_amount),0) c, COALESCE(SUM(online_amount),0) o FROM direct_collections WHERE stall_id = ? AND entry_date = ?' . ($mem ? ' AND category IN (' . $mq() . ')' : '')); $q->execute([$sid, $date]); $r = $q->fetch(); $c += (float)$r['c']; $o += (float)$r['o']; }
    return ['cash' => $c, 'online' => $o];
}
/** POST of the Edit / Cancel buttons (cash person). Returns after flashing; the caller redirects. */
function unlock_handle(array $me): void {
    csrf_verify(); $pdo = db();
    $sid = (int)($_POST['stall'] ?? 0); $date = (string)($_POST['date'] ?? ''); $mode = (string)($_POST['mode'] ?? ''); $op = (string)($_POST['op'] ?? 'unlock');
    $q = $pdo->prepare('SELECT 1 FROM stalls WHERE id = ? AND event_id = ?'); $q->execute([$sid, ev()]);
    if (!unlock_ready()) { flash(t('mc.not_ready'), 'error'); return; }
    if (!$q->fetchColumn() || !unlock_key_valid($mode) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) { flash(t('err.access_denied'), 'error'); return; }
    if ($op === 'lock') { unlock_consume($sid, $date, [$mode]); flash(t('mc.locked')); return; }
    $pdo->prepare('INSERT INTO collection_unlocks (stall_id, entry_date, mode, unlocked_by) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE unlocked_by = VALUES(unlocked_by), unlocked_at = CURRENT_TIMESTAMP')->execute([$sid, $date, $mode, (int)$me['id']]);
    flash(t('mc.unlocked', ['mode' => mode_label($mode)]));
}
/** The Edit buttons of one stall + day for the cash person ($back = page to return to). $keys: unlock keys to show (default: Cash + Online of every category of the stall) */
function unlock_buttons(int $sid, string $date, string $back, ?array $keys = null): void {
    if (!unlock_ready()) return;
    if ($keys === null) { $keys = ['cash']; foreach (cash_stall_cats($sid) as $c) $keys[] = 'online:' . $c; }
    foreach ($keys as $m): $on = is_unlocked($sid, $date, $m); ?>
    <form method="post" action="<?= e(url($back)) ?>" class="inline unlock-f"><?= csrf_field() ?>
      <input type="hidden" name="action" value="unlock"><input type="hidden" name="stall" value="<?= $sid ?>"><input type="hidden" name="date" value="<?= e($date) ?>"><input type="hidden" name="mode" value="<?= e($m) ?>"><input type="hidden" name="op" value="<?= $on ? 'lock' : 'unlock' ?>">
      <button class="btn btn-sm <?= $on ? 'btn-success' : 'btn-outline' ?>"><?= $on ? '🔓 ' . e(t('mc.edit_open', ['mode' => mode_label($m)])) . ' ✕' : '✏️ ' . e(t('mc.edit_btn', ['mode' => mode_label($m)])) ?></button>
    </form>
<?php endforeach; }
