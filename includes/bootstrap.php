<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/lang.php';
require_once __DIR__ . '/cash.php';
require_once __DIR__ . '/items.php';
require_once __DIR__ . '/gdr.php';
require_once __DIR__ . '/pwreset.php';
require_once __DIR__ . '/suspect.php';
require_once __DIR__ . '/events.php';
require_once __DIR__ . '/country.php';
require_once __DIR__ . '/multi_price.php';
require_once __DIR__ . '/godown_log.php';
require_once __DIR__ . '/kitchen.php';
require_once __DIR__ . '/dine.php';
date_default_timezone_set(APP_TZ);
if (PHP_SAPI !== 'cli') {
    if (!sec_local()) { ini_set('display_errors', '0'); ini_set('display_startup_errors', '0'); ini_set('log_errors', '1'); }   // errors are never shown to visitors on the live site (they stay in the server log)
    sec_headers();
}

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    // a login lasts 30 minutes from the last activity (every page / request renews it); after that the visitor meets the splash + login again
    if (!defined('SESSION_IDLE')) define('SESSION_IDLE', 1800);
    ini_set('session.gc_maxlifetime', (string)SESSION_IDLE);
    ini_set('session.use_strict_mode', '1'); ini_set('session.use_only_cookies', '1');
    session_set_cookie_params(['lifetime' => SESSION_IDLE, 'httponly' => true, 'samesite' => 'Lax', 'secure' => sec_https()]);
    session_start();
    if (isset($_SESSION['last_seen']) && time() - (int)$_SESSION['last_seen'] > SESSION_IDLE) { $_SESSION = []; session_regenerate_id(true); }   // idle too long: logged out
    $_SESSION['last_seen'] = time();
    if (!headers_sent()) { $__cp = session_get_cookie_params(); setcookie(session_name(), session_id(), ['expires' => time() + SESSION_IDLE, 'path' => $__cp['path'], 'domain' => $__cp['domain'], 'secure' => $__cp['secure'], 'httponly' => true, 'samesite' => 'Lax']); }   // the 30 minutes start again at every request
}

// The project folder's URL path (e.g. "/oms") is detected automatically
$__root = str_replace('\\', '/', (string)realpath(__DIR__ . '/..'));
$__doc  = str_replace('\\', '/', (string)realpath($_SERVER['DOCUMENT_ROOT'] ?? ''));
define('BASE', rtrim(($__doc !== '' && strpos($__root, $__doc) === 0) ? substr($__root, strlen($__doc)) : '', '/'));

function db(): PDO {
    static $pdo = null;
    if (!$pdo) {
        $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec("SET time_zone = '+05:30'");
    }
    return $pdo;
}

/** Does this table / column exist? ($sql = a SHOW TABLES / SHOW COLUMNS query.) Every request asks this many times, which is slow in rush hours, so a "yes" is remembered
 *  for 10 minutes in a small temp file. A "no" is never remembered: after upgrade.sql is run the new tables / columns are found at once. */
function schema_has(string $sql): bool {
    static $yes = null, $new = false, $file = '';
    if ($yes === null) {
        $file = sys_get_temp_dir() . '/oms_schema_' . md5(DB_HOST . '|' . DB_NAME . '|' . __DIR__) . '.json';
        $d = json_decode((string)@file_get_contents($file), true);
        $yes = is_array($d) && is_array($d['yes'] ?? null) && abs(time() - (int)($d['t'] ?? 0)) < 600 ? $d : ['t' => time(), 'yes' => []];
        register_shutdown_function(function () use (&$yes, &$new, &$file): void { if ($new) @file_put_contents($file, json_encode($yes), LOCK_EX); });
    }
    if (isset($yes['yes'][$sql])) return true;
    if (!db()->query($sql)->fetch()) return false;
    $yes['yes'][$sql] = 1; $new = true;
    return true;
}

events_guard();   // multi event tables must exist (upgrade.sql section 16)

// The hour at which the business day (and with it the menu) changes: Settings > Menu time, default 2 AM
// (an OLD config.php still defines DAY_ROLLOVER_HOUR itself: then that value is used and the setting is ignored - see the Menu time page)
$__cfgFixed = defined('DAY_ROLLOVER_HOUR');
if (!defined('DAY_ROLLOVER_DEFAULT')) define('DAY_ROLLOVER_DEFAULT', $__cfgFixed ? (int)DAY_ROLLOVER_HOUR : 2);
if (!$__cfgFixed) {
    $__h = setting_get('day_rollover_hour', (string)DAY_ROLLOVER_DEFAULT);
    define('DAY_ROLLOVER_HOUR', ctype_digit((string)$__h) && (int)$__h <= 23 ? (int)$__h : DAY_ROLLOVER_DEFAULT);
}
define('DAY_ROLLOVER_FROM_CONFIG', $__cfgFixed);

