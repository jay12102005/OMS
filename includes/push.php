<?php
/** Web Push (phone / browser notifications), no outside library: VAPID (RFC 8292) + message encryption aes128gcm (RFC 8291) with PHP's openssl + curl.
 *  A device allows notifications once (push.js); the server then sends a small encrypted message to the push service of that browser. Needs HTTPS. */
function push_ready(): bool {
    static $r = null;
    if ($r === null) { try { db()->query('SELECT 1 FROM push_subscriptions LIMIT 1'); db()->query('SELECT 1 FROM push_config LIMIT 1'); $r = function_exists('openssl_pkey_derive') && function_exists('curl_init'); } catch (Throwable $e) { $r = false; } }
    return $r;
}
function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64u_dec(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }
/** a new P-256 key. On some servers (XAMPP / Windows) PHP cannot find openssl.cnf and openssl_pkey_new() fails: then it is tried again with the small config file that comes with the app. */
function push_new_key() {
    $o = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
    $k = @openssl_pkey_new($o);
    if (!$k) { $o['config'] = __DIR__ . '/openssl_min.cnf'; $k = @openssl_pkey_new($o); }
    return $k ?: null;
}
function push_export_key($k): string {
    $pem = '';
    if (!@openssl_pkey_export($k, $pem)) { $pem = ''; @openssl_pkey_export($k, $pem, null, ['config' => __DIR__ . '/openssl_min.cnf']); }
    return (string)$pem;
}
/** raw uncompressed EC public key (65 bytes) of a private key resource */
function push_raw_pub($key): string { $d = openssl_pkey_get_details($key)['ec']; return "\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT); }
/** The server's VAPID key pair (made once, kept in the database). ['public' => base64url raw key, 'pem' => private key] */
function push_vapid(): ?array {
    static $v = null;
    if ($v !== null) return $v ?: null;
    try {
        $r = db()->query('SELECT public_key, private_pem FROM push_config WHERE id = 1')->fetch();
        if (!$r) {
            $k = push_new_key();
            if (!$k) { $v = false; return null; }
            $pem = push_export_key($k); if ($pem === '') { $v = false; return null; }
            db()->prepare('INSERT IGNORE INTO push_config (id, public_key, private_pem) VALUES (1,?,?)')->execute([b64u(push_raw_pub($k)), $pem]);
            $r = db()->query('SELECT public_key, private_pem FROM push_config WHERE id = 1')->fetch();
        }
        $v = ['public' => $r['public_key'], 'pem' => $r['private_pem']];
    } catch (Throwable $e) { $v = false; return null; }
    return $v;
}
/** DER ECDSA signature -> raw R||S (64 bytes) */
function push_der_to_raw(string $der): string {
    $o = 2; if (ord($der[1]) & 0x80) $o += ord($der[1]) & 0x7f;
    $rl = ord($der[$o + 1]); $r = substr($der, $o + 2, $rl); $o += 2 + $rl;
    $sl = ord($der[$o + 1]); $s = substr($der, $o + 2, $sl);
    return str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT) . str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT);
}
function push_vapid_header(string $endpoint): ?string {
    $v = push_vapid(); if (!$v) return null;
    $p = parse_url($endpoint); if (empty($p['scheme']) || empty($p['host'])) return null;
    $aud = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    $host = preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? 'localhost'); if (strpos($host, '.') === false) $host = 'example.com';
    $in = b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])) . '.' . b64u(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => 'mailto:admin@' . $host]));
    if (!openssl_sign($in, $der, $v['pem'], OPENSSL_ALGO_SHA256)) return null;
    return 'vapid t=' . $in . '.' . b64u(push_der_to_raw($der)) . ', k=' . $v['public'];
}
/** aes128gcm encrypted body (RFC 8291) for one subscription */
function push_encrypt(string $payload, string $uaPubRaw, string $authSecret): ?string {
    if (strlen($uaPubRaw) !== 65 || strlen($authSecret) < 12) return null;
    $spki = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $uaPubRaw;
    $uaKey = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n");
    $as = push_new_key();
    if (!$uaKey || !$as) return null;
    $asPub = push_raw_pub($as);
    $secret = openssl_pkey_derive($uaKey, $as, 32); if ($secret === false) return null;
    $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\0" . $uaPubRaw . $asPub, $authSecret);
    $salt = random_bytes(16);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
    if ($ct === false) return null;
    return $salt . pack('N', 4096) . chr(65) . $asPub . $ct . $tag;
}
/** Sends one message. Returns the HTTP status (201 = accepted, 404/410 = this device is gone), 0 = could not send */
function push_send_one(array $sub, array $msg): int {
    $body = push_encrypt(json_encode($msg, JSON_UNESCAPED_UNICODE), b64u_dec($sub['p256dh']), b64u_dec($sub['auth']));
    $auth = push_vapid_header($sub['endpoint']);
    if ($body === null || $auth === null) return 0;
    $h = strtolower((string)parse_url((string)$sub['endpoint'], PHP_URL_HOST));   // only the real browser push services (also for subscriptions saved earlier)
    if (!preg_match('/(^|\.)(googleapis\.com|mozilla\.com|windows\.com|apple\.com|microsoft\.com)$/', $h)) return 0;
    $ch = curl_init($sub['endpoint']);
    curl_setopt_array($ch, [CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: 3600', 'Urgency: high', 'Authorization: ' . $auth]]);
    curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return $code;
}
/** Sends $msg ['title','body','url','tag'] to every device of these users; devices that are gone are removed. Returns how many were accepted. */
function push_to_users(array $userIds, array $msg): int {
    $userIds = array_values(array_unique(array_map('intval', $userIds)));
    if (!$userIds || !push_ready()) return 0;
    $pdo = db(); $ok = 0;
    $st = $pdo->prepare('SELECT * FROM push_subscriptions WHERE user_id IN (' . implode(',', array_fill(0, count($userIds), '?')) . ')'); $st->execute($userIds);
    foreach ($st->fetchAll() as $s) {
        $c = push_send_one($s, $msg);
        if ($c >= 200 && $c < 300) $ok++;
        elseif ($c === 404 || $c === 410) $pdo->prepare('DELETE FROM push_subscriptions WHERE id = ?')->execute([(int)$s['id']]);
    }
    return $ok;
}
/** Same as push_to_users but after the page has been sent to the browser (nobody waits for the push services) */
function push_to_users_later(array $userIds, array $msg): void {
    if (!$userIds || !push_ready()) return;
    register_shutdown_function(function () use ($userIds, $msg) {
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        try { push_to_users($userIds, $msg); } catch (Throwable $e) { error_log('[OMS push] ' . $e->getMessage()); }
    });
}
