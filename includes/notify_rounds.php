<?php
/** Two automatic notifications (phone / browser, see push.php):
 *  1) 15 minutes before a cash round starts: every Stall Admin of the event gets "round starting soon, please collect your stalls cash" (only when Cash Collection is ON for that event).
 *  2) when a Cash Collection person submits a day: the Super Admin(s) of the event get "<date> day submitted, you can show all reports properly".
 *  Round reminders need something to run at that time: every page opening checks it (at most once in 45 seconds); for a sure delivery also put cron_notify.php in a cron job (every minute).
 *  Each round of each day is sent only once (a marker is kept in event_settings). */
require_once __DIR__ . '/push.php';

function round_push_cron_key(): string { return substr(hash('sha256', 'oms-cron|' . DB_NAME . '|' . DB_PASS), 0, 20); }

/** Sends the reminders that are due now (all active events). Returns how many rounds were announced. */
function rounds_push_due(): int {
    if (!push_ready()) return 0;
    $pdo = db(); $now = time(); $sent = 0;
    $evs = $pdo->query('SELECT id FROM events WHERE is_active = 1')->fetchAll(PDO::FETCH_COLUMN);
    $off = $pdo->prepare("SELECT v FROM event_settings WHERE event_id = ? AND k = 'cash_role_off'");
    $rq = $pdo->prepare('SELECT round_no, start_time FROM event_rounds WHERE event_id = ? AND is_active = 1');
    $claim = $pdo->prepare("INSERT IGNORE INTO event_settings (event_id, k, v) VALUES (?, ?, '1')");
    $adm = $pdo->prepare("SELECT u.id FROM users u JOIN stalls s ON s.id = u.stall_id AND s.type = 'food' WHERE u.is_active = 1 AND u.role = 'stall_admin' AND u.event_id = ?");
    foreach ($evs as $eid) {
        $off->execute([$eid]); if ((string)$off->fetchColumn() === '1') continue;   // Cash Collection is OFF in this event
        $rq->execute([$eid]); $rounds = [];
        foreach ($rq->fetchAll() as $r) $rounds[(int)$r['round_no']] = substr((string)$r['start_time'], 0, 5);
        if (!$rounds && defined('ROUND_STARTS')) foreach (ROUND_STARTS as $i => $h) $rounds[$i + 1] = sprintf('%02d:00', $h);   // no own rounds: the default ones
        foreach ($rounds as $no => $hhmm) {
            foreach ([0, 1] as $d) {
                $t = strtotime(date('Y-m-d', $now + 86400 * $d) . ' ' . $hhmm . ':00'); $diff = $t - $now;
                if ($diff <= 0 || $diff > 900) continue;   // only inside the last 15 minutes before the start
                $claim->execute([$eid, 'push_round_' . date('Ymd', $t) . '_' . $no]);
                if ($claim->rowCount() !== 1) continue;    // already announced
                $adm->execute([$eid]); $ids = array_map('intval', $adm->fetchAll(PDO::FETCH_COLUMN));
                push_to_users($ids, ['title' => 'Round starting soon', 'body' => 'Your ' . date('g:i A', $t) . ' round is starting soon, please collect your stalls cash',
                    'url' => url('stall/user_cash.php'), 'tag' => 'round-' . $eid . '-' . date('Ymd', $t) . '-' . $no, 'icon' => url('assets/logo.png')]);
                $sent++;
            }
        }
        $pdo->prepare("DELETE FROM event_settings WHERE event_id = ? AND k LIKE 'push\\_round\\_%' AND k < ?")->execute([$eid, 'push_round_' . date('Ymd', $now - 3 * 86400)]);   // old markers
    }
    return $sent;
}
/** Called on every request: checks the reminders after the page has been sent, at most once in 45 seconds */
function rounds_push_lazy(): void {
    $f = sys_get_temp_dir() . '/oms_rp_' . substr(md5(DB_NAME . __DIR__), 0, 10);
    if (time() - (int)@filemtime($f) < 45) return;
    @touch($f);
    register_shutdown_function(function () {
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        try { rounds_push_due(); } catch (Throwable $e) { error_log('[OMS round push] ' . $e->getMessage()); }
    });
}
/** A day of a stall was submitted: tell the Super Admin(s) of its event */
function cashday_push(PDO $pdo, int $stallId, string $date): void {
    try {
        $s = $pdo->prepare('SELECT name, event_id FROM stalls WHERE id = ?'); $s->execute([$stallId]); $st = $s->fetch(); if (!$st) return;
        // Super admins live in the main event; a Book stall belongs to its Book twin event, so look in both and respect each admin's Food / Book access
        $eid = (int)$st['event_id']; $base = $eid; $isBook = false;
        try { $pe = $pdo->prepare('SELECT parent_id FROM events WHERE id = ?'); $pe->execute([$eid]); $pid = (int)$pe->fetchColumn(); if ($pid > 0) { $base = $pid; $isBook = true; } } catch (Throwable $e) {}
        $secSql = ''; try { if (function_exists('sa_sections_ready') && sa_sections_ready()) $secSql = $isBook ? " AND sections IN ('book','both')" : " AND sections IN ('food','both')"; } catch (Throwable $e) {}
        $q = $pdo->prepare("SELECT id FROM users WHERE is_active = 1 AND role = 'super_admin' AND event_id IN (?, ?)" . $secSql); $q->execute([$eid, $base]);
        push_to_users_later(array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)), ['title' => 'Day submitted · ' . $st['name'], 'body' => date('d M Y', strtotime($date)) . ' day submitted, you can show all reports properly',
            'url' => url('cash/report.php'), 'tag' => 'day-' . $stallId . '-' . $date, 'icon' => url('assets/logo.png')]);
    } catch (Throwable $e) { error_log('[OMS day push] ' . $e->getMessage()); }
}
