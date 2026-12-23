<?php
// Show an event's super admin password — only after the main admin types HIS OWN password again (JSON).
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/main_ui.php';
require_once __DIR__ . '/../includes/event_delete.php';
if (!is_main_admin() || !main_ctx()['active']) json_out(['ok' => false, 'error' => t('err.access_denied')], 403);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'POST'], 405);
if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) json_out(['ok' => false, 'error' => t('err.session_expired')], 400);
$now = time(); $mid = (int)$_SESSION['main']['id'];
if (($_SESSION['pwrev_lock'] ?? 0) > $now) json_out(['ok' => false, 'error' => t('evdel.err_locked')]);
if (!main_pw_ok($mid, (string)($_POST['pw'] ?? ''))) {
    $_SESSION['pwrev_fail'] = (int)($_SESSION['pwrev_fail'] ?? 0) + 1;
    if ($_SESSION['pwrev_fail'] >= 5) { $_SESSION['pwrev_lock'] = $now + 300; $_SESSION['pwrev_fail'] = 0; }
    json_out(['ok' => false, 'error' => t('evc.pw_wrong')]);
}
$_SESSION['pwrev_fail'] = 0;
$ev = event_row((int)($_POST['event'] ?? 0));
if (!$ev) json_out(['ok' => false, 'error' => t('main.err_event')]);
json_out(['ok' => true, 'pw' => (string)($ev['admin_password'] ?? '')]);