function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function url(string $path = ''): string { return BASE . '/' . ltrim($path, '/'); }
/** Backup capture mode (includes/backup_fmt.php): the report pages run inside the backup and hand over their export instead of sending it. */
class BkCaptured extends Exception { public function __construct(public string $kind, public $data = null) { parent::__construct($kind); } }
function bk_capturing(): bool { return !empty($GLOBALS['__bk_capture']); }
function bk_hook(string $kind, $data): void { if (bk_capturing()) throw new BkCaptured($kind, $data); }
function bk_xlsx_hook(string $tmpFile): void { if (bk_capturing()) { $b = (string)file_get_contents($tmpFile); @unlink($tmpFile); throw new BkCaptured('xlsx', $b); } }
function redirect(string $path): void { bk_hook('redirect', $path); header('Location: ' . url($path)); exit; }

/** The logged-in user. A main admin who entered an event acts as that event's super admin (via_main = true). */
function current_user(): ?array {
    if (!empty($_SESSION['main']) && !empty($_SESSION['main_ev'])) {
        $eid = (int)$_SESSION['main_ev']; $sa = event_super_admin($eid);
        return ['id' => (int)$sa['id'], 'name' => $sa['name'], 'username' => $sa['username'], 'role' => 'super_admin', 'stall_id' => null,
                'slot' => reset_slot(), 'event_id' => $eid, 'via_main' => true];
    }
    if (!empty($_SESSION['user'])) ev();   // makes sure the session user carries its event_id
    return $_SESSION['user'] ?? null;
}

// Roles: super_admin, stall_admin, user (order taker), seller, cash (cash collection), stock (stock manager), fund (fund creator)
function home_for(string $role): string {
    return ['super_admin' => 'super/index.php', 'stall_admin' => 'stall/stock.php', 'user' => 'user/index.php', 'seller' => 'sales/index.php',
            'cash' => 'cash/index.php', 'stock' => 'stock/index.php', 'fund' => 'fund/index.php', 'auditor' => 'auditor/index.php', 'tech' => 'tech/index.php', 'maker' => 'maker/index.php', 'mgodown' => 'mgodown/index.php', 'packer' => 'packing/index.php', 'kitchen' => 'kitchen/index.php', 'waiter' => 'waiter/index.php', 'main' => 'main/index.php'][$role] ?? 'login.php';
}

