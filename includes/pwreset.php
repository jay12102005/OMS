<?php
/**
 * Daily password reset (default 2 AM; the super admin can change the time in Settings > Password protection).
 * Roles user, seller and stock get a new random password (shown to the admins), EXCEPT the users the super admin has protected
 * (users.pw_locked = 1): their password never changes. super_admin, stall_admin and cash are never touched.
 * It runs automatically on the first request after the reset time (no cron needed); cron/reset_passwords.php can also run it from a real cron job.
 */
const RESET_ROLES = ['user', 'seller', 'stock'];

/** 6 characters: 3 random digits + 3 random UPPERCASE letters in random order (no look-alikes: 0/1/O/I) */
function gen_password(): string {
    $digits = '23456789'; $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $c = [];
    for ($i = 0; $i < 3; $i++) { $c[] = $digits[random_int(0, strlen($digits) - 1)]; $c[] = $letters[random_int(0, strlen($letters) - 1)]; }
    for ($i = count($c) - 1; $i > 0; $i--) { $j = random_int(0, $i); [$c[$i], $c[$j]] = [$c[$j], $c[$i]]; }
    return implode('', $c);
}

/** Time of the daily reset as 'HH:MM' (setting pw_reset_time, default = the business day hour) */
function pw_reset_time(): string {
    $v = (string)setting_get('pw_reset_time', '');
    return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : sprintf('%02d:00', DAY_ROLLOVER_HOUR);
}
function pw_reset_seconds(): int { [$h, $m] = array_map('intval', explode(':', pw_reset_time())); return $h * 3600 + $m * 60; }

/** Identifier of the current reset period: the date of the most recent reset time */
function reset_slot(?int $ts = null): string {
    return date('Y-m-d', ($ts ?? now_ts()) - pw_reset_seconds());
}

/** Does users.pw_locked exist (DB upgraded)? */
function pw_lock_ready(): bool {
    static $ok = null;
    if ($ok === null) { try { $ok = (bool)db()->query("SHOW COLUMNS FROM users LIKE 'pw_locked'")->fetchColumn(); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}
function pw_is_locked(int $uid): bool {
    if (!pw_lock_ready()) return false;
    $q = db()->prepare('SELECT pw_locked FROM users WHERE id = ?'); $q->execute([$uid]);
    return (bool)$q->fetchColumn();
}

function reset_all_passwords(PDO $pdo, int $eid): int {
    $q = $pdo->prepare("SELECT id FROM users WHERE event_id = ? AND role IN ('" . implode("','", RESET_ROLES) . "')" . (pw_lock_ready() ? ' AND pw_locked = 0' : '')); $q->execute([$eid]);
    $ids = $q->fetchAll(PDO::FETCH_COLUMN);
    $up = $pdo->prepare('UPDATE users SET password = ?, pw_plain = ? WHERE id = ?');
    $pdo->beginTransaction();
    try {
        foreach ($ids as $id) { $p = gen_password(); $up->execute([password_hash($p, PASSWORD_DEFAULT, ['cost' => 8]), $p, $id]); }
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    // the phones / browsers registered for notifications are forgotten at the same time: whoever logs in next on a device turns notifications on again
    // (one tap on the "Turn on" bar) and from then on the notifications of the stall admin / godown admin go to that new user
    try { $pdo->prepare("DELETE p FROM push_subscriptions p JOIN users u ON u.id = p.user_id WHERE u.event_id = ? AND u.role IN ('stall_admin','stock')")->execute([$eid]); } catch (Throwable $e) { /* push tables not installed yet */ }
    return count($ids);
}

/** Runs the reset once per period (safe with many parallel requests: only one request wins the marker update).
 *  The marker only moves forward, so moving the reset time later never triggers an extra reset. */
function maybe_reset_passwords(): void {
    try {
        $eid = ev(); if ($eid <= 0) return;                    // each event has its own reset time and marker
        $pdo = db(); $slot = reset_slot(); $key = 'pw_reset_slot_' . $eid;
        $st = $pdo->prepare('SELECT v FROM app_meta WHERE k = ?'); $st->execute([$key]);
        $cur = $st->fetchColumn();
        if ($cur !== false && $slot <= $cur) return;
        if ($cur === false) {                                   // first run ever: just set the marker, keep the current passwords
            $pdo->prepare('INSERT IGNORE INTO app_meta (k, v) VALUES (?, ?)')->execute([$key, $slot]);
            return;
        }
        $c = $pdo->prepare('UPDATE app_meta SET v = ? WHERE k = ? AND v = ?');
        $c->execute([$slot, $key, $cur]);
        if ($c->rowCount() === 1) reset_all_passwords($pdo, $eid);
    } catch (Throwable $e) { error_log('[OMS pwreset] ' . $e->getMessage()); }
}
