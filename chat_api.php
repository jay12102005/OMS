<?php
// Live chat API (stall users, Technical person, Super Admin). Light: the session is released before the queries.
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/chat.php';
$me = require_login(CHAT_ROLES, true);
if (!chat_ready()) json_out(['ok' => false, 'error' => 'sql'], 503);
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($isPost) csrf_verify();
$d = $isPost ? json_input() : $_GET;
$me = ['id' => (int)$me['id'], 'username' => (string)$me['username'], 'role' => (string)$me['role'], 'stall_id' => (int)($me['stall_id'] ?? 0)];
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
$stalls = chat_stalls_for($me);
$action = (string)($d['action'] ?? 'poll');
$sid = (int)($d['stall'] ?? 0);
if ($sid === 0 && count($stalls) === 1) $sid = (int)array_key_first($stalls);
$out = ['ok' => true];
$dm = (int)($d['dm'] ?? 0);   // > 0: the PRIVATE thread of that stall admin (Super Admin <-> stall admin), 0: the stall group
if ($dm && !chat_dm_allowed($me, $dm, $stalls)) json_out(['ok' => false, 'error' => t('err.access_denied')], 403);

if ($action === 'send' && $dm) {
    $body = trim((string)($d['body'] ?? ''));
    if ($body === '' || str_len($body) > 1000) json_out(['ok' => false, 'error' => t('tc.err_msg')], 422);
    $adm = $me['role'] === 'stall_admin' ? (int)$me['stall_id'] : (int)(chat_dm_admins($stalls)[$dm]['stall'] ?? 0);
    chat_dm_post($me, $dm, $adm, $body);
    require_once __DIR__ . '/includes/push.php';
    if ($me['role'] === 'super_admin') $to = [$dm];
    else $to = array_map('intval', db()->query("SELECT id FROM users WHERE role = 'super_admin' AND is_active = 1")->fetchAll(PDO::FETCH_COLUMN));
    if ($to) push_to_users_later($to, ['title' => '🔒 ' . $me['username'], 'body' => mb_substr($body, 0, 120), 'url' => url($me['role'] === 'super_admin' ? 'index.php' : 'super/chat.php?dm=' . $me['id']), 'tag' => 'oms-dm-' . $dm]);
} elseif ($action === 'send') {
    if (!isset($stalls[$sid])) json_out(['ok' => false, 'error' => t('err.access_denied')], 403);
    $body = trim((string)($d['body'] ?? ''));
    if ($body === '' || str_len($body) > 1000) json_out(['ok' => false, 'error' => t('tc.err_msg')], 422);
    chat_post($me, $sid, $body);
    if ($me['role'] !== 'tech' && $me['role'] !== 'super_admin' && ($techs = chat_tech_ids($sid))) {   // a stall user wrote: the technical person(s) of the stall get a notification
        require_once __DIR__ . '/includes/push.php';
        push_to_users_later($techs, ['title' => '💬 ' . $stalls[$sid], 'body' => $me['username'] . ' (' . chat_role_label($me['role']) . '): ' . mb_substr($body, 0, 120), 'url' => url('tech/index.php?stall=' . $sid), 'tag' => 'oms-chat-' . $sid]);
    }
} elseif ($action === 'alarm') {
    if (!isset($stalls[$sid]) || $me['role'] === 'tech' || $me['role'] === 'super_admin') json_out(['ok' => false, 'error' => t('err.access_denied')], 403);
    if (!alarm_on($sid)) json_out(['ok' => false, 'error' => t('tc.alarm_is_off')], 409);   // switched OFF by the stall admin (a page that was open before)
    $q = db()->prepare('SELECT 1 FROM chat_alarms WHERE stall_id = ? AND user_id = ? AND created_at > (NOW() - INTERVAL 20 SECOND)'); $q->execute([$sid, $me['id']]);
    if ($q->fetchColumn()) json_out(['ok' => false, 'error' => t('tc.err_wait')], 429);
    $n = chat_raise_alarm($me, $sid, $stalls[$sid]);
    $out['techs'] = $n;
} elseif ($action === 'ack') {
    if ($me['role'] !== 'tech') json_out(['ok' => false, 'error' => t('err.access_denied')], 403);
    foreach (chat_open_alarms($me['id'], array_keys($stalls)) as $a) db()->prepare('INSERT IGNORE INTO chat_alarm_acks (alarm_id, user_id) VALUES (?,?)')->execute([(int)$a['id'], $me['id']]);
    $out['alarms'] = [];
    json_out($out);
}

// poll (also the answer of send / alarm): the new messages of the open stall, the unread counts of all stalls, the open alarms of a technical person
$after = (int)($d['after'] ?? 0);
if ($dm) {
    $msgs = chat_dm_fetch($dm, in_array($action, ['poll', 'send'], true) ? $after : 0);
    $out['messages'] = array_map(fn($m) => ['id' => (int)$m['id'], 'mine' => (int)$m['user_id'] === $me['id'], 'user' => $m['username'], 'role' => $m['role'], 'role_t' => chat_role_label($m['role']), 'kind' => 'msg', 'body' => $m['body'], 'time' => $m['created_at']], $msgs);
    if (!empty($d['open']) && $msgs) chat_mark_read($me['id'], CHAT_DM_KEY + $dm, (int)end($msgs)['id']);
    elseif (!empty($d['open']) && $after > 0) chat_mark_read($me['id'], CHAT_DM_KEY + $dm, $after);
} elseif ($sid && isset($stalls[$sid])) {
    $msgs = chat_fetch($sid, $action === 'poll' || $action === 'send' || $action === 'alarm' ? $after : 0);
    $out['messages'] = array_map(fn($m) => ['id' => (int)$m['id'], 'mine' => (int)$m['user_id'] === $me['id'], 'user' => $m['username'], 'role' => $m['role'], 'role_t' => chat_role_label($m['role']), 'kind' => $m['kind'], 'body' => $m['body'], 'time' => $m['created_at']], $msgs);
    if (!empty($d['open']) && $msgs) chat_mark_read($me['id'], $sid, (int)end($msgs)['id']);
    elseif (!empty($d['open']) && $after > 0) chat_mark_read($me['id'], $sid, $after);
}
$unread = chat_unread($me, array_keys($stalls));
$dmu = chat_dm_unread($me);
$out['unread'] = (object)$unread; $out['dm_unread'] = (object)$dmu; $out['total'] = array_sum($unread); $out['dm_total'] = array_sum($dmu);
if (!empty($d['list'])) { $out['last'] = (object)chat_last(array_keys($stalls)); $out['dm_last'] = (object)chat_dm_last($me); }
if ($me['role'] === 'tech') {
    $out['alarms'] = array_map(fn($a) => ['id' => (int)$a['id'], 'stall' => $a['stall_name'], 'user' => $a['username'], 'role_t' => chat_role_label($a['role']), 'time' => $a['created_at']], chat_open_alarms($me['id'], array_keys($stalls)));
}
json_out($out);