/** Sends the page / data compressed (about 5-20 times smaller on a phone network). Does nothing when the server already compresses or the browser can not read it. */
function gz_start(): void {
    if (PHP_SAPI === 'cli' || headers_sent() || bk_capturing() || !function_exists('ob_gzhandler') || ini_get('zlib.output_compression') || ini_get('output_handler')) return;
    if (stripos((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') === false || in_array('ob_gzhandler', ob_list_handlers(), true) || (int)ob_get_length() > 0) return;
    @ob_start('ob_gzhandler');
}
/** A request that only READS lets the login's session go at once, so the next page / click of the same user does not wait behind it. (After this nothing may be written to $_SESSION.) */
function session_release_read(): void { if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && session_status() === PHP_SESSION_ACTIVE) session_write_close(); }
/** The visitor gets his page now; slow work (phone notifications ...) goes on after it, without holding his session. */
function finish_response(): void {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
    elseif (function_exists('litespeed_finish_request')) @litespeed_finish_request();
}
function json_out(array $data, int $code = 200): void {
    $j = json_encode($data, JSON_UNESCAPED_UNICODE); if (strlen((string)$j) > 1000) gz_start();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo $j;
    exit;
}

function json_input(): array {
    $d = json_decode(file_get_contents('php://input') ?: '', true);
    return is_array($d) ? $d : [];
}

function require_login(array $roles, bool $api = false): array {
    if (bk_capturing() && !empty($GLOBALS['__bk_me'])) return $GLOBALS['__bk_me'];   // the backup runs the report pages as the super admin of the event
    $u = current_user();
    // After the nightly reset the old session of a reset role ends (the password changed)
    // (a password-protected user keeps the session: that password is never reset)
    if ($u && in_array($u['role'], RESET_ROLES, true) && ($u['slot'] ?? '') < reset_slot() && !pw_is_locked((int)$u['id'])) { unset($_SESSION['user']); $u = null; }
    // a user of an event that is not active any more is logged out (the main admin can still enter any event)
    if ($u && empty($u['via_main'])) { $er = event_row((int)($u['event_id'] ?? 0)); if (!$er || !(int)$er['is_active']) { unset($_SESSION['user']); $u = null; } }
    // a user switched OFF by an admin (Users page) is logged out at his next click - an old session does not keep working
    if ($u && empty($u['via_main']) && !empty($u['id'])) {
        $ia = db()->prepare('SELECT u.is_active, s.is_active AS stall_active FROM users u LEFT JOIN stalls s ON s.id = u.stall_id WHERE u.id = ?'); $ia->execute([(int)$u['id']]); $iaV = $ia->fetch();
        if ($iaV && !(int)$iaV['is_active']) { unset($_SESSION['user']); $u = null; }
        elseif ($iaV && $iaV['stall_active'] !== null && !(int)$iaV['stall_active']) { unset($_SESSION['user']); $u = null; if (!$api) flash(t('stall.off_login'), 'error'); }   // the whole stall was switched OFF (Stalls page)
    }
    if (!$u) {
        if ($api) json_out(['ok' => false, 'error' => t('err.session_expired')], 401);
        redirect('login.php');
    }
    if (!in_array($u['role'], $roles, true)) {
        if ($api) json_out(['ok' => false, 'error' => t('err.access_denied')], 403);
        redirect(home_for($u['role']));
    }
    if (!cash_role_on()) {   // Cash Collection switched OFF: the cash person cannot work and the cash pages are closed for everybody
        if ($u['role'] === 'cash') { unset($_SESSION['user']); if ($api) json_out(['ok' => false, 'error' => t('err.session_expired')], 401); flash(t('cr.off_login'), 'error'); redirect('login.php'); }
        if (PHP_SAPI !== 'cli' && strpos(str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '')), '/cash/') !== false) {
            if ($api) json_out(['ok' => false, 'error' => t('err.access_denied')], 403);
            flash(t('cr.off_page'), 'error'); redirect(home_for($u['role']));
        }
    }
    $srvOn = $u['role'] === 'seller' ? seller_role_on((int)($u['stall_id'] ?? 0), function_exists('user_category') ? (string)user_category((int)$u['id']) : '') : seller_role_on();
    if (!$srvOn) {   // Serving switched OFF (for the seller's stall + category): the seller cannot work (login refused, session closed) and the seller pages are closed
        if ($u['role'] === 'seller') { unset($_SESSION['user']); if ($api) json_out(['ok' => false, 'error' => t('err.session_expired')], 401); flash(t('sro.off_login'), 'error'); redirect('login.php'); }
        if (PHP_SAPI !== 'cli' && strpos(str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '')), '/sales/') !== false) {
            if ($api) json_out(['ok' => false, 'error' => t('err.access_denied')], 403);
            flash(t('sro.off_page'), 'error'); redirect(home_for($u['role']));
        }
    }
    if (!empty($u['via_main']) && PHP_SAPI !== 'cli') {   // a main login: switched off => out; staff => only the ticked pages
        if (!main_ctx()['active']) { unset($_SESSION['main'], $_SESSION['main_ev']); if ($api) json_out(['ok' => false, 'error' => t('err.session_expired')], 401); redirect('main/login.php'); }
        if (!main_page_allowed()) {
            if ($api) json_out(['ok' => false, 'error' => t('err.access_denied')], 403);
            $t0 = (int)($_SESSION['main_deny_t'] ?? 0); $n = (int)($_SESSION['main_deny_n'] ?? 0);   // safety net: a long chain of denials in 3 s = a redirect loop
            if (time() - $t0 > 3) { $_SESSION['main_deny_t'] = time(); $n = 0; }
            $_SESSION['main_deny_n'] = ++$n;
            flash(t('mp.denied'), 'error'); redirect($n >= 12 ? 'main/index.php' : main_first_page());
        }
    }
    if (function_exists('stock_rollover')) stock_rollover();
    if (function_exists('gdr_run')) gdr_run(business_date());
    if (function_exists('gdr_zero_run')) gdr_zero_run(business_date());   // time 2 of the Godown reset passed: leftover stall stock goes back to the godown   // new business day: stock of items that are not carried forward starts again
    return $u;
}

