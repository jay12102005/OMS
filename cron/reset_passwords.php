<?php
// Optional: run from a real cron job at 2 AM  ->  0 2 * * * php /path/to/oms/cron/reset_passwords.php
// (The system also does the reset by itself on the first request after the reset time, so this is only a backup.)
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../includes/bootstrap.php';
foreach (db()->query('SELECT id FROM events WHERE is_active = 1')->fetchAll(PDO::FETCH_COLUMN) as $eid) { $GLOBALS['__ev_override'] = (int)$eid; maybe_reset_passwords(); }
echo "ok\n";
