<?php
/** Day submit + the super admin's edit permission (upgrade.sql section 22).
 *  Day submit: once per stall and day, possible as soon as the day has any data (empty rounds / categories do not matter).
 *  Edit: the super admin allows ONE edit round for a submitted day; the cash person edits that date and submits the day again, which locks it again. */
function cash_edit_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW TABLES LIKE 'cash_day_edits'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
function cash_days_cols(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM cash_days LIKE 'edit_count'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
function cash_edit_granted(int $sid, string $date): bool {
    if (!cash_edit_ready()) return false;
    $q = db()->prepare('SELECT 1 FROM cash_day_edits WHERE stall_id = ? AND entry_date = ?'); $q->execute([$sid, $date]); return (bool)$q->fetchColumn();
}
/** the date the cash person works on: today, or a day the super admin allowed to edit (a submitted day, or a past day that was never submitted). Returns [date, editMode] */
function cash_work_date(int $sid, string $req): array {
    $today = business_date();
    $ok = (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $req) && strtotime($req) !== false && date('Y-m-d', strtotime($req)) === $req;
    $d = $ok ? $req : $today;
    $edit = cash_edit_granted($sid, $d) && ($d < $today || (bool)cash_day_row(db(), $sid, $d));
    return $edit ? [$d, true] : [$today, false];
}
/** a form was sent for another day than the one that is open now (permission cancelled / already used, or the day changed): it must not be saved into today */
function cash_date_moved(string $posted, string $date): bool { return $posted !== '' && $posted !== $date; }
/** the days the super admin allowed to edit and that wait for the cash person, of this event's food-type stalls: [stall_id, name, entry_date] */
function cash_edit_days(PDO $pdo, int $eventId, int $sid = 0): array {
    if (!cash_edit_ready()) return [];
    $q = $pdo->prepare("SELECT g.stall_id, s.name, g.entry_date FROM cash_day_edits g JOIN stalls s ON s.id = g.stall_id LEFT JOIN cash_days d ON d.stall_id = g.stall_id AND d.entry_date = g.entry_date
        WHERE s.event_id = ? AND s.is_active = 1 AND s.type = 'food' AND (g.entry_date < ? OR d.stall_id IS NOT NULL)" . ($sid ? ' AND g.stall_id = ' . $sid : '') . ' ORDER BY g.entry_date, g.stall_id');
    $q->execute([$eventId, business_date()]); return $q->fetchAll();
}
/** card with one "Edit" button per allowed day (cash person's pages) */
function render_cash_edit_days(array $days): void {
    if (!$days) return; ?>
<section class="card">
  <h2>✏️ <?= e(t('cd.days_title')) ?></h2>
  <p class="muted small"><?= e(t('cd.days_note')) ?></p>
  <table class="rtable"><thead><tr><th><?= e(t('common.stall')) ?></th><th><?= e(t('th.date')) ?></th><th></th></tr></thead><tbody>
  <?php foreach ($days as $r): ?>
    <tr><td data-label="<?= e(t('common.stall')) ?>"><b><?= e($r['name']) ?></b></td><td data-label="<?= e(t('th.date')) ?>"><?= e(fmt_date(strtotime($r['entry_date']))) ?></td>
      <td><a class="btn btn-sm btn-primary" href="<?= e(url('cash/rounds.php?stall=' . (int)$r['stall_id'] . '&date=' . $r['entry_date'])) ?>">✏️ <?= e(t('cd.edit_this_day')) ?></a></td></tr>
  <?php endforeach; ?>
  </tbody></table>
</section>
<?php }
/** Past days (before today) without ANY entry of the cash person: they count as submitted automatically, the super admin can allow an edit like on every submitted day.
 *  $have[stall][date] = days that have entries. Returns [money, empty]: money[stall][date] = ['cash','online'] the stall admin collected on such a day; empty = [[stall_id, date], ...] newest first (nothing collected either; active stalls, from the day the stall was made) */
function cash_auto_days(PDO $pdo, string $from, string $to, int $sel, array $have): array {
    $last = date('Y-m-d', strtotime(business_date() . ' -1 day')); if ($to > $last) $to = $last;
    if ($from > $to) return [[], []];
    $q = $pdo->prepare("SELECT id, is_active, DATE(created_at) born FROM stalls WHERE event_id = ? AND type = 'food'" . ($sel ? ' AND id = ' . $sel : '') . ' ORDER BY id'); $q->execute([ev()]); $st = $q->fetchAll();
    if (!$st) return [[], []];
    require_once __DIR__ . '/direct.php';
    $in = implode(',', array_map(fn($s) => (int)$s['id'], $st)); $sql = "SELECT stall_id, entry_date FROM user_collections WHERE stall_id IN ($in) AND entry_date BETWEEN ? AND ?"; $par = [$from, $to];
    if (direct_ready()) { $sql .= " UNION SELECT stall_id, entry_date FROM direct_collections WHERE stall_id IN ($in) AND entry_date BETWEEN ? AND ?"; $par = [$from, $to, $from, $to]; }
    $q = $pdo->prepare($sql); $q->execute($par); $money = [];
    foreach ($q->fetchAll() as $r) if (!isset($have[$r['stall_id']][$r['entry_date']])) { $c = stall_collected($pdo, (int)$r['stall_id'], $r['entry_date']); if (abs($c['cash']) + abs($c['online']) > 0.004) $money[$r['stall_id']][$r['entry_date']] = $c; }
    $empty = [];
    foreach ($st as $s) { if (!(int)$s['is_active']) continue; $sid = (int)$s['id'];
        for ($t = strtotime($to . ' 12:00'), $a = max($from, (string)$s['born']); ($d = date('Y-m-d', $t)) >= $a; $t = strtotime('-1 day', $t)) if (!isset($have[$sid][$d]) && !isset($money[$sid][$d])) $empty[] = [$sid, $d]; }
    usort($empty, fn($x, $y) => [$y[1], $x[0]] <=> [$x[1], $y[0]]);
    return [$money, $empty];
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
    if (cash_edit_ready()) $pdo->prepare('DELETE FROM cash_day_edits WHERE stall_id = ? AND entry_date = ?')->execute([$sid, $date]);   // (a past day that was allowed before it was ever submitted: the permission is used)
    require_once __DIR__ . '/notify_rounds.php'; cashday_push($pdo, $sid, $date);
    return null;
}