/**
 * The stall a stall page works on: a stall admin's own stall, or (for the super admin) the stall chosen with ?stall=ID (remembered in the session).
 * $foodOnly: pages that make no sense for a book stall (users, orders report).
 */
/** The stall whose menu is meant on this request: set by stall_ctx() (a super admin looking at a stall), else the stall of the logged-in cashier / serving / stall admin, else 0 (= only the Super Admin's menu). */
function menu_ctx_stall(?int $set = null): int {
    static $o = null;
    if ($set !== null) { $o = $set; return $set; }
    if ($o !== null) return $o;
    $u = function_exists('current_user') ? current_user() : null;
    return ($u && in_array($u['role'] ?? '', ['user', 'seller', 'stall_admin', 'waiter'], true)) ? (int)($u['stall_id'] ?? 0) : 0;
}
function stall_ctx(array $me, bool $foodOnly = false): array {
    $pdo = db();
    if ($me['role'] === 'stall_admin') $id = (int)$me['stall_id'];
    else {
        if (isset($_GET['stall'])) $_SESSION['sel_stall'] = (int)$_GET['stall'];
        $id = (int)($_SESSION['sel_stall'] ?? 0);
    }
    $st = $pdo->prepare('SELECT * FROM stalls WHERE id = ? AND event_id = ?'); $st->execute([$id, ev()]);
    $stall = $st->fetch();
    if (!$stall && $me['role'] === 'super_admin') {   // no stall chosen yet: open the first stall (a food stall when the page needs one)
        $q = $pdo->prepare('SELECT * FROM stalls WHERE event_id = ? ' . ($foodOnly ? "AND type = 'food' " : '') . 'ORDER BY is_active DESC, id LIMIT 1'); $q->execute([ev()]);
        $stall = $q->fetch();
        if ($stall) $_SESSION['sel_stall'] = (int)$stall['id'];
    }
    if (!$stall) { if ($me['role'] === 'super_admin') redirect(page_can('stalls') ? 'super/stalls.php' : 'main/index.php'); redirect('login.php'); }
    menu_ctx_stall((int)$stall['id']); $GLOBALS['CUR_SID'] = (int)$stall['id'];
    stall_rows_ensure((int)$stall['id']);
    if ($foodOnly && $stall['type'] !== 'food') redirect(!page_can('stock') ? 'main/index.php' : 'stall/stock.php' . ($me['role'] === 'super_admin' ? '?stall=' . (int)$stall['id'] : ''));
    return $stall;
}

// ---- CSRF ----
function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(24));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">'; }
function csrf_verify(): void {
    $t = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($t) || !hash_equals($_SESSION['csrf'] ?? '', $t)) {
        if (isset($_SERVER['HTTP_X_CSRF_TOKEN'])) {
            json_out(['ok' => false, 'error' => t('err.csrf')], 419);
        }
        http_response_code(419);
        exit(t('err.csrf'));
    }
}

// ---- Flash messages ----
function flash(string $msg, string $type = 'success'): void { $_SESSION['flash'][] = [$type, $msg]; }
function take_flash(): array { $f = $_SESSION['flash'] ?? []; unset($_SESSION['flash']); return $f; }

// ---- Formatting ----
function trim_num(string $s): string { return strpos($s, '.') === false ? $s : rtrim(rtrim($s, '0'), '.'); }
/** amount with the currency of the open page (a stall works with the currency of its country); $sid = the stall the amount belongs to, on pages that show several stalls */
function money($n, int $sid = 0): string { return cur_pre(cur_sym($sid)) . number_format((float)$n, 2); }
/** the Book section (Satsang Sahitya Store) does not use item weight anywhere */
/** the label of a stall type: in the Book section (Satsang Sahitya Store) every stall is a Book Stall (its DB type is 'food') */
function stall_type_t(string $type): string { return t((function_exists('section_ready') && section_ready() && function_exists('is_book') && is_book() && $type === 'food') ? 'stall.type_book' : 'stall.type_' . $type); }
function wt_on(): bool { return !(function_exists('section_ready') && section_ready() && function_exists('is_book') && is_book()); }
function weight_fmt($g): string {
    $g = (float)$g;
    return $g >= 1000 ? trim_num(number_format($g / 1000, 3, '.', '')) . ' kg' : trim_num(number_format($g, 2, '.', '')) . ' g';
}

