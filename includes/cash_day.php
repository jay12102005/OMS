<?php
/** Day submit + the super admin's edit permission (upgrade.sql section 22).
 *  Day submit: once per stall and day, possible as soon as the day has any data (empty rounds / categories do not matter).
 *  Edit: the super admin allows ONE edit round for a submitted day; the cash person edits that date and submits the day again, which locks it again. */
function cash_edit_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = (bool)db()->query("SHOW TABLES LIKE 'cash_day_edits'")->fetchColumn(); } catch (Throwable $e) { $r = false; } }
    return $r;
}
function cash_days_cols(): bool {
    static $r = null;
    if ($r === null) { try { $r = (bool)db()->query("SHOW COLUMNS FROM cash_days LIKE 'edit_count'")->fetchColumn(); } catch (Throwable $e) { $r = false; } }
    return $r;
}
function cash_edit_granted(int $sid, string $date): bool {
    if (!cash_edit_ready()) return false;
    $q = db()->prepare('SELECT 1 FROM cash_day_edits WHERE stall_id = ? AND entry_date = ?'); $q->execute([$sid, $date]); return (bool)$q->fetchColumn();
}
/** the date the cash person works on: today, or a past date the super admin allowed to edit. Returns [date, editMode] */
function cash_work_date(int $sid, string $req): array {
    $today = business_date();
    $ok = (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $req) && strtotime($req) !== false && date('Y-m-d', strtotime($req)) === $req;
    $d = $ok ? $req : $today;
    $edit = cash_edit_granted($sid, $d) && (bool)cash_day_row(db(), $sid, $d);
    return $edit ? [$d, true] : [$today, false];
}
function cash_day_has_data(PDO $pdo, int $sid, string $date): bool {
    $q = $pdo->prepare('SELECT (SELECT COUNT(*) FROM cash_entries WHERE stall_id = ? AND entry_date = ?) + (SELECT COUNT(*) FROM online_collections WHERE stall_id = ? AND entry_date = ?)');
    $q->execute([$sid, $date, $sid, $date]); return (int)$q->fetchColumn() > 0;
}
/** Submit the day. Returns an error text or null. First submit = once; in edit mode (permission) it is the re-submit that locks the day again. */
function cash_day_submit(PDO $pdo, int $sid, string $date, int $userId): ?string {
    $row = cash_day_row($pdo, $sid, $date);
    if ($row) {
        if (!cash_edit_granted($sid, $date)) return t('cash.err_day_done');
        if (cash_days_cols()) $pdo->prepare('UPDATE cash_days SET submitted_by = ?, submitted_at = CURRENT_TIMESTAMP, edit_count = edit_count + 1, edited_at = CURRENT_TIMESTAMP WHERE stall_id = ? AND entry_date = ?')->execute([$userId, $sid, $date]);
        else $pdo->prepare('UPDATE cash_days SET submitted_by = ?, submitted_at = CURRENT_TIMESTAMP WHERE stall_id = ? AND entry_date = ?')->execute([$userId, $sid, $date]);
        $pdo->prepare('DELETE FROM cash_day_edits WHERE stall_id = ? AND entry_date = ?')->execute([$sid, $date]);
        require_once __DIR__ . '/notify_rounds.php'; cashday_push($pdo, $sid, $date);   // (an edited day that is submitted again)
        return null;
    }
    if (!cash_day_has_data($pdo, $sid, $date)) return t('cash.err_day_nodata');
    try { $pdo->prepare('INSERT INTO cash_days (stall_id, entry_date, submitted_by) VALUES (?,?,?)')->execute([$sid, $date, $userId]); }
    catch (PDOException $e) { return t('cash.err_day_done'); }
    require_once __DIR__ . '/notify_rounds.php'; cashday_push($pdo, $sid, $date);
    return null;
}
