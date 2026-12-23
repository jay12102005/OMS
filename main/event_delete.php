<?php
// Delete an event, step by step (JSON). Only the owner of the main panel.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/main_ui.php';
require_once __DIR__ . '/../includes/event_delete.php';
require_once __DIR__ . '/../includes/mailer.php';
require_once __DIR__ . '/../includes/event_backup.php';
require_once __DIR__ . '/../includes/report_ir.php';
require_once __DIR__ . '/../includes/backup_reports.php';
require_once __DIR__ . '/../includes/backup_fmt.php';
@set_time_limit(180);
if (!is_main_admin() || !main_is_owner() || !main_ctx()['active']) json_out(['ok' => false, 'error' => t('err.access_denied')], 403);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['ok' => false, 'error' => 'POST'], 405);
if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) json_out(['ok' => false, 'error' => t('err.session_expired')], 400);
$me = $_SESSION['main']; $mid = (int)$me['id']; $pdo = db();
$a = (string)($_POST['action'] ?? ''); $id = (int)($_POST['event'] ?? 0);
$now = time(); $S = &$_SESSION['evdel'];
$fail = fn(string $m, array $x = []) => json_out(['ok' => false, 'error' => $m] + $x);
$ev = $id ? event_row($id) : null;
$ev_ok = function () use (&$ev, $fail) {
    if (!$ev) $fail(t('main.err_event'));
    if ((int)$ev['is_active']) $fail(t('evdel.err_active'));
};

if ($a === 'start') {
    $ev_ok(); $S = ['event' => $id, 'stage' => 'start', 'exp' => $now + 1800];
    json_out(['ok' => true, 'name' => $ev['name']]);
}
// every later step belongs to the event started above
if (empty($S) || (int)($S['event'] ?? 0) !== $id || ($S['exp'] ?? 0) < $now) { $S = null; $fail(t('evdel.err_expired')); }
$ev_ok();