// ---- Order ID: 6 chars, CAPITAL letters + digits (any mix, 36^6 = 2,176,782,336 codes). Unique INSIDE one event: another event may use the same code. ----
// (orders of the old format - small letters too - stay valid and are still found.)
/* One press = one job. The page sends a random id (rid) with an order / delivery and sends the SAME id again when the answer was lost (weak network, rush hours).
 * The finished ones are kept in the login's session; a session handles one request at a time, so a repeat always waits for the first one and then finds it here. */
function rid_clean($r): string { return is_string($r) && preg_match('/^[a-z0-9-]{8,40}$/', $r) ? $r : ''; }
function rid_done(string $kind, string $rid, string $what): int { $d = $rid !== '' ? ($_SESSION['rids'][$kind . ':' . $rid] ?? null) : null; return $d && $d[0] === md5($what) ? (int)$d[1] : 0; }
function rid_save(string $kind, string $rid, string $what, int $orderId): void {
    if ($rid === '') return;
    $_SESSION['rids'][$kind . ':' . $rid] = [md5($what), $orderId]; $_SESSION['rids'] = array_slice($_SESSION['rids'], -40, null, true);
}
function valid_order_code(string $c): bool { return (bool)preg_match('/^[A-Z0-9]{6}$/', $c); }
/** Does the orders table keep an event_id (upgrade_37.sql)? Then the code is unique per event; before it, per whole database. */
function orders_ev_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM orders LIKE 'event_id'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** SQL part: the order alias belongs to this event (through its stall) - used by every lookup by code so two events never mix */
function order_event_sql(string $alias = 'o'): string { return "$alias.stall_id IN (SELECT id FROM stalls WHERE event_id = " . (int)ev() . ')'; }
function order_code_exists(PDO $pdo, string $code): bool {
    $st = $pdo->prepare('SELECT 1 FROM orders o WHERE o.order_code = ? AND ' . order_event_sql() . ' LIMIT 1'); // order_code column case-sensitive (utf8mb4_bin); only this event counts
    $st->execute([$code]);
    return (bool)$st->fetchColumn();
}
function gen_order_code(PDO $pdo): string {
    $all = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    do {
        $code = '';
        for ($i = 0; $i < 6; $i++) $code .= $all[random_int(0, 35)];
    } while (order_code_exists($pdo, $code));
    return $code;
}

// works even when mbstring is not installed
function str_len(string $s): int { return function_exists("mb_strlen") ? mb_strlen($s, "UTF-8") : (int)preg_match_all("/./su", $s); }

maybe_reset_passwords();
require_once __DIR__ . '/notify_rounds.php'; try { rounds_push_lazy(); } catch (Throwable $e) {}   // 15-minutes-before-round notification   // nightly password reset (see includes/pwreset.php)

/** The number shown for a record (stock order, return, damage request, bhet, audit): 1, 2, 3 ... inside its own event, in the order they were made.
 *  The database id keeps counting over all events, so it is never shown. $table: stock_orders | stock_returns | damage_returns | bhet_records | audits */
function seq_no(string $table, int $id): int {
    static $m = [];
    if ($table === 'godown_bhet_records') {   // numbered inside its own event (the table holds the event id itself)
        if (!isset($m[$table])) { $m[$table] = []; $n = []; try { foreach (db()->query('SELECT id, event_id FROM godown_bhet_records ORDER BY id')->fetchAll() as $r) $m[$table][(int)$r['id']] = $n[$r['event_id']] = ($n[$r['event_id']] ?? 0) + 1; } catch (Throwable $e) { return $id; } }
        return $m[$table][$id] ?? $id;
    }
    if (!in_array($table, ['stock_orders', 'stock_returns', 'damage_returns', 'bhet_records', 'audits'], true)) return $id;
    for ($try = 0; $try < 2; $try++) {
        if (!isset($m[$table])) {
            $m[$table] = []; $n = [];
            try { foreach (db()->query("SELECT t.id, s.event_id FROM `$table` t JOIN stalls s ON s.id = t.stall_id ORDER BY t.id")->fetchAll() as $r) $m[$table][(int)$r['id']] = $n[$r['event_id']] = ($n[$r['event_id']] ?? 0) + 1; }
            catch (Throwable $e) { return $id; }
        }
        if (isset($m[$table][$id])) return $m[$table][$id];
        unset($m[$table]);   // a record made a moment ago: load the list again
    }
    return $id;
}
