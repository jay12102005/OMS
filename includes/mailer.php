<?php
/**
 * Sends an e-mail with attachments. Uses PHP mail() by default; for a reliable delivery put an SMTP account in config.php:
 *   define('SMTP_HOST', 'smtp.gmail.com'); define('SMTP_PORT', 587); define('SMTP_SECURE', 'tls');   // 'tls' (STARTTLS), 'ssl' or ''
 *   define('SMTP_USER', 'you@gmail.com'); define('SMTP_PASS', 'app password'); define('MAIL_FROM', 'you@gmail.com');
 * Returns '' on success, else a short error text.
 */
/** Mail settings: saved in the database (main panel > E-mail setup, they move with the database to any host); config.php constants are the fallback */
function mail_cfg(): array {
    static $c = null;
    if ($c === null) {
        $d = [];
        try { foreach (db()->query("SELECT k, v FROM app_settings WHERE k LIKE 'mail\\_%'")->fetchAll() as $r) $d[$r['k']] = (string)$r['v']; } catch (Throwable $e) {}
        $k = fn($db, $const, $def = '') => ($d[$db] ?? '') !== '' ? $d[$db] : (defined($const) ? (string)constant($const) : $def);
        $c = ['host' => $k('mail_host', 'SMTP_HOST'), 'port' => (int)$k('mail_port', 'SMTP_PORT', '0'), 'secure' => strtolower($k('mail_secure', 'SMTP_SECURE')),
              'user' => $k('mail_user', 'SMTP_USER'), 'pass' => $k('mail_pass', 'SMTP_PASS'), 'from' => $k('mail_from', 'MAIL_FROM')];
    }
    return $c;
}
function mail_from(): string {
    $c = mail_cfg();
    if ($c['from'] !== '') return $c['from'];
    if (filter_var($c['user'], FILTER_VALIDATE_EMAIL)) return $c['user'];
    $h = preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    return 'noreply@' . ($h !== '' && strpos($h, '.') !== false ? $h : 'localhost.localdomain');
}
/** $attach: [filename => [mime, bytes]] */
function send_mail(string $to, string $subject, string $text, array $attach = []): string {
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return 'bad address';
    $from = mail_from(); $fromName = '=?UTF-8?B?' . base64_encode((defined('APP_NAME') ? APP_NAME : 'OMS')) . '?=';
    $subj = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $b = '=_oms_' . bin2hex(random_bytes(8));
    $h = "From: $fromName <$from>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"$b\"";
    $body = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text)) . "\r\n";
    foreach ($attach as $name => [$mime, $bytes]) {
        $n = preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
        $body .= "--$b\r\nContent-Type: $mime; name=\"$n\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"$n\"\r\n\r\n" . chunk_split(base64_encode($bytes)) . "\r\n";
    }
    $body .= "--$b--\r\n";
    if (mail_cfg()['host'] !== '') return smtp_deliver($from, $to, "To: $to\r\nSubject: $subj\r\nDate: " . date('r') . "\r\n$h\r\n\r\n$body");
    return @mail($to, $subj, $body, $h) ? '' : 'mail() failed';
}
function smtp_deliver(string $from, string $to, string $raw): string {
    $c = mail_cfg(); $secure = $c['secure']; $port = $c['port'] ?: ($secure === 'ssl' ? 465 : 587);
    $fp = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : 'tcp://') . $c['host'] . ':' . $port, $en, $es, 20);
    if (!$fp) return "SMTP connect failed ($es)";
    stream_set_timeout($fp, 30);
    $rd = function () use ($fp) { $o = ''; while (($l = fgets($fp, 1024)) !== false) { $o .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; } return $o; };
    $cmd = function (string $c, string $ok) use ($fp, $rd) { if ($c !== '') fwrite($fp, $c . "\r\n"); $r = $rd(); return strpos($r, $ok) === 0 ? '' : trim($r); };
    try {
        if ($e = $cmd('', '220')) return "SMTP: $e";
        $ehlo = 'EHLO ' . (preg_replace('/[^A-Za-z0-9.-]/', '', (string)($_SERVER['SERVER_NAME'] ?? 'localhost')) ?: 'localhost');
        if ($e = $cmd($ehlo, '250')) return "SMTP: $e";
        if ($secure === 'tls') {
            if ($e = $cmd('STARTTLS', '220')) return "SMTP: $e";
            if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) return 'SMTP: TLS failed';
            if ($e = $cmd($ehlo, '250')) return "SMTP: $e";
        }
        if ($c['user'] !== '') {
            if ($e = $cmd('AUTH LOGIN', '334')) return "SMTP: $e";
            if ($e = $cmd(base64_encode($c['user']), '334')) return "SMTP: $e";
            if ($e = $cmd(base64_encode($c['pass']), '235')) return "SMTP login: $e";
        }
        if ($e = $cmd("MAIL FROM:<$from>", '250')) return "SMTP: $e";
        if ($e = $cmd("RCPT TO:<$to>", '250')) return "SMTP: $e";
        if ($e = $cmd('DATA', '354')) return "SMTP: $e";
        $data = str_replace("\n", "\r\n", preg_replace('/^\./m', '..', str_replace("\r\n", "\n", $raw)));
        fwrite($fp, $data . "\r\n.\r\n");
        $resp = $rd(); if (strpos($resp, '250') !== 0) return 'SMTP: ' . (trim($resp) ?: 'no answer after the message');   // the server must confirm with 250
        $cmd('QUIT', '221');
    } finally { fclose($fp); }
    return '';
}