if ($a === 'next' || $a === 'resend') {
    $emailTo = main_email($mid);
    if ($a === 'next') {
        if (($_SESSION['evdel_lock'] ?? 0) > $now) $fail(t('evdel.err_locked'));
        $p1 = (string)($_POST['pw1'] ?? ''); $p2 = (string)($_POST['pw2'] ?? '');
        if ($p1 === '' || $p1 !== $p2) $fail(t('evdel.err_mismatch'));
        if (!main_pw_ok($mid, $p1)) {
            $_SESSION['evdel_fail'] = (int)($_SESSION['evdel_fail'] ?? 0) + 1;
            if ($_SESSION['evdel_fail'] >= 5) { $_SESSION['evdel_lock'] = $now + 900; $_SESSION['evdel_fail'] = 0; $fail(t('evdel.err_locked')); }
            $fail(t('main.err_current'));
        }
        $_SESSION['evdel_fail'] = 0;
        // the backup first: no backup mail => nothing is deleted
        $slug = trim(preg_replace('/[^A-Za-z0-9]+/', '-', $ev['name']), '-') ?: 'event'; $stamp = date('Ymd-His');
        // one folder per section: "Food stall" (the event) and "Book stall" (its Book twin); each has the full data of that section and every Super Admin report of it
        $sections = ['Food stall' => $id]; $twin = book_twin_of($id); if ($twin > 0) $sections['Book stall'] = $twin;
        $all = [];
        if ($twin < 1) $all['Book stall/README.txt'] = ['text/plain', "This event has no Book stall section, so there is no Book stall data.\n"];   // the zip always has both folders
        foreach ($sections as $folder => $eid) {
            $en = (string)(event_row($eid)['name'] ?? $ev['name']);
            $x = evb_xlsx($eid, $en); $pdf = evb_pdf($eid, $en);
            if ($x === '') $fail(t('exp.err_zip'));
            $files = ["event-$slug-$stamp.xlsx" => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', file_get_contents($x)], "event-$slug-$stamp.pdf" => ['application/pdf', $pdf]]
                + bk_format_files($eid, "$slug-$stamp") + ir_backup_files($eid, "$slug-$stamp") + bk_report_files($eid, "$slug-$stamp");
            @unlink($x);
            foreach ($files as $fn => $v) $all["$folder/$fn"] = $v;
        }
        $err = send_mail($emailTo, '[OMS] Backup of event "' . $ev['name'] . '" (before deletion)',
            "One zip file is attached with the full backup of the event \"" . $ev['name'] . "\":\nTwo folders: \"Food stall\" and \"Book stall\". Each has:\n- event-....xlsx / .pdf: every table of that section\n- stall-report, cash-report, cash-tally (Excel + PDF): the whole date range first, then every date that has data\n- fund-report, direct-collection, damage-approvals, bhet-records, stock-items (Excel + PDF): everything of the section.\n(PDF shows English / Latin text only; Excel has everything.)\nMade on " . date('d-m-Y H:i') . " because deletion of this event was started.\n\nKeep them safe: after the deletion this data cannot be brought back.",
            ir_zip_attach("event-backup-$slug-$stamp.zip", $all));
        if ($err !== '') { error_log('[OMS event delete backup mail] ' . $err); $fail(t('evdel.err_mail') . ' (' . $err . ')'); }
        $S['stage'] = 'pw';
    } elseif (($S['stage'] ?? '') !== 'mailed' && ($S['stage'] ?? '') !== 'code_ok') $fail(t('evdel.err_expired'));
    elseif (($S['sent'] ?? 0) > $now - 60) $fail(t('evdel.err_wait'));
    $code = evdel_code();
    $err = send_mail($emailTo, '[OMS] Verification code to delete event "' . $ev['name'] . '"',
        "Your verification code: $code\n\nEnter it (exactly as written, small and capital letters matter) to confirm the deletion of the event \"" . $ev['name'] . "\". It is valid for 15 minutes.\nIf you did not start this, ignore this mail and nothing will be deleted.");
    if ($err !== '') { error_log('[OMS event delete code mail] ' . $err); $fail(t('evdel.err_mail') . ' (' . $err . ')'); }
    $S['stage'] = 'mailed'; $S['hash'] = password_hash($code, PASSWORD_DEFAULT); $S['code_exp'] = $now + 900; $S['tries'] = 0; $S['sent'] = $now; $S['exp'] = $now + 1800;
    json_out(['ok' => true, 'email' => mask_email($emailTo)]);
}
if ($a === 'verify') {
    if (!in_array($S['stage'] ?? '', ['mailed', 'code_ok'], true)) $fail(t('evdel.err_expired'));   // (the code may be typed again after it was accepted)
    if (($S['stage'] ?? '') === 'code_ok') $S['stage'] = 'mailed';   // a changed code has to be checked again
    if (($S['code_exp'] ?? 0) < $now) { $S = null; $fail(t('evdel.err_code_exp')); }
    $code = (string)($_POST['code'] ?? '');
    if (strlen($code) === 8 && password_verify($code, (string)$S['hash'])) { $S['stage'] = 'code_ok'; json_out(['ok' => true]); }
    $S['tries'] = (int)($S['tries'] ?? 0) + 1;
    if ($S['tries'] >= 5) { $S = null; $fail(t('evdel.err_tries')); }
    $fail(t('evdel.err_code'));
}
if ($a === 'delete') {
    if (($S['stage'] ?? '') !== 'code_ok' || ($S['code_exp'] ?? 0) < $now) $fail(t('evdel.err_expired'));
    try { $n = evdel_purge($id); } catch (Throwable $e) { error_log('[OMS event delete] ' . $e->getMessage()); $fail(t('api.server') . ' (' . mb_substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 300) . ')'); }   // the real reason is shown (this page is for the owner only), so a hosting-only problem can be found
    $S = null; unset($_SESSION['main_ev']);
    flash(t('evdel.done', ['name' => $ev['name']]));
    json_out(['ok' => true, 'redirect' => url('main/index.php')]);
}
$fail('?');
