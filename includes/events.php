<?php
/**
 * Multi event support. One database, one software; every event has its own stalls, users, items, menus, settings and cash rounds
 * (tables stalls / users / items / menus have event_id; orders, cash, stock ... belong to an event through their stall, user or item).
 *
 *  - Any number of events can be active at the same time: their names are on the (one) login page, the user picks his event and only the
 *    users of that event can log in there. Every session works on one event only (ev()).
 *  - The main admin (table main_admins, own login main/login.php) creates and handles the events and can enter ANY event
 *    (active or not) as that event's super admin.
 *  - ev() = the event the current request works on.
 */
function events_ready(): bool {
    static $ok = null;
    if ($ok === null) { try { $ok = schema_has("SHOW TABLES LIKE 'events'") && schema_has("SHOW COLUMNS FROM users LIKE 'event_id'") && cats_ready(); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

function event_row(int $id): ?array {
    static $cache = [];
    if (!array_key_exists($id, $cache)) { $q = db()->prepare('SELECT * FROM events WHERE id = ?'); $q->execute([$id]); $cache[$id] = $q->fetch() ?: null; }
    return $cache[$id];
}
/** All active events (login page), oldest first */
function active_events(): array {
    static $rows = null;
    if ($rows === null) { $rows = db()->query('SELECT * FROM events WHERE is_active = 1' . (section_ready() ? " AND section = 'food'" : '') . ' ORDER BY id')->fetchAll(); }   // the Book twins log in like any event but are not listed
    return $rows;
}
/** THE active event when exactly one event is active (else null: none, or several - then the user picks one on the login page) */
function active_event(): ?array {
    $a = active_events();
    return count($a) === 1 ? $a[0] : null;
}
function is_main_admin(): bool { return !empty($_SESSION['main']); }
require_once __DIR__ . '/main_access.php';

/** Id of the event this request works on: the event the main admin entered, the event of the logged-in user, else THE active event when only one is active (login page). 0 = none (nobody logged in and none / several active) */
function ev(): int {
    $b = ev_base();
    if ($b > 0 && !isset($GLOBALS['__ev_override'])) {
        $sec = sa_sections();   // a super admin may be limited to the Food section or to the Book section (set by the main admin)
        if ($sec === 'book') { $t = book_twin_of($b); if ($t > 0) return $t; }
        elseif ($sec === 'both' && !empty($_SESSION['sec_ev'])) { $t = (int)$_SESSION['sec_ev']; if (book_twin_of($b) === $t) return $t; }   // the super admin looks at the Book stall section
    }
    return $b;
}
/** Roles that are not tied to one stall and can work for the Food section, the Book section or both (users.sections). Their account lives in the main (Food) event. */
const SEC_ROLES = ['super_admin', 'cash', 'fund', 'stock'];
/** ids of the active users of $role who work for the section of event $eid: a Book event = its own users + the users of the main event with Book access; a Food event = its users with Food access */
function section_staff_ids(string $role, int $eid): array {
    $pdo = db(); $base = $eid; $book = false;
    if (section_ready()) { try { $q = $pdo->prepare('SELECT parent_id FROM events WHERE id = ?'); $q->execute([$eid]); $p = (int)$q->fetchColumn(); if ($p > 0) { $base = $p; $book = true; } } catch (Throwable $e) {} }
    $has = sa_sections_ready();
    if ($book) $sql = 'SELECT id FROM users WHERE is_active = 1 AND role = ? AND (event_id = ?' . ($has ? " OR (event_id = ? AND sections IN ('book','both'))" : '') . ')';
    else $sql = 'SELECT id FROM users WHERE is_active = 1 AND role = ? AND event_id = ?' . ($has ? " AND sections IN ('food','both')" : '');
    $q = $pdo->prepare($sql); $q->execute($book ? ($has ? [$role, $eid, $base] : [$role, $eid]) : [$role, $eid]);
    return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
}
/** sections of the logged in super admin / cash collection user: 'both' (default), 'food' or 'book'. Everybody else (and the main admin) = 'both' */
function sa_sections(): string {
    static $c = null, $key = null;
    $k = (int)($_SESSION['main_ev'] ?? 0) . ':' . (int)($_SESSION['user']['id'] ?? 0) . ':' . (empty($_SESSION['main']) ? 0 : 1);   // the answer is kept per login / opened event
    if ($c !== null && $key === $k) return $c;
    $key = $k; $c = 'both';
    if (!empty($_SESSION['main']) && !empty($_SESSION['main_ev'])) { $a = function_exists('main_sections_allowed') ? main_sections_allowed() : ['food', 'book']; if (count($a) === 1) $c = $a[0]; return $c; }   // a staff login limited to one section
    $u = $_SESSION['user'] ?? null;
    if (!$u || !in_array($u['role'] ?? '', SEC_ROLES, true) || !sa_sections_ready()) return $c;   // a super admin or a cash collection user can be limited to one section
    try { $q = db()->prepare('SELECT sections FROM users WHERE id = ?'); $q->execute([(int)$u['id']]); $v = (string)$q->fetchColumn(); if (in_array($v, ['food', 'book'], true)) $c = $v; } catch (Throwable $e) {}
    return $c;
}
function sa_sections_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM users LIKE 'sections'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** the event of the login / the event the main admin entered (the Food side) */
function ev_base(): int {
    if (isset($GLOBALS['__ev_override'])) return (int)$GLOBALS['__ev_override'];   // cron
    if (!empty($_SESSION['main']) && !empty($_SESSION['main_ev'])) return (int)$_SESSION['main_ev'];
    if (!empty($_SESSION['user'])) {
        if (empty($_SESSION['user']['event_id'])) {   // session of before multi event: take the event from the user row
            $q = db()->prepare('SELECT event_id FROM users WHERE id = ?'); $q->execute([(int)$_SESSION['user']['id']]);
            $_SESSION['user']['event_id'] = (int)$q->fetchColumn();
        }
        return (int)$_SESSION['user']['event_id'];
    }
    $a = active_event();
    return $a ? (int)$a['id'] : 0;
}
/** Book stall section (upgrade.sql section 46) */
function section_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM events LIKE 'section'") && schema_has("SHOW COLUMNS FROM events LIKE 'parent_id'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** id of the Book twin of a food event (0 = none yet) */
function book_twin_of(int $eid): int {
    static $c = [];
    if (!section_ready() || $eid < 1) return 0;
    if (!array_key_exists($eid, $c)) { $q = db()->prepare("SELECT id FROM events WHERE parent_id = ? AND section = 'book' ORDER BY id LIMIT 1"); $q->execute([$eid]); $c[$eid] = (int)$q->fetchColumn(); }
    return $c[$eid];
}
/** 'food' or 'book': the section the current request works in */
function section(): string {
    if (!section_ready()) return 'food';
    static $c = [];
    $e = ev(); if (!isset($c[$e])) { $r = event_row($e); $c[$e] = ($r['section'] ?? 'food') === 'book' ? 'book' : 'food'; }
    return $c[$e];
}
function is_book(): bool { return section() === 'book'; }
/** Book section only: its name in front of the title of a report that shows no name (the Food reports stay as they are) */
function book_title(string $t): string { return is_book() ? report_brand() . ' — ' . $t : $t; }
/** the name printed on top of every downloaded / printed report: the name of the section the report belongs to ($eid = another event than the current one) */
function report_brand(int $eid = 0): string { return ($eid > 0 ? ((event_row($eid)['section'] ?? 'food') === 'book') : is_book()) ? t('sec.book') : t('app.name'); }
/** the Book twin of the current food event, made on first use (own categories, rounds; users / stalls / items are added by the super admin) */
function book_twin_ensure(int $base = 0): int {
    $b = $base > 0 ? $base : ev_base(); if ($b < 1 || !section_ready()) return 0;
    $t = book_twin_of($b); if ($t) return $t;
    $pdo = db(); $p = event_row($b); if (!$p) return 0;
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO events (name, is_active, parent_id, section) VALUES (?,?,?, 'book')")->execute([$p['name'] . ' · Satsang Sahitya Store', (int)$p['is_active'], $b]);
        $t = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare('INSERT INTO event_rounds (event_id, round_no, start_time, time_lock, is_active) VALUES (?,?,?,1,1)');
        foreach ([1 => '17:00:00', 2 => '19:00:00', 3 => '21:00:00'] as $no => $tm) { try { $ins->execute([$t, $no, $tm]); } catch (Throwable $e) {} }
        if (catdyn_ready()) $pdo->prepare('INSERT INTO categories (event_id, cat_key, name, icon, sort_order) VALUES (?,?,?,?,1)')->execute([$t, 'books', 'Books', '📚']);   // the super admin can rename / add more (Settings > Categories)
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS book twin] ' . $e->getMessage()); return 0; }
    return $t;
}
function ev_name(): string { $r = event_row(ev()); return $r ? (string)$r['name'] : ''; }

/** the event super admin user the main admin acts as (id 0 when the event has none) */
function event_super_admin(int $eid): array {
    $q = db()->prepare("SELECT id, name, username FROM users WHERE event_id = ? AND role = 'super_admin' ORDER BY is_active DESC, id LIMIT 1");
    $q->execute([$eid]);
    return $q->fetch() ?: ['id' => 0, 'name' => 'Main Admin', 'username' => ''];
}

/** Stops with a short page when the multi-event SQL has not been run yet */
function events_guard(): void {
    if (events_ready()) return;
    if (PHP_SAPI === 'cli') { echo "Run upgrade.sql sections 16 and 17 first\n"; exit(1); }
    http_response_code(503);
    echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:sans-serif;max-width:560px;margin:3rem auto;padding:0 1rem"><h2>Database upgrade needed</h2><p>Run <b>upgrade.sql sections 16 and 17</b> (multi event) in phpMyAdmin, then reload this page.</p><p>ડેટાબેઝ અપગ્રેડ જરૂરી: phpMyAdmin માં <b>upgrade.sql સેક્શન 16 અને 17</b> ચલાવો, પછી પેજ રીલોડ કરો.</p></body>';
    exit;
}

/** The events table has the columns that keep the super admin name / username / password typed when the event was made (only to show them to the main admin; upgrade §35) */
function event_admin_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM events LIKE 'admin_password'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
