<?php
// Optional cron job (every minute) so the "round starting soon" notification goes even when nobody has the app open:
//   * * * * *  curl -s "https://YOUR-SITE/cron_notify.php?key=KEY" > /dev/null      (the KEY is shown on Settings > Cash Collection)
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/notify_rounds.php';
header('Content-Type: text/plain');
if (!hash_equals(round_push_cron_key(), (string)($_GET['key'] ?? ''))) { http_response_code(403); exit('forbidden'); }
echo 'ok ' . rounds_push_due();
