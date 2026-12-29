<?php
/** LIVE CHAT + TECHNICAL PERSON: one chat per stall (WhatsApp style). Stall users, the Technical person of the stall and the Super Admin write in it.
 *  Emergency alarm: any stall user can ring the siren of the Technical person(s) of his stall (the Super Admin gets no siren). */

const CHAT_ROLES = ['stall_admin', 'user', 'seller', 'kitchen', 'waiter', 'tech', 'super_admin'];

function chat_ready(): bool {
    static $r = null;
    if ($r === null && isset($_SESSION['_chat_ok']) && $_SESSION['_chat_ok'][1] > time() - 300) $r = (bool)$_SESSION['_chat_ok'][0];   // checked at most every 5 minutes per session
    if ($r === null) {
        try {
            $r = schema_has("SHOW TABLES LIKE 'chat_messages'") && schema_has("SHOW TABLES LIKE 'tech_stalls'") && schema_has("SHOW TABLES LIKE 'chat_alarms'");
            if ($r) { $c = db()->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch(); $r = $c && strpos((string)$c['Type'], "'tech'") !== false; }
        } catch (Throwable $e) { $r = false; }
        if (session_status() === PHP_SESSION_ACTIVE) $_SESSION['_chat_ok'] = [$r ? 1 : 0, time()];
    }
    return $r;
}
/** stalls of a technical person (active ones) as ids */
function tech_stall_ids(int $userId): array {
    $q = db()->prepare('SELECT t.stall_id FROM tech_stalls t JOIN stalls s ON s.id = t.stall_id WHERE t.user_id = ? AND s.is_active = 1'); $q->execute([$userId]);
    return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
}
/** does this technical person look after this stall and no other one? */
function tech_only_of(int $userId, int $stallId): bool { $q = db()->prepare('SELECT stall_id FROM tech_stalls WHERE user_id = ?'); $q->execute([$userId]); return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)) === [$stallId]; }
/** Alarm switch of a stall (Settings page of the stall admin, event_settings alarm_off_<stall id> = 1): OFF = no siren and no alarm notification for the technical persons. The chat works as always. */
function alarm_off_ids(array $stallIds): array {
    if (!$stallIds || !app_settings_ready()) return [];
    $q = db()->query("SELECT k FROM event_settings WHERE v = '1' AND k IN ('alarm_off_" . implode("','alarm_off_", array_map('intval', $stallIds)) . "')"); return array_map(fn($k) => (int)substr((string)$k, 10), $q->fetchAll(PDO::FETCH_COLUMN));
}
function alarm_on(int $stallId): bool { return !alarm_off_ids([$stallId]); }
function alarm_set(int $stallId, bool $on): void {
    setting_set('alarm_off_' . $stallId, $on ? '0' : '1');
    if (!$on) db()->prepare('INSERT IGNORE INTO chat_alarm_acks (alarm_id, user_id) SELECT a.id, t.user_id FROM chat_alarms a JOIN tech_stalls t ON t.stall_id = a.stall_id WHERE a.stall_id = ? AND a.created_at > (NOW() - INTERVAL 31 MINUTE)')->execute([$stallId]);   // a siren that rings now stops, and does not start again when the switch is turned ON
}
function tech_set_stalls(PDO $pdo, int $userId, array $ids): int {
    require_once __DIR__ . '/audit.php';
    $allowed = audit_stall_choices(); $keep = [];
    foreach (array_unique(array_map('intval', $ids)) as $id) if (isset($allowed[$id])) $keep[] = $id;
    if (!$keep) return 0;
    $pdo->prepare('DELETE FROM tech_stalls WHERE user_id = ?')->execute([$userId]);
    $ins = $pdo->prepare('INSERT INTO tech_stalls (user_id, stall_id) VALUES (?,?)');
    foreach ($keep as $id) $ins->execute([$userId, $id]);
    return count($keep);
}
/** the stall picker (checklist) of the Technical person: all active Food + Book stalls */
function tech_stall_picker(string $domId, array $sel): string {
    require_once __DIR__ . '/audit.php';
    $h = '<fieldset class="field aud-pick" id="' . e($domId) . '"><legend>' . e(t('tc.pick_stalls')) . '</legend><div class="aud-list">';
    foreach (audit_stall_choices() as $s) $h .= '<label class="cat-chip mini"><input type="checkbox" name="tech_stalls[]" value="' . (int)$s['id'] . '"' . (in_array($s['id'], $sel, true) ? ' checked' : '') . '> ' . ($s['sec'] === 'book' ? '📚 ' : '🍽 ') . e($s['name']) . '</label>';
    return $h . '</div></fieldset>';
}
/** the stalls whose chat this user may open: [id => name] */
function chat_stalls_for(array $me): array {
    require_once __DIR__ . '/audit.php';
    $all = audit_stall_choices(); $out = [];
    if ($me['role'] === 'super_admin') { foreach ($all as $id => $s) $out[$id] = $s['name']; return $out; }
    if ($me['role'] === 'tech') { foreach (tech_stall_ids((int)$me['id']) as $id) if (isset($all[$id])) $out[$id] = $all[$id]['name']; return $out; }
    if (in_array($me['role'], ['stall_admin', 'user', 'seller', 'kitchen', 'waiter'], true) && (int)($me['stall_id'] ?? 0) > 0) {
        $q = db()->prepare('SELECT id, name FROM stalls WHERE id = ?'); $q->execute([(int)$me['stall_id']]);
        if ($r = $q->fetch()) $out[(int)$r['id']] = $r['name'];
    }
    return $out;
}
/** the technical persons of a stall (user ids, active) */
function chat_tech_ids(int $stallId): array {
    $q = db()->prepare("SELECT u.id FROM tech_stalls t JOIN users u ON u.id = t.user_id WHERE t.stall_id = ? AND u.role = 'tech' AND u.is_active = 1"); $q->execute([$stallId]);
    return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
}
/** PRIVATE chat Super Admin <-> one Stall Admin: a message with to_user = the stall admin's user id. Only the Super Admin(s) and that stall admin see it; never the stall group, the technical person or anyone else. */
const CHAT_DM_KEY = 2000000000;   // chat_reads.stall_id of a private thread = CHAT_DM_KEY + the stall admin's user id
function chat_dm_ready(): bool {
    static $r = null;
    if ($r === null && isset($_SESSION['_chat_dm']) && $_SESSION['_chat_dm'][1] > time() - 300) $r = (bool)$_SESSION['_chat_dm'][0];
    if ($r === null) {
        try { $r = schema_has("SHOW COLUMNS FROM chat_messages LIKE 'to_user'"); } catch (Throwable $e) { $r = false; }
        if (session_status() === PHP_SESSION_ACTIVE) $_SESSION['_chat_dm'] = [$r ? 1 : 0, time()];
    }
    return $r;
}
/** SQL part that keeps the stall GROUP chat free of private messages */
function chat_grp_sql(string $a = ''): string { return chat_dm_ready() ? " AND {$a}to_user IS NULL" : ''; }
/** the stall admins the Super Admin can talk to privately: [user id => [name, stall_id, stall name]] (only stalls of $stalls) */
function chat_dm_admins(array $stalls): array {
    if (!$stalls || !chat_dm_ready()) return [];
    $in = implode(',', array_map('intval', array_keys($stalls)));
    $o = [];
    foreach (db()->query("SELECT id, username, stall_id FROM users WHERE role = 'stall_admin' AND is_active = 1 AND stall_id IN ($in) ORDER BY username")->fetchAll() as $r) $o[(int)$r['id']] = ['name' => (string)$r['username'], 'stall' => (int)$r['stall_id'], 'stall_name' => (string)($stalls[(int)$r['stall_id']] ?? '')];
    return $o;
}
/** may $me open the private thread of stall admin $dm ?  (Super Admin: any stall admin of his stalls; a stall admin: only his own thread) */
function chat_dm_allowed(array $me, int $dm, array $stalls): bool {
    if ($dm <= 0 || !chat_dm_ready()) return false;
    if ($me['role'] === 'stall_admin') return $dm === (int)$me['id'];
    if ($me['role'] !== 'super_admin') return false;
    return isset(chat_dm_admins($stalls)[$dm]);
}
function chat_dm_fetch(int $dm, int $after): array {
    if ($after > 0) { $q = db()->prepare('SELECT id, user_id, username, role, kind, body, created_at FROM chat_messages WHERE to_user = ? AND id > ? ORDER BY id LIMIT 200'); $q->execute([$dm, $after]); return $q->fetchAll(); }
    $q = db()->prepare('SELECT id, user_id, username, role, kind, body, created_at FROM (SELECT * FROM chat_messages WHERE to_user = ? ORDER BY id DESC LIMIT 60) x ORDER BY id'); $q->execute([$dm]); return $q->fetchAll();
}
function chat_dm_post(array $me, int $dm, int $stallId, string $body): int {
    db()->prepare('INSERT INTO chat_messages (stall_id, user_id, username, role, kind, body, to_user) VALUES (?,?,?,?,?,?,?)')->execute([$stallId, (int)$me['id'], (string)$me['username'], (string)$me['role'], 'msg', $body, $dm]);
    return (int)db()->lastInsertId();
}
/** unread private messages: [stall admin id => n] (a stall admin: only his own thread) */
function chat_dm_unread(array $me): array {
    if (!chat_dm_ready() || !in_array($me['role'], ['super_admin', 'stall_admin'], true)) return [];
    $w = $me['role'] === 'stall_admin' ? ' AND m.to_user = ' . (int)$me['id'] : '';
    $q = db()->prepare("SELECT m.to_user, COUNT(*) FROM chat_messages m LEFT JOIN chat_reads r ON r.user_id = ? AND r.stall_id = " . CHAT_DM_KEY . " + m.to_user WHERE m.to_user IS NOT NULL$w AND m.id > COALESCE(r.last_id, 0) AND m.user_id <> ? GROUP BY m.to_user");
    $q->execute([(int)$me['id'], (int)$me['id']]);
    $o = []; foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) $o[(int)$r[0]] = (int)$r[1];
    return $o;
}
/** last private message per stall admin: [admin id => [user, body, kind, time]] */
function chat_dm_last(array $me): array {
    if (!chat_dm_ready() || !in_array($me['role'], ['super_admin', 'stall_admin'], true)) return [];
    $w = $me['role'] === 'stall_admin' ? ' WHERE to_user = ' . (int)$me['id'] : ' WHERE to_user IS NOT NULL';
    $q = db()->query("SELECT m.to_user, m.username, m.body, m.kind, m.created_at FROM chat_messages m JOIN (SELECT to_user, MAX(id) mid FROM chat_messages$w GROUP BY to_user) x ON x.mid = m.id");
    $o = []; foreach ($q->fetchAll() as $r) $o[(int)$r['to_user']] = ['user' => $r['username'], 'body' => $r['body'], 'kind' => $r['kind'], 'time' => $r['created_at']];
    return $o;
}
function chat_role_label(string $role): string { return t('role.' . $role); }
/** messages of a stall after $after (oldest first, at most 200); $after = 0 gives the last 60 */
function chat_fetch(int $stallId, int $after): array {
    if ($after > 0) { $q = db()->prepare('SELECT id, user_id, username, role, kind, body, created_at FROM chat_messages WHERE stall_id = ? AND id > ?' . chat_grp_sql() . ' ORDER BY id LIMIT 200'); $q->execute([$stallId, $after]); return $q->fetchAll(); }
    $q = db()->prepare('SELECT id, user_id, username, role, kind, body, created_at FROM (SELECT * FROM chat_messages WHERE stall_id = ?' . chat_grp_sql() . ' ORDER BY id DESC LIMIT 60) x ORDER BY id'); $q->execute([$stallId]); return $q->fetchAll();
}
function chat_post(array $me, int $stallId, string $body, string $kind = 'msg'): int {
    db()->prepare('INSERT INTO chat_messages (stall_id, user_id, username, role, kind, body) VALUES (?,?,?,?,?,?)')->execute([$stallId, (int)$me['id'], (string)$me['username'], (string)$me['role'], $kind, $body]);
    return (int)db()->lastInsertId();
}
/** unread counts for every stall of the user: [stall_id => n] (messages of others after his last read mark) */
function chat_unread(array $me, array $stallIds): array {
    if (!$stallIds) return [];
    $in = implode(',', array_map('intval', $stallIds));
    $q = db()->prepare("SELECT m.stall_id, COUNT(*) FROM chat_messages m LEFT JOIN chat_reads r ON r.user_id = ? AND r.stall_id = m.stall_id WHERE m.stall_id IN ($in) AND m.id > COALESCE(r.last_id, 0) AND m.user_id <> ?" . chat_grp_sql('m.') . " GROUP BY m.stall_id");
    $q->execute([(int)$me['id'], (int)$me['id']]);
    $o = []; foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) $o[(int)$r[0]] = (int)$r[1];
    return $o;
}
function chat_mark_read(int $userId, int $stallId, int $lastId): void {
    db()->prepare('INSERT INTO chat_reads (user_id, stall_id, last_id) VALUES (?,?,?) ON DUPLICATE KEY UPDATE last_id = GREATEST(last_id, VALUES(last_id))')->execute([$userId, $stallId, $lastId]);
}
/** the last message of each stall: [stall_id => [user, body, kind, time]] (for the stall list of the chat page) */
function chat_last(array $stallIds): array {
    if (!$stallIds) return [];
    $in = implode(',', array_map('intval', $stallIds));
    $q = db()->query("SELECT m.stall_id, m.username, m.body, m.kind, m.created_at FROM chat_messages m JOIN (SELECT stall_id, MAX(id) mid FROM chat_messages WHERE stall_id IN ($in)" . chat_grp_sql() . " GROUP BY stall_id) x ON x.mid = m.id");
    $o = []; foreach ($q->fetchAll() as $r) $o[(int)$r['stall_id']] = ['user' => $r['username'], 'body' => $r['body'], 'kind' => $r['kind'], 'time' => $r['created_at']];
    return $o;
}
/** alarms (last 30 minutes) of the stalls of a technical person that he has not stopped yet */
function chat_open_alarms(int $techId, array $stallIds): array {
    $stallIds = array_diff(array_map('intval', $stallIds), alarm_off_ids($stallIds));   // the stalls whose alarm is ON
    if (!$stallIds) return [];
    $in = implode(',', array_map('intval', $stallIds));
    $q = db()->prepare("SELECT a.id, a.stall_id, a.username, a.role, a.created_at, s.name AS stall_name FROM chat_alarms a JOIN stalls s ON s.id = a.stall_id LEFT JOIN chat_alarm_acks k ON k.alarm_id = a.id AND k.user_id = ? WHERE a.stall_id IN ($in) AND a.created_at > (NOW() - INTERVAL 30 MINUTE) AND k.alarm_id IS NULL ORDER BY a.id");
    $q->execute([$techId]);
    return $q->fetchAll();
}
/** raises the alarm: a chat line, an alarm row and a push to the technical persons of the stall. Returns the number of technical persons, or -1 when the stall has none */
function chat_raise_alarm(array $me, int $stallId, string $stallName): int {
    $techs = chat_tech_ids($stallId);
    $who = $me['username'] . ' (' . chat_role_label((string)$me['role']) . ')';
    chat_post($me, $stallId, t('tc.alarm_line'), 'alarm');
    if (!$techs) return -1;
    db()->prepare('INSERT INTO chat_alarms (stall_id, user_id, username, role) VALUES (?,?,?,?)')->execute([$stallId, (int)$me['id'], (string)$me['username'], (string)$me['role']]);
    require_once __DIR__ . '/push.php';
    push_to_users_later($techs, ['title' => '🚨 ' . t('tc.push_title', ['stall' => $stallName]), 'body' => t('tc.push_body', ['who' => $who]), 'url' => url('tech/index.php'), 'tag' => 'oms-alarm-' . $stallId]);
    return count($techs);
}

