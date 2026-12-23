<?php
// Notification devices: a logged-in Stall Admin, Godown Admin or Super Admin saves or removes the browser/phone that allowed notifications.
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/push.php';
$me = require_login(['stall_admin', 'stock', 'super_admin', 'tech'], true);
if (!push_ready() || !push_vapid()) json_out(['ok' => false, 'error' => 'push'], 503);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => true, 'key' => push_vapid()['public']]);
csrf_verify();
$d = json_input(); $ep = (string)($d['endpoint'] ?? '');
if (!preg_match('#^https://#', $ep) || strlen($ep) > 1000) json_out(['ok' => false], 422);
$epHost = strtolower((string)parse_url($ep, PHP_URL_HOST));   // only the real browser push services (the server later posts to this address)
if (!preg_match('/(^|\.)(googleapis\.com|mozilla\.com|windows\.com|apple\.com|microsoft\.com)$/', $epHost)) json_out(['ok' => false], 422);
$h = hash('sha256', $ep);
if (($d['action'] ?? '') === 'has') { $q = db()->prepare('SELECT 1 FROM push_subscriptions WHERE endpoint_hash = ? AND user_id = ?'); $q->execute([$h, (int)$me['id']]); json_out(['ok' => true, 'has' => (bool)$q->fetchColumn()]); }
if (($d['action'] ?? '') === 'unsubscribe') { db()->prepare('DELETE FROM push_subscriptions WHERE endpoint_hash = ? AND user_id = ?')->execute([$h, (int)$me['id']]); json_out(['ok' => true]); }
$p = (string)($d['p256dh'] ?? ''); $a = (string)($d['auth'] ?? '');
if (strlen(b64u_dec($p)) !== 65 || strlen(b64u_dec($a)) < 12) json_out(['ok' => false], 422);
db()->prepare('INSERT INTO push_subscriptions (user_id, endpoint_hash, endpoint, p256dh, auth) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), endpoint = VALUES(endpoint), p256dh = VALUES(p256dh), auth = VALUES(auth)')
    ->execute([(int)$me['id'], $h, $ep, $p, $a]);
json_out(['ok' => true]);
