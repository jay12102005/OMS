<?php
/** Security helpers: HTTPS detection, response headers, login brute-force limit (table login_attempts, upgrade.sql section 73; without the table nothing is limited) */
function sec_https(): bool {
    return (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https' || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
}
function sec_local(): bool { return in_array(strtolower((string)($_SERVER['SERVER_NAME'] ?? '')), ['localhost', '127.0.0.1', '::1'], true); }
/** headers that never change how a page works: no sniffing, no framing by other sites, camera only for this site (barcode scanning), no leaking of URLs */
function sec_headers(): void {
    if (headers_sent()) return;
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(self), microphone=(), geolocation=(), payment=(), usb=()');
    header("Content-Security-Policy: frame-ancestors 'self'; base-uri 'self'; object-src 'none'; form-action 'self'");
    if (sec_https()) header('Strict-Transport-Security: max-age=15552000');
}
const LOGIN_MAX_USER = 8;     // wrong passwords for one username ...
const LOGIN_MAX_IP   = 60;    // ... or from one address (many people share one Wi-Fi at an event, so this is high) ...
const LOGIN_WINDOW   = 600;   // ... within 10 minutes: login is refused for the rest of the 10 minutes
function login_log_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = (bool)db()->query("SHOW TABLES LIKE 'login_attempts'")->fetchColumn(); } catch (Throwable $e) { $r = false; } }
    return $r;
}
function login_ip(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45); }
/** seconds the visitor still has to wait (0 = allowed) */
function login_lock_wait(string $scope, string $uname): int {
    if (!login_log_ready()) return 0;
    try {
        $u = strtoupper(mb_substr(trim($uname), 0, 80)); $w = 0; $pdo = db();
        $c = $pdo->prepare('SELECT COUNT(*) n, TIMESTAMPDIFF(SECOND, MAX(created_at), NOW()) age FROM login_attempts WHERE scope = ? AND uname = ? AND ok = 0 AND created_at > DATE_SUB(NOW(), INTERVAL ' . LOGIN_WINDOW . ' SECOND)');
        $c->execute([$scope, $u]); $r = $c->fetch(); if ((int)$r['n'] >= LOGIN_MAX_USER) $w = max($w, LOGIN_WINDOW - (int)$r['age']);
        $ip = login_ip(); if ($ip !== '') { $c = $pdo->prepare('SELECT COUNT(*) n, TIMESTAMPDIFF(SECOND, MAX(created_at), NOW()) age FROM login_attempts WHERE ip = ? AND ok = 0 AND created_at > DATE_SUB(NOW(), INTERVAL ' . LOGIN_WINDOW . ' SECOND)');
            $c->execute([$ip]); $r = $c->fetch(); if ((int)$r['n'] >= LOGIN_MAX_IP) $w = max($w, LOGIN_WINDOW - (int)$r['age']); }
        return max(0, $w);
    } catch (Throwable $e) { return 0; }
}
function login_fail(string $scope, string $uname): void {
    if (!login_log_ready()) return;
    try {
        db()->prepare('INSERT INTO login_attempts (scope, uname, ip, ok) VALUES (?,?,?,0)')->execute([$scope, strtoupper(mb_substr(trim($uname), 0, 80)), login_ip()]);
        if (random_int(1, 50) === 1) db()->exec('DELETE FROM login_attempts WHERE created_at < DATE_SUB(NOW(), INTERVAL 14 DAY)');
    } catch (Throwable $e) { /* never blocks a login */ }
}
/** a right password clears the failures of that username */
function login_ok(string $scope, string $uname): void {
    if (!login_log_ready()) return;
    try { db()->prepare('DELETE FROM login_attempts WHERE scope = ? AND uname = ?')->execute([$scope, strtoupper(mb_substr(trim($uname), 0, 80))]); } catch (Throwable $e) { }
}
function login_locked_msg(int $sec): string { return t('login.locked', ['min' => max(1, (int)ceil($sec / 60))]); }