/** the script tags of the chat for the footer of every page: the LiveChat tab (stall users), the alarm watcher (technical person) or the chat page (super admin / technical person) */
function chat_footer_html(array $u, ?string $page = null): string {
    if (!in_array($u['role'], CHAT_ROLES, true) || !chat_ready()) return '';
    $stalls = chat_stalls_for($u);
    $isPage = ($page === 'chat');
    if ($isPage) $mode = 'page';
    elseif ($u['role'] === 'tech') $mode = 'watch';
    elseif ($u['role'] !== 'super_admin' && $stalls) $mode = 'widget';
    else return '';
    $keys = ['title', 'tab', 'emergency', 'emg_confirm', 'sent', 'no_tech', 'placeholder', 'send', 'close', 'pick', 'no_stalls', 'alarm_title', 'stop', 'tap_hint', 'err', 'online', 'search', 'you', 'no_msgs', 'back', 'grp', 'sup', 'dm_h', 'dm_note'];
    $tr = []; foreach ($keys as $k) $tr[$k] = t('tc.' . $k, $k === 'sent' ? ['n' => '{n}'] : []);
    $cfg = ['api' => url('chat_api.php'), 'login' => url('login.php'), 'mode' => $mode, 'tech' => $u['role'] === 'tech', 't' => $tr];
    if ($mode === 'widget') { $cfg['stall'] = (int)array_key_first($stalls); $cfg['stallName'] = (string)reset($stalls); $cfg['alarm'] = alarm_on($cfg['stall']); if ($u['role'] === 'stall_admin' && chat_dm_ready()) $cfg['dm'] = (int)$u['id']; }
    if ($mode === 'page') { require_once __DIR__ . '/audit.php'; $all = audit_stall_choices(); $cfg['stalls'] = []; foreach ($stalls as $id => $n) $cfg['stalls'][] = ['id' => $id, 'name' => $n, 'sec' => $all[$id]['sec'] ?? 'food']; $cfg['admins'] = []; if ($u['role'] === 'super_admin') foreach (chat_dm_admins($stalls) as $id => $a) $cfg['admins'][] = ['id' => $id, 'name' => $a['name'], 'stall_name' => $a['stall_name'], 'sec' => $all[$a['stall']]['sec'] ?? 'food']; }
    return '<script>window.CHAT = ' . json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ';</script><script src="' . e(url('assets/chat.js')) . '?v=' . (int)@filemtime(__DIR__ . '/../assets/chat.js') . '"></script>';
}
/** the chat page (Super Admin and Technical person): stall list + WhatsApp style chat. Call render_footer afterwards (it adds the chat script). */
function render_chat_page(bool $note = true): void {
    ?>
<h1 class="page-title">💬 <?= e(t('tc.menu')) ?></h1>
<?php if ($note): ?><p class="muted small"><?= e(t('tc.page_note')) ?></p><?php endif; ?>
<div id="chatPage" class="tc-wrap"></div>
<?php }
