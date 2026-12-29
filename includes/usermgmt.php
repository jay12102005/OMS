<?php
/** User management shared by the super admin (all roles) and stall admins (users + sellers of their own stall) */

require_once __DIR__ . '/chat.php';
/** Super admin > Password protection: ON = the stall admins add Coupon Cashiers, Serving and Kitchen persons of their own stall (stall/users.php). OFF = only the super admin adds users. */
function sadd_on(): bool { return app_settings_ready() && setting_get('stall_add_users', '0') === '1'; }
/** the stall admins ticked on that page (user ids) */
function sadd_ids(): array { return array_values(array_filter(array_map('intval', explode(',', (string)setting_get('stall_add_admins', ''))))); }
function sadd_ok(int $uid): bool { return sadd_on() && in_array($uid, sadd_ids(), true); }
/** The categories of a Coupon Cashier are changed by the super admin only; the stall admin just sees them */
function ucat_can_edit(): bool { return (current_user()['role'] ?? '') === 'super_admin'; }
function creatable_roles(array $me): array {
    require_once __DIR__ . '/audit.php'; require_once __DIR__ . '/chat.php';
    if ($me['role'] !== 'super_admin') return array_merge(['user', 'seller'], kt_on((int)($me['stall_id'] ?? 0)) ? ['kitchen'] : [], dn_on((int)($me['stall_id'] ?? 0)) ? ['waiter'] : [], chat_ready() ? ['tech'] : []);
    require_once __DIR__ . '/fund.php'; require_once __DIR__ . '/mfg.php';
    return array_merge(['stall_admin', 'user', 'seller'], kt_ready() && !is_book() ? ['kitchen'] : [], dn_ready() && !is_book() ? ['waiter'] : [], cash_role_on() ? ['cash'] : [], ['stock'], fund_ready() ? ['fund'] : [], (function_exists('audit_ready') && audit_ready()) ? ['auditor'] : [], chat_ready() ? ['tech'] : [], mfg_ready() ? array_merge(['maker', 'mgodown'], mfg_pack_ready() ? ['packer'] : []) : [], ['super_admin']);
}

/** SQL condition (table alias u) for the users that belong to the section being looked at (Food or Book): the users of its own event, plus the base-event users that work for the section
 *  (cash / fund / stock set to Book or Both, the auditors and technical persons of its stalls); a Food-only view leaves out the cash / fund / stock users that are set to Book only. */
function section_users_sql(): string {
    require_once __DIR__ . '/audit.php'; require_once __DIR__ . '/chat.php';   // (audit_ready / chat_ready)
    return '(u.event_id = ' . ev() . (section_ready() && is_book() && sa_sections_ready() ? " OR (u.role IN ('cash','fund','stock') AND u.event_id = " . ev_base() . " AND u.sections IN ('book','both'))" . (audit_ready() ? " OR (u.role = 'auditor' AND u.event_id = " . ev_base() . " AND EXISTS (SELECT 1 FROM auditor_stalls a JOIN stalls s2 ON s2.id = a.stall_id WHERE a.user_id = u.id AND s2.event_id = " . ev() . "))" : '') . (chat_ready() ? " OR (u.role = 'tech' AND u.event_id = " . ev_base() . " AND EXISTS (SELECT 1 FROM tech_stalls a JOIN stalls s2 ON s2.id = a.stall_id WHERE a.user_id = u.id AND s2.event_id = " . ev() . "))" : '') : '') . ')' . (sa_sections_ready() && !(section_ready() && is_book()) ? " AND NOT (u.role IN ('cash','fund','stock') AND u.sections = 'book')" : '');
}

/** Creates a user from form input. Returns an error message, or null on success (password available in $newPw) */
function create_user(PDO $pdo, array $me, array $in, ?string &$newPw = null, ?array $edit = null): ?string {   // $edit = the user being edited (same form, same checks)
    $name = trim($in['name'] ?? ''); $username = trim($in['username'] ?? ''); $pass = (string)($in['password'] ?? ''); $role = $in['role'] ?? '';
    $perm = in_array($in['pay_perm'] ?? '', ['cash', 'online', 'both'], true) ? $in['pay_perm'] : 'both';
    if ($name === '' || str_len($name) > 100) return t('users.err_name');
    if (!preg_match('/^[A-Za-z0-9_.]{3,30}$/', $username)) return t('users.err_username');
    if ($pass !== '' && strlen($pass) < 6) return t('users.err_password');
    if (!in_array($role, creatable_roles($me), true)) return t('users.err_role');
    $same = ['stall_admin', 'user', 'seller', 'kitchen', 'waiter'];   // these roles live in the section's event and can be changed into each other; every other role keeps its role
    if ($edit && $role !== $edit['role'] && (!in_array($role, $same, true) || !in_array($edit['role'], $same, true) || (int)$edit['id'] === (int)$me['id'])) return t('users.err_role_lock');
    $editId = $edit ? (int)$edit['id'] : 0;

    $cat = null; $extraCats = [];
    if (in_array($role, ['user', 'seller'], true)) {   // a user / seller works in ONE category, and only while that category is ON
        $cat = (string)($in['category'] ?? '');
        $picked = array_values(array_unique(array_filter(array_map('strval', (array)($in['cats'] ?? [])), 'strlen')));   // Coupon Cashier: tick the Scan & Delivery categories he works with
        if ($role === 'user' && $picked) { if (count($picked) > 1 && !uec_ready()) return t('cset.err_sql'); $cat = $picked[0]; $extraCats = array_slice($picked, 1); }
        if (!cat_valid($cat)) return t('cat.err_pick');
        if (!cat_in_scope($cat)) return t('cat.err_admin_scope', ['cat' => cat_name($cat)]);   // a stall admin works only with his own categories
        if (!cat_is_on($cat)) return t('cat.err_off_user', ['cat' => cat_name($cat)]);
        if ($role === 'seller' && cat_is_barcode($cat)) return t('bc.err_no_seller', ['cat' => cat_name($cat)]);   // Barcode system: the user hands the items over, no seller
    }
    $stallId = null;
    if (in_array($role, $same, true)) {
        $stallId = $me['role'] === 'stall_admin' ? (int)$me['stall_id'] : (int)($in['stall_id'] ?? 0);
        $st = $pdo->prepare('SELECT name, type, is_active FROM stalls WHERE id = ? AND event_id = ?'); $st->execute([$stallId, ev()]);
        $stall = $st->fetch();
        if (!$stall) return t('users.err_stall');
        if ($role !== 'stall_admin' && $stall['type'] !== 'food') return t('users.err_book_stall');
        if ($role === 'kitchen' && !kt_on($stallId)) return t('kt.err_no', ['stall' => $stall['name']]);   // the Stall Admin form of this stall says Kitchen person: No
        if ($role === 'waiter' && !dn_on($stallId)) return t('dn.err_no', ['stall' => $stall['name']]);
        if ($cat !== null && stall_cat_ok($stallId, $cat) && !cat_is_on($cat, $stallId)) return t('cat.err_off_user', ['cat' => cat_name($cat)]);   // switched OFF for this stall (Stalls page)
        if ($cat !== null && !stall_cat_ok($stallId, $cat)) return t('cat.err_stall', ['cat' => cat_name($cat), 'stall' => $stall['name']]);   // the category is not ticked for this stall
        foreach ($extraCats as $x) {   // the extra categories: Scan & Delivery only, ON in this stall
            if (!cat_valid($x) || !cat_in_scope($x)) return t('cat.err_pick');
            if (!stall_cat_ok($stallId, $x)) return t('cat.err_stall', ['cat' => cat_name($x), 'stall' => $stall['name']]);
            if (!cat_is_on($x, $stallId)) return t('cat.err_off_user', ['cat' => cat_name($x)]);
            if (cat_mode($x) !== cat_mode((string)$cat)) return t('ucat.err_scan_only');   // the categories of one cashier are all Scan & Delivery or all Barcode (the two have different order pages)
        }
    }
    $ctry = 0; if ($role === 'stall_admin' && $me['role'] === 'super_admin' && ctry_ready() && isset($in['country_id'])) { $ctry = (int)$in['country_id']; if (!isset(ctry_ensure()[$ctry])) return t('cp.err_pick'); }   // the country of his stall
    $kit = $role === 'stall_admin' && $me['role'] === 'super_admin' && kt_ready() && !is_book() && in_array($in['kitchen_on'] ?? '', ['0', '1'], true) ? (int)$in['kitchen_on'] : null;   // Kitchen person Yes / No of his stall
    $ordP = $kit !== null && dn_ready() && !is_book() ? ($kit && ($in['order_on'] ?? '0') === '1' ? 1 : 0) : null;   // Order person: only together with Kitchen person Yes
    $adminCats = null;   // stall admin: NULL = all the categories of his stall
    if ($role === 'stall_admin' && admincats_ready()) {
        $have = stall_cats($stallId); $pick = array_values(array_intersect($have, array_map('strval', (array)($in['admin_cats'] ?? []))));
        if ($have && !$pick) return t('cat.err_admin_none');
        if ($pick && count($pick) < count($have)) $adminCats = implode(',', $pick);
    }
    // Cash Collection user, Petty Cash Provider, Godown Admin: live in the main (food) event and work for the Food stalls, the Book stalls or both (field "sections")
    $evId = ev(); $secCash = 'both'; $staffSec = in_array($role, ['cash', 'fund', 'stock'], true);
    if ($staffSec && $me['role'] === 'super_admin' && sa_sections_ready() && section_ready()) {
        $evId = ev_base(); $pickSec = $in['staff_sections'] ?? ($in['cash_sections'] ?? '');
        $secCash = in_array($pickSec, ['food', 'book', 'both'], true) ? $pickSec : (is_book() ? 'book' : 'food');
        if ($secCash !== 'food' && book_twin_ensure($evId) < 1) return t('api.server');
    }
    $audIds = []; $audSec = 'both';   // Auditor: lives in the main event, counts the stock of the stalls picked here (Food stalls, Book stalls or both)
    if ($role === 'auditor' && $me['role'] === 'super_admin') {
        $evId = ev_base(); $audSec = in_array($in['aud_sections'] ?? '', ['food', 'book', 'both'], true) ? $in['aud_sections'] : 'both';
        $allowed = audit_stall_choices();
        foreach (array_unique(array_map('intval', (array)($in['aud_stalls'] ?? []))) as $x) if (isset($allowed[$x]) && ($audSec === 'both' || $allowed[$x]['sec'] === $audSec)) $audIds[] = $x;
        if (!$audIds) return t('au.err_stalls');
    }
    $techIds = [];   // Technical person: lives in the main event, looks after the stalls ticked here (live chat + emergency siren)
    if ($role === 'tech' && $me['role'] === 'super_admin') {
        $evId = ev_base(); require_once __DIR__ . '/chat.php'; $allowed = audit_stall_choices();
        foreach (array_unique(array_map('intval', (array)($in['tech_stalls'] ?? []))) as $x) if (isset($allowed[$x])) $techIds[] = $x;
        if (!$techIds) return t('tc.err_stalls');
    } elseif ($role === 'tech') { $evId = ev_base(); $techIds = [(int)$me['stall_id']]; if (!isset(audit_stall_choices()[$techIds[0]])) return t('users.err_stall'); }   // made by a stall admin: only for his own stall
    if ($edit && !in_array($role, $same, true)) $evId = (int)$edit['event_id'];   // staff / auditor stay in their own event
    $st = $pdo->prepare('SELECT 1 FROM users WHERE event_id = ? AND username = ? AND id <> ?'); $st->execute([$evId, $username, $editId]);
    if ($st->fetchColumn()) return t('users.err_exists');
    $st = $pdo->prepare('SELECT e.name FROM users u JOIN events e ON e.id = u.event_id WHERE u.event_id <> ? AND UPPER(u.username) = UPPER(?) AND u.id <> ? LIMIT 1'); $st->execute([$evId, $username, $editId]);
    if (($other = $st->fetchColumn()) !== false) return t('users.err_other_ev', ['event' => $other]);   // one login page for all events: a username is used by one event only

    if ($edit) {   // EDIT: the same fields as a new user; an empty password keeps the old one
        $newPw = $pass !== '' ? $pass : null;
        $counter = ($role === 'seller' && $edit['role'] === 'seller' && $edit['counter'] !== null) ? (int)$edit['counter'] : null;
        $set = ['event_id = ?', 'name = ?', 'username = ?', 'role = ?', 'stall_id = ?', 'category = ?', 'pay_perm = ?', 'counter = ?']; $par = [$evId, $name, $username, $role, $stallId, $cat, $role === 'user' ? $perm : 'both', $counter];
        if ($newPw !== null) { $set[] = 'password = ?'; $par[] = password_hash($newPw, PASSWORD_DEFAULT); $set[] = 'pw_plain = ?'; $par[] = in_array($role, RESET_ROLES, true) ? $newPw : null; }
        elseif (!in_array($role, RESET_ROLES, true)) { $set[] = 'pw_plain = ?'; $par[] = null; }
        if (admincats_ready()) { $set[] = 'admin_cats = ?'; $par[] = $adminCats; }
        if (sa_sections_ready() && ($staffSec || $role === 'auditor') && $me['role'] === 'super_admin') { $set[] = 'sections = ?'; $par[] = $staffSec ? $secCash : $audSec; }
        $par[] = $editId;
        $pdo->prepare('UPDATE users SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($par);
        if ($ctry) ctry_from_form($pdo, $stallId, $ctry);
        if ($kit !== null) $pdo->prepare('UPDATE stalls SET kitchen_on = ? WHERE id = ? AND event_id = ?')->execute([$kit, $stallId, ev()]);
        if ($ordP !== null) $pdo->prepare('UPDATE stalls SET order_on = ? WHERE id = ? AND event_id = ?')->execute([$ordP, $stallId, ev()]);
        if (uec_ready()) { $pdo->prepare('DELETE FROM user_extra_cats WHERE user_id = ?')->execute([$editId]); $ix = $pdo->prepare('INSERT IGNORE INTO user_extra_cats (user_id, cat_key) VALUES (?,?)'); foreach ($extraCats as $x) $ix->execute([$editId, $x]); }
        if ($role === 'auditor') audit_set_stalls($pdo, $editId, $audIds, $audSec);
        if ($role === 'tech') tech_set_stalls($pdo, $editId, $techIds);
        if ($role === 'mgodown') mfg_set_links($editId, $in['makers'] ?? []);
        if ($editId === (int)$me['id']) { $_SESSION['user']['name'] = $name; $_SESSION['user']['username'] = $username; }
        return null;
    }
    $newPw = $pass !== '' ? $pass : gen_password();
    $plain = in_array($role, RESET_ROLES, true) ? $newPw : null;
    $counter = (int)($in['counter'] ?? 0);
    $counter = ($role === 'seller' && $counter >= 1 && $counter <= MAX_COUNTER) ? $counter : null;
    $pdo->prepare('INSERT INTO users (event_id, name, username, password, pw_plain, role, stall_id, category, pay_perm, counter) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$evId, $name, $username, password_hash($newPw, PASSWORD_DEFAULT), $plain, $role, $stallId, $cat, $role === 'user' ? $perm : 'both', $counter]);
    $newId = (int)$pdo->lastInsertId();
    if ($ctry) ctry_from_form($pdo, $stallId, $ctry);
    if ($kit !== null) $pdo->prepare('UPDATE stalls SET kitchen_on = ? WHERE id = ? AND event_id = ?')->execute([$kit, $stallId, ev()]);
    if ($ordP !== null) $pdo->prepare('UPDATE stalls SET order_on = ? WHERE id = ? AND event_id = ?')->execute([$ordP, $stallId, ev()]);
    if ($extraCats && uec_ready()) { $ix = $pdo->prepare('INSERT IGNORE INTO user_extra_cats (user_id, cat_key) VALUES (?,?)'); foreach ($extraCats as $x) $ix->execute([$newId, $x]); }
    if ($staffSec && $secCash !== 'both') $pdo->prepare('UPDATE users SET sections = ? WHERE id = ?')->execute([$secCash, $newId]);
    if ($role === 'auditor') { audit_set_stalls($pdo, $newId, $audIds, $audSec); if (sa_sections_ready()) $pdo->prepare('UPDATE users SET sections = ? WHERE id = ?')->execute([$audSec, $newId]); }
    if ($role === 'tech') tech_set_stalls($pdo, $newId, $techIds);
    if ($role === 'mgodown') mfg_set_links($newId, $in['makers'] ?? []);   // connected with Manufacturers, never with a stall
    if ($adminCats !== null) $pdo->prepare('UPDATE users SET admin_cats = ? WHERE id = ?')->execute([$adminCats, $newId]);
    return null;
}

/** the country of the Stall Admin form goes to his stall; a stall that already took orders: its old amounts stay as numbers */
function ctry_from_form(PDO $pdo, int $stallId, int $cid): void {
    $was = cur_sym($stallId); if (!ctry_set_stall($stallId, $cid)) return;
    $q = $pdo->prepare('SELECT s.name, EXISTS (SELECT 1 FROM orders o WHERE o.stall_id = s.id) x FROM stalls s WHERE s.id = ?'); $q->execute([$stallId]); $s = $q->fetch();
    flash(t('cp.stall_set', ['stall' => $s['name'], 'country' => ctry_label($stallId)]) . ((int)$s['x'] && $was !== cur_sym($stallId) ? ' ' . t('cp.stall_old') : ''));
}

/** Loads a user the current admin may manage, or null */
function managed_user(PDO $pdo, array $me, int $id): ?array {
    $st = $pdo->prepare("SELECT * FROM users WHERE id = ? AND (event_id = ? OR (role IN ('cash','auditor','fund','stock','tech') AND event_id = ?))"); $st->execute([$id, ev(), ev_base()]);   // a cash user of the main event is managed from the Book section too
    $u = $st->fetch();
    if (!$u) return null;
    if ($me['role'] === 'stall_admin' && $u['role'] === 'tech') return tech_only_of((int)$u['id'], (int)$me['stall_id']) ? $u : null;   // one who also looks after other stalls belongs to the Super Admin
    if ($me['role'] === 'stall_admin' && (!in_array($u['role'], ['user', 'seller', 'kitchen', 'waiter'], true) || (int)$u['stall_id'] !== (int)$me['stall_id'])) return null;
    if ($me['role'] === 'stall_admin' && !in_array($u['role'], ['kitchen', 'waiter'], true) && !cat_in_scope((string)($u['category'] ?? ''))) return null;   // a user of a category he does not manage
    return $u;
}

/* ---------- "Show passwords" protection: with the switch ON (Super admin > Password protection) the passwords stay hidden until the logged-in admin types his own login password ---------- */
function pw_gate_on(): bool { return app_settings_ready() && setting_get('pw_view_lock', '0') === '1'; }
function pw_revealed(): bool { return !pw_gate_on() || (!empty($_SESSION['pw_reveal']) && (int)$_SESSION['pw_reveal'] > time()); }
/** pw_reveal: checks the typed login password of the logged-in user, then shows the passwords for 10 minutes. pw_hide: hides them again. */
function pw_gate_post(PDO $pdo, array $me, string $action): void {
    if ($action === 'pw_hide') { unset($_SESSION['pw_reveal']); return; }
    if (($_SESSION['pw_try_block'] ?? 0) > time()) { flash(t('pwg.err_wait'), 'error'); return; }
    $st = $pdo->prepare('SELECT password FROM users WHERE id = ?'); $st->execute([(int)$me['id']]); $h = (string)$st->fetchColumn();
    if ($h !== '' && password_verify((string)($_POST['login_password'] ?? ''), $h)) { $_SESSION['pw_reveal'] = time() + 600; unset($_SESSION['pw_tries']); return; }
    $_SESSION['pw_tries'] = (int)($_SESSION['pw_tries'] ?? 0) + 1;
    if ($_SESSION['pw_tries'] >= 5) { $_SESSION['pw_try_block'] = time() + 60; $_SESSION['pw_tries'] = 0; }
    flash(t('pwg.err_wrong'), 'error');
}
/** Show / Hide button for the Password column heading (+ the popup, once per page) */
function pw_gate_button(): void {
    static $dlg = false;
    if (!pw_gate_on()) return;
    if (pw_revealed()) { ?><form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="pw_hide"><button class="btn btn-ghost btn-sm pw-show">🙈 <?= e(t('pwg.hide')) ?></button></form><?php return; }
    ?><button type="button" class="btn btn-outline btn-sm pw-show" onclick="var d=document.getElementById('pwDlg');d.showModal?d.showModal():d.setAttribute('open','');var i=d.querySelector('input[type=password]');i&&i.focus();">👁 <?= e(t('pwg.show')) ?></button><?php
    if ($dlg) return; $dlg = true;
    ?><dialog id="pwDlg" class="pw-dlg"><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="pw_reveal">
      <h3>🔒 <?= e(t('pwg.title')) ?></h3><p class="muted small"><?= e(t('pwg.note')) ?></p>
      <input type="password" name="login_password" required autocomplete="current-password" placeholder="<?= e(t('pwg.ph')) ?>">
      <div class="pw-dlg-act"><button class="btn btn-primary"><?= e(t('pwg.ok')) ?></button><button type="button" class="btn btn-ghost" onclick="document.getElementById('pwDlg').close()"><?= e(t('common.cancel')) ?></button></div></form></dialog><?php
}

/** Has this user ever done anything (orders, collections, deliveries, refunds, stock ...)? Then he can only be disabled, never deleted. */
function user_has_records(PDO $pdo, int $id): bool {
    $cols = ['orders' => array_merge(['user_id'], kt_ready() ? ['ready_by'] : []), 'dine_bills' => ['opened_by', 'paid_by'], 'dine_rounds' => ['user_id', 'ready_by'], 'deliveries' => ['delivered_by'], 'refunds' => ['user_id'], 'refund_requests' => ['user_id', 'decided_by'], 'user_collections' => ['user_id', 'collected_by'],
        'cash_entries' => ['submitted_by'], 'online_collections' => ['submitted_by'], 'direct_collections' => ['submitted_by'], 'direct_edit_requests' => ['requested_by', 'decided_by'], 'cash_days' => ['submitted_by'],
        'cash_day_edits' => ['granted_by'], 'collection_unlocks' => ['unlocked_by'], 'fund_claims' => ['user_id'], 'fund_gives' => ['accepted_by'], 'fund_returns' => ['got_by'], 'bhet_records' => ['created_by'], 'godown_bhet_records' => ['created_by'], 'godown_sales' => ['created_by'], 'raw_entries' => ['created_by'],
        'damage_returns' => ['created_by', 'decided_by'], 'stock_orders' => ['created_by', 'dispatched_by'], 'stock_returns' => ['created_by', 'verified_by'], 'stock_first_assign' => ['assigned_by'], 'mfg_stock_log' => ['user_id'], 'mfg_internal' => ['maker_id'], 'mfg_orders' => ['created_by', 'decided_by', 'reject_by', 'packing_by'], 'mfg_packs' => ['user_id'], 'mfg_dispatches' => ['created_by']];
    foreach ($cols as $tb => $cs) foreach ($cs as $c) {
        try { $q = $pdo->prepare("SELECT 1 FROM $tb WHERE $c = ? LIMIT 1"); $q->execute([$id]); if ($q->fetchColumn()) return true; } catch (Throwable $e) { /* table not there (older database) */ }
    }
    return false;
}

/** Handles the toggle / password / perm POST actions. Returns true if an action was handled. */
function handle_user_action(PDO $pdo, array $me, string $action): bool {
    if ($action === 'pw_reveal' || $action === 'pw_hide') { pw_gate_post($pdo, $me, $action); return true; }
    $id = (int)($_POST['id'] ?? 0);
    if (!in_array($action, ['toggle', 'password', 'perm', 'counter', 'admin_cats', 'cash_sec', 'aud_stalls', 'tech_stalls', 'ucats', 'edit', 'delete'], true)) return false;
    $u = managed_user($pdo, $me, $id);
    if (!$u) { flash(t('err.access_denied'), 'error'); return true; }
    if ($action === 'delete') {   // super admin only: a user with no records at all (never took an order, collected money, delivered ...). Otherwise disable him.
        if ($me['role'] !== 'super_admin') flash(t('err.access_denied'), 'error');
        elseif ($id === (int)$me['id'] || $u['role'] === 'super_admin') flash(t('users.err_self'), 'error');
        elseif (user_has_records($pdo, $id)) flash(t('users.err_has_data'), 'error');
        else {
            $pdo->beginTransaction();
            try {
                foreach (['menu_item_sellers' => 'seller_id', 'item_sellers' => 'seller_id', 'push_subscriptions' => 'user_id', 'auditor_stalls' => 'user_id', 'tech_stalls' => 'user_id', 'chat_reads' => 'user_id', 'chat_alarm_acks' => 'user_id', 'user_extra_cats' => 'user_id'] as $tb => $col) { try { $pdo->prepare("DELETE FROM $tb WHERE $col = ?")->execute([$id]); } catch (Throwable $e) {} }
                $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]); $pdo->commit(); flash(t('users.deleted'));
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); flash(t('users.err_has_data'), 'error'); }
        }
    } elseif ($action === 'toggle') {
        if ($id === (int)$me['id']) flash(t('users.err_self'), 'error');
        else {
            $pdo->prepare('UPDATE users SET is_active = 1 - is_active WHERE id = ?')->execute([$id]);
            // enabled again (disabled -> enabled): a NOT protected user (user / seller / stock) gets a new random password; a protected (🔒) user keeps his password
            if (empty($u['is_active']) && in_array($u['role'], RESET_ROLES, true) && !pw_is_locked($id)) {
                $np = gen_password();
                $pdo->prepare('UPDATE users SET password = ?, pw_plain = ? WHERE id = ?')->execute([password_hash($np, PASSWORD_DEFAULT), $np, $id]);
                flash(t('users.toggled_pw'));
            } else flash(t('users.toggled'));
        }
    } elseif ($action === 'edit') {   // name / username (and stall + category of a Coupon Cashier / Serving) - super admin only
        $err = null; $name = trim((string)($_POST['name'] ?? '')); $un = trim((string)($_POST['username'] ?? ''));
        if ($me['role'] !== 'super_admin') $err = t('err.access_denied');
        elseif ($name === '' || str_len($name) > 100) $err = t('users.err_name');
        elseif (!preg_match('/^[A-Za-z0-9_.]{3,30}$/', $un)) $err = t('users.err_username');
        if (!$err && strcasecmp($un, (string)$u['username']) !== 0) {
            $q = $pdo->prepare('SELECT 1 FROM users WHERE event_id = ? AND username = ? AND id <> ?'); $q->execute([(int)$u['event_id'], $un, $id]);
            if ($q->fetchColumn()) $err = t('users.err_exists');
            else { $q = $pdo->prepare('SELECT e.name FROM users x JOIN events e ON e.id = x.event_id WHERE x.event_id <> ? AND UPPER(x.username) = UPPER(?) LIMIT 1'); $q->execute([(int)$u['event_id'], $un]); if (($o = $q->fetchColumn()) !== false) $err = t('users.err_other_ev', ['event' => $o]); }
        } elseif (!$err && $un !== (string)$u['username']) { /* only the letter case changed: fine */ }
        $stallId = $u['stall_id'] !== null ? (int)$u['stall_id'] : null; $cat = $u['category'];
        if (!$err && in_array($u['role'], ['user', 'seller'], true)) {
            $stallId = (int)($_POST['stall_id'] ?? $stallId); $cat = (string)($_POST['category'] ?? $cat);
            $st = $pdo->prepare("SELECT name, type FROM stalls WHERE id = ? AND event_id = ?"); $st->execute([$stallId, (int)$u['event_id']]); $stall = $st->fetch();
            if (!$stall || $stall['type'] !== 'food') $err = t('users.err_stall');
            elseif (!cat_valid($cat)) $err = t('cat.err_pick');
            elseif (!stall_cat_ok($stallId, $cat)) $err = t('cat.err_stall', ['cat' => cat_name($cat), 'stall' => $stall['name']]);
            elseif (!cat_is_on($cat, $stallId)) $err = t('cat.err_off_user', ['cat' => cat_name($cat)]);
            elseif ($u['role'] === 'seller' && cat_is_barcode($cat, $stallId)) $err = t('bc.err_no_seller', ['cat' => cat_name($cat)]);
        }
        if ($err) flash($err, 'error');
        else {
            $pdo->prepare('UPDATE users SET name = ?, username = ?, stall_id = ?, category = ? WHERE id = ?')->execute([$name, $un, $stallId, $cat, $id]);
            if (in_array($u['role'], ['user', 'seller'], true) && ((int)$u['stall_id'] !== (int)$stallId || (string)$u['category'] !== (string)$cat) && uec_ready()) $pdo->prepare('DELETE FROM user_extra_cats WHERE user_id = ?')->execute([$id]);   // the extra categories belonged to the old stall / category
            if ($id === (int)$me['id']) { $_SESSION['user']['name'] = $name; $_SESSION['user']['username'] = $un; }
            flash(t('users.edited'));
        }
    } elseif ($action === 'password') {
        $pass = (string)($_POST['password'] ?? '');
        if (strlen($pass) < 6) flash(t('users.err_password'), 'error');
        else {
            $plain = in_array($u['role'], RESET_ROLES, true) ? $pass : null;
            $pdo->prepare('UPDATE users SET password = ?, pw_plain = ? WHERE id = ?')->execute([password_hash($pass, PASSWORD_DEFAULT), $plain, $id]);
            flash(t('users.pw_changed'));
        }
    } elseif ($action === 'counter' && $u['role'] === 'seller') {
        $c = (int)($_POST['counter'] ?? 0);
        $pdo->prepare('UPDATE users SET counter = ? WHERE id = ?')->execute([$c >= 1 && $c <= MAX_COUNTER ? $c : null, $id]);
        flash(t('users.counter_saved'));
    } elseif ($action === 'admin_cats') {   // which categories of his stall a stall admin manages (super admin only)
        if ($me['role'] !== 'super_admin' || $u['role'] !== 'stall_admin' || !admincats_ready()) flash(t('err.access_denied'), 'error');
        else {
            $have = stall_cats((int)$u['stall_id']); $pick = array_values(array_intersect($have, array_map('strval', (array)($_POST['admin_cats'] ?? []))));
            if ($have && !$pick) flash(t('cat.err_admin_none'), 'error');
            else { $pdo->prepare('UPDATE users SET admin_cats = ? WHERE id = ?')->execute([$pick && count($pick) < count($have) ? implode(',', $pick) : null, $id]); flash(t('cat.admin_saved')); }
        }
    } elseif ($action === 'ucats') {   // the other Scan & Delivery categories of a Coupon Cashier (his first category stays)
        $sid = (int)$u['stall_id']; $prim = (string)($u['category'] ?? '');
        if ($u['role'] !== 'user' || !uec_ready() || !cat_valid($prim) || !ucat_can_edit()) flash(t('err.access_denied'), 'error');
        else {
            $ok = array_values(array_filter(stall_cats($sid), fn($c) => $c !== $prim && cat_mode($c) === cat_mode($prim) && cat_is_on($c, $sid) && cat_in_scope($c)));
            $pick = array_values(array_intersect($ok, array_map('strval', (array)($_POST['cats'] ?? []))));
            $pdo->prepare('DELETE FROM user_extra_cats WHERE user_id = ?')->execute([$id]);
            $ix = $pdo->prepare('INSERT INTO user_extra_cats (user_id, cat_key) VALUES (?,?)'); foreach ($pick as $c) $ix->execute([$id, $c]);
            flash(t('ucat.saved'));
        }
    } elseif ($action === 'aud_stalls') {   // the stalls an auditor audits (super admin only)
        if ($me['role'] !== 'super_admin' || $u['role'] !== 'auditor' || !audit_ready()) flash(t('err.access_denied'), 'error');
        else {
            $sec = in_array($_POST['aud_sections'] ?? '', ['food', 'book', 'both'], true) ? $_POST['aud_sections'] : 'both';
            if (audit_set_stalls($pdo, (int)$u['id'], (array)($_POST['aud_stalls'] ?? []), $sec) < 1) flash(t('au.err_stalls'), 'error');
            else { if (sa_sections_ready()) $pdo->prepare('UPDATE users SET sections = ? WHERE id = ?')->execute([$sec, (int)$u['id']]); flash(t('au.stalls_saved')); }
        }
    } elseif ($action === 'tech_stalls') {   // the stalls a technical person looks after (super admin only)
        if ($me['role'] !== 'super_admin' || $u['role'] !== 'tech' || !chat_ready()) flash(t('err.access_denied'), 'error');
        elseif (tech_set_stalls($pdo, (int)$u['id'], (array)($_POST['tech_stalls'] ?? [])) < 1) flash(t('tc.err_stalls'), 'error');
        else flash(t('tc.saved'));
    } elseif ($action === 'cash_sec') {   // which stalls a cash collection user collects for (super admin only)
        $v = (string)($_POST['cash_sections'] ?? '');
        if ($me['role'] !== 'super_admin' || !in_array($u['role'], ['cash', 'fund', 'stock'], true) || !sa_sections_ready() || !in_array($v, ['food', 'book', 'both'], true)) flash(t('err.access_denied'), 'error');
        else { if ($v !== 'food') book_twin_ensure((int)$u['event_id'] === ev_base() ? ev_base() : 0); $pdo->prepare('UPDATE users SET sections = ? WHERE id = ?')->execute([$v, (int)$u['id']]); flash(t('users.perm_changed')); }
    } elseif ($action === 'perm' && $u['role'] === 'user' && in_array($_POST['pay_perm'] ?? '', ['cash', 'online', 'both'], true)) {
        $pdo->prepare('UPDATE users SET pay_perm = ? WHERE id = ?')->execute([$_POST['pay_perm'], $id]);
        flash(t('users.perm_changed'));
    }
    return true;
}

function perm_label(string $p): string { return $p === 'both' ? t('perm.both') : t('pay.' . $p); }

/** Table of users. $showStall: show the stall column (super admin) */
function render_users_table(array $users, array $me, bool $showStall): void { ?>
  <div class="st-wrap"><table class="rtable users-tbl">
    <thead><tr><th><?= e(t('th.name')) ?></th><th><?= e(t('th.username')) ?></th><th><?= e(t('th.role')) ?></th>
      <?php if ($showStall): ?><th><?= e(t('common.stall')) ?></th><?php endif; ?><th><?= e(t('cat.category')) ?></th>
      <th><?= e(t('th.permission')) ?></th><th><?= e(t('th.password')) ?> <?php pw_gate_button(); ?></th><th><?= e(t('th.status')) ?></th><?php if ($showStall): ?><th><?= e(t('th.new_password')) ?></th><?php endif; ?><th></th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): ?>
      <tr class="<?= $u['is_active'] ? '' : 'row-off' ?>">
        <td data-label="<?= e(t('th.name')) ?>"><b><?= e($u['name']) ?></b></td>
        <td data-label="<?= e(t('th.username')) ?>" class="mono"><?= e($u['username']) ?></td>
        <td data-label="<?= e(t('th.role')) ?>"><span class="badge b-blue"><?= e(t('role.' . $u['role'])) ?></span></td>
        <?php if ($showStall): ?><td data-label="<?= e(t('common.stall')) ?>"><?php if ($u['role'] === 'auditor' && audit_ready()): $an = audit_stall_choices(); $ai = auditor_stall_ids((int)$u['id']); echo $ai ? e(implode(', ', array_map(fn($x) => $an[$x]['name'] ?? '—', $ai))) : '—'; elseif ($u['role'] === 'tech' && chat_ready()): $an = audit_stall_choices(); $ai = tech_stall_ids((int)$u['id']); echo $ai ? e(implode(', ', array_map(fn($x) => $an[$x]['name'] ?? '—', $ai))) : '—'; elseif ($u['role'] === 'mgodown'): require_once __DIR__ . '/mfg.php'; echo '🏭 ' . e(t('role.maker')) . ': ' . e(mfg_link_names((int)$u['id'])); else: ?><?= e($u['stall_name'] ?? '—') ?><?php if ($u['role'] === 'stall_admin' && count(ctry_all()) > 1): ?><div class="muted small">🌍 <?= e(ctry_label((int)$u['stall_id'])) ?></div><?php endif; if ($u['role'] === 'stall_admin' && kt_on((int)$u['stall_id'])): ?><div class="muted small">👨‍🍳 <?= e(t('role.kitchen')) ?>: <?= e(t('common.yes')) ?></div><?php endif; endif; ?></td><?php endif; ?>
        <td data-label="<?= e(t('cat.category')) ?>">
          <?php if ($u['role'] === 'stall_admin' && $showStall && admincats_ready()):
              $sc = stall_cats((int)$u['stall_id']); $mine = ($u['admin_cats'] ?? null) === null ? $sc : array_values(array_filter(explode(',', (string)$u['admin_cats']), 'strlen')); ?>
            <?php if (!$sc): ?><span class="muted small"><?= e(t('cat.admin_stall_none')) ?></span><?php else: ?>
            <form method="post" class="adm-cats"><?= csrf_field() ?><input type="hidden" name="action" value="admin_cats"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
              <?php foreach ($sc as $c): ?><label class="cat-chip mini <?= cat_is_on($c) ? '' : 'off' ?>"><input type="checkbox" name="admin_cats[]" value="<?= e($c) ?>" <?= in_array($c, $mine, true) ? 'checked' : '' ?>> <?= e(cat_icon($c)) ?> <?= e(cat_name($c)) ?></label><?php endforeach; ?>
              <button class="btn btn-ghost btn-sm"><?= e(t('common.save')) ?></button>
            </form>
            <?php endif; ?>
          <?php elseif (!empty($u['category']) && cat_valid($u['category'])): ?><span class="badge b-amber<?= cat_is_on($u['category'], (int)($u['stall_id'] ?? 0)) ? '' : ' b-off' ?>"><?= e(cat_icon($u['category'])) ?> <?= e(cat_name($u['category'])) ?></span>
            <?php if ($u['role'] === 'user' && uec_ready()): $uid_ = (int)$u['id']; $sidU = (int)($u['stall_id'] ?? 0);
                foreach (array_slice(user_cats($uid_), 1) as $xc): ?> <span class="badge b-amber"><?= e(cat_icon($xc)) ?> <?= e(cat_name($xc)) ?></span><?php endforeach;
                $cand = !ucat_can_edit() ? [] : array_values(array_filter(stall_cats($sidU), fn($c) => $c !== $u['category'] && cat_mode($c) === cat_mode((string)$u['category']) && cat_is_on($c, $sidU) && cat_in_scope($c)));   // the stall admin only sees the categories
                if ($cand): $mineX = array_slice(user_cats($uid_), 1); ?>
              <details class="ucat-edit"><summary><?= e(t('ucat.more')) ?></summary>
                <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="ucats"><input type="hidden" name="id" value="<?= $uid_ ?>">
                  <?php foreach ($cand as $c): ?><label class="cat-chip mini"><input type="checkbox" name="cats[]" value="<?= e($c) ?>" <?= in_array($c, $mineX, true) ? 'checked' : '' ?>> <?= e(cat_icon($c)) ?> <?= e(cat_name($c)) ?></label><?php endforeach; ?>
                  <button class="btn btn-ghost btn-sm"><?= e(t('common.save')) ?></button>
                </form></details>
            <?php endif; endif; ?>
          <?php else: ?><span class="muted">—</span><?php endif; ?>
        </td>
        <td data-label="<?= e(t('th.permission')) ?>">
          <?php if ($u['role'] === 'user'): ?>
          <form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="perm"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
            <select name="pay_perm" onchange="this.form.submit()" aria-label="<?= e(t('th.permission')) ?>">
              <?php foreach (['both', 'cash', 'online'] as $p): ?><option value="<?= $p ?>" <?= $u['pay_perm'] === $p ? 'selected' : '' ?>><?= e(perm_label($p)) ?></option><?php endforeach; ?>
            </select></form>
          <?php elseif ($u['role'] === 'auditor' && $showStall && audit_ready()): $aiSel = auditor_stall_ids((int)$u['id']); $aSec = in_array($u['sections'] ?? '', ['food', 'book'], true) ? $u['sections'] : 'both'; ?>
          <details class="aud-edit"><summary class="btn btn-ghost btn-sm">✏️ <?= e(t('au.edit_stalls')) ?></summary>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="aud_stalls"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
              <?= audit_stall_picker('audEdit' . (int)$u['id'], $aiSel, $aSec) ?><button class="btn btn-primary btn-sm"><?= e(t('common.save')) ?></button></form></details>
          <?php elseif ($u['role'] === 'tech' && $showStall && chat_ready()): $tSel = tech_stall_ids((int)$u['id']); ?>
          <details class="aud-edit"><summary class="btn btn-ghost btn-sm">✏️ <?= e(t('tc.edit_stalls')) ?></summary>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="tech_stalls"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
              <?= tech_stall_picker('techEdit' . (int)$u['id'], $tSel) ?><button class="btn btn-primary btn-sm"><?= e(t('common.save')) ?></button></form></details>
          <?php elseif (in_array($u['role'], ['cash', 'fund', 'stock'], true) && $showStall && sa_sections_ready() && section_ready() && book_twin_of((int)$u['event_id']) > 0): $cs = in_array($u['sections'] ?? '', ['food', 'book'], true) ? $u['sections'] : 'both'; ?>
          <form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="cash_sec"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
            <select name="cash_sections" onchange="this.form.submit()" aria-label="<?= e(t('ss.label')) ?>">
              <option value="food" <?= $cs === 'food' ? 'selected' : '' ?>>🍽 <?= e(t('msa.food')) ?></option><option value="book" <?= $cs === 'book' ? 'selected' : '' ?>>📚 <?= e(t('msa.book')) ?></option><option value="both" <?= $cs === 'both' ? 'selected' : '' ?>>🍽📚 <?= e(t('msa.both')) ?></option>
            </select></form>
          <?php else: ?><span class="muted">—</span><?php endif; ?>
        </td>
        <td data-label="<?= e(t('th.password')) ?>">
          <?php if (in_array($u['role'], RESET_ROLES, true) && $u['pw_plain'] !== null): ?><?= !empty($u['pw_locked']) ? '🔒 ' : '' ?><span class="pw mono"><?= e(pw_revealed() ? $u['pw_plain'] : '••••••') ?></span>
          <?php elseif (in_array($u['role'], RESET_ROLES, true) && empty($u['pw_locked'])): ?><span class="muted small"><?= e(t('users.pw_after_reset', ['time' => pw_reset_label()])) ?></span>
          <?php else: ?><span class="muted small">🔒 <?= e(t('users.pw_protected')) ?></span><?php endif; ?>
        </td>
        <td data-label="<?= e(t('th.status')) ?>"><span class="badge <?= $u['is_active'] ? 'b-green' : 'b-grey' ?>"><?= e($u['is_active'] ? t('common.active') : t('users.disabled')) ?></span></td>
        <?php if ($showStall): ?>
        <td data-label="<?= e(t('th.new_password')) ?>">
          <form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="password"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
            <input type="password" name="password" placeholder="<?= e(t('users.pw_ph')) ?>" minlength="6" required autocomplete="new-password">
            <button class="btn btn-ghost btn-sm"><?= e(t('users.set')) ?></button></form>
        </td>
        <?php endif; ?>
        <td class="actions"><div class="ua">
          <?php if ($showStall): ?><div class="ua-ic">
          <a class="btn btn-ghost btn-sm ua-editlink" href="<?= e(url('super/users.php?edit=' . (int)$u['id'])) ?>#userForm" title="<?= e(t('users.edit')) ?>" aria-label="<?= e(t('users.edit')) ?>">✏️</a>
          <?php if ((int)$u['id'] !== (int)$me['id'] && $u['role'] !== 'super_admin'): ?>
          <form method="post" class="inline" onsubmit="return confirm('<?= e(t('users.confirm_delete', ['name' => $u['username']])) ?>')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
            <button class="btn btn-ghost btn-sm ua-del" title="<?= e(t('users.delete')) ?>" aria-label="<?= e(t('users.delete')) ?>">🗑</button></form>
          <?php endif; ?></div>
          <?php endif; ?>
          <?php if ((int)$u['id'] !== (int)$me['id'] && ($showStall || $u['role'] !== 'tech' || tech_only_of((int)$u['id'], (int)($me['stall_id'] ?? 0)))): ?>
          <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
            <button class="btn btn-ghost btn-sm"><?= e($u['is_active'] ? t('users.disable') : t('users.enable')) ?></button></form>
          <?php endif; ?>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
<?php }

/** Create-user form. $stalls: stalls to choose from (super admin), or null for a stall admin (own stall) */
function render_user_form(array $me, ?array $stalls, ?array $edit = null): void { $roles = creatable_roles($me); if ($stalls !== null) { ctry_ensure(); }
  $ev = fn(string $k) => $edit ? (string)($edit[$k] ?? '') : '';   // EDIT: the same form, filled with the user
  $eRole = $ev('role'); $roleLock = $edit && (!in_array($eRole, ['stall_admin', 'user', 'seller', 'kitchen', 'waiter'], true) || (int)$edit['id'] === (int)$me['id']);
  $eCats = ($edit && $eRole === 'user' && function_exists('user_cats')) ? user_cats((int)$edit['id']) : ($edit && $ev('category') !== '' ? [$ev('category')] : []);
  $eAdm = ($edit && $eRole === 'stall_admin') ? (($edit['admin_cats'] ?? null) === null ? null : array_filter(explode(',', (string)$edit['admin_cats']), 'strlen')) : null;
  ?>
  <form method="post" class="form-row" id="userForm">
    <?= csrf_field() ?><input type="hidden" name="action" value="<?= $edit ? 'update' : 'add' ?>"><?php if ($edit): ?><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>"><?php endif; ?>
    <label class="field grow"><span><?= e(t('th.name')) ?></span><input name="name" required maxlength="100" value="<?= e($ev('name')) ?>"></label>
    <label class="field"><span><?= e(t('th.username')) ?></span><input name="username" required maxlength="30" autocomplete="off" value="<?= e($ev('username')) ?>"></label>
    <label class="field"><span><?= e(t('login.password')) ?></span><input type="text" name="password" minlength="6" autocomplete="off" placeholder="<?= e(t($edit ? 'users.pw_keep' : 'users.pw_auto')) ?>"></label>
    <label class="field"><span><?= e(t('th.role')) ?></span>
      <select name="role" id="roleSel" <?= $roleLock ? 'disabled' : '' ?>><?php foreach ($roles as $r): ?><option value="<?= $r ?>" <?= $eRole === $r ? 'selected' : '' ?>><?= e(t('role.' . $r)) ?></option><?php endforeach; ?></select><?php if ($roleLock): ?><input type="hidden" name="role" value="<?= e($eRole) ?>"><?php endif; ?></label>
    <?php if ($stalls !== null): ?>
    <label class="field"><span><?= e(t('common.stall')) ?></span>
      <select name="stall_id" id="stallSel"><?php foreach ($stalls as $s): ?><option value="<?= (int)$s['id'] ?>" <?= $edit && (int)$edit['stall_id'] === (int)$s['id'] ? 'selected' : '' ?> data-cats="<?= e(implode(',', stall_cats_on((int)$s['id']))) ?>" data-acats="<?= e(implode(',', stall_cats((int)$s['id']))) ?>"<?php if (ctry_ready()): ?> data-ctry="<?= (int)(ctry_alt((int)$s['id']) ?: (ctry_home()['id'] ?? 0)) ?>"<?php endif; ?><?php if (kt_on((int)$s['id'])): ?> data-kit="1"<?php endif; ?><?php if (dn_on((int)$s['id'])): ?> data-ord="1"<?php endif; ?>><?= e($s['name']) ?> (<?= e(stall_type_t($s['type'])) ?>)</option><?php endforeach; ?></select></label>
    <?php endif; ?>
    <?php if ($stalls !== null && ctry_ready()): ?>
    <label class="field" id="ctryField" hidden><span>🌍 <?= e(t('cp.country')) ?></span>
      <select name="country_id" id="ctrySel" disabled><?php foreach (ctry_ensure() as $cr): ?><option value="<?= (int)$cr['id'] ?>"><?= e($cr['name'] . ' (' . $cr['currency'] . ')') ?></option><?php endforeach; ?></select></label><p class="muted small" id="ctryNote" style="flex-basis:100%;margin:0" hidden>🌍 <?= e(t('cp.user_note')) ?></p>
    <script>(function(){var r=document.getElementById('roleSel'),f=document.getElementById('ctryField'),c=document.getElementById('ctrySel'),s=document.getElementById('stallSel');if(!r||!f||!s)return;   // Stall Admin: the country of the chosen stall
      var pick=function(){var o=s.options[s.selectedIndex];if(o&&o.getAttribute('data-ctry'))c.value=o.getAttribute('data-ctry');},u=function(){var on=r.value==='stall_admin';f.hidden=!on;document.getElementById('ctryNote').hidden=!on;c.disabled=!on;};
      s.addEventListener('change',pick);r.addEventListener('change',u);pick();u();})();</script>
    <?php endif; ?>
    <?php if ($stalls !== null && kt_ready() && !is_book()): ?>
    <label class="field" id="kitField" hidden><span>👨‍🍳 <?= e(t('role.kitchen')) ?></span>
      <select name="kitchen_on" id="kitSel" disabled><option value="0"><?= e(t('common.no')) ?></option><option value="1"><?= e(t('common.yes')) ?></option></select></label>
    <?php if (dn_ready() && !is_book()): ?><label class="field" id="ordField" hidden><span>🍽 <?= e(t('role.waiter')) ?></span>
      <select name="order_on" id="ordSel" disabled><option value="0"><?= e(t('common.no')) ?></option><option value="1"><?= e(t('common.yes')) ?></option></select></label><?php endif; ?>
    <p class="muted small" id="kitNote" style="flex-basis:100%;margin:0" hidden></p>
    <script>(function(){var r=document.getElementById('roleSel'),f=document.getElementById('kitField'),k=document.getElementById('kitSel'),n=document.getElementById('kitNote'),s=document.getElementById('stallSel'),of=document.getElementById('ordField'),ok=document.getElementById('ordSel');if(!r||!f||!s)return;
      var L=<?= json_encode(['o' => t('dn.form_note'), 'ok' => t('dn.form_kit'), 'ox' => t('dn.form_none'), 'a' => t('kt.form_note'), 'k' => t('kt.form_kit'), 'x' => t('kt.form_none')], JSON_UNESCAPED_UNICODE) ?>;
      var pick=function(){var o=s.options[s.selectedIndex];k.value=o&&o.getAttribute('data-kit')?'1':'0';if(ok)ok.value=o&&o.getAttribute('data-ord')?'1':'0';};   // Stall Admin: what his stall has now
      var u=function(){var a=r.value==='stall_admin',wt=r.value==='waiter',kit=r.value==='kitchen'||wt,at=wt?'data-ord':'data-kit',any=false;f.hidden=!a;k.disabled=!a;if(of){of.hidden=!a||k.value!=='1';ok.disabled=of.hidden;}   // Order person: only with Kitchen person Yes
        Array.prototype.forEach.call(s.options,function(o){var off=kit&&!o.getAttribute(at);o.disabled=off;o.hidden=off;if(!off&&any===false)any=o;});   // Kitchen person: only the stalls with Yes
        if(kit&&any&&s.options[s.selectedIndex].disabled){s.value=any.value;s.dispatchEvent(new Event('change'));}
        n.hidden=!(a||kit);n.textContent=wt?'🍽 '+(any?L.ok:L.ox):'👨‍🍳 '+(a?L.a+(of&&!of.hidden?' '+L.o:''):(any?L.k:L.x));};
      s.addEventListener('change',function(){pick();u();});r.addEventListener('change',u);k.addEventListener('change',u);pick();u();})();</script>
    <?php endif; ?>
    <?php $formCats = $stalls === null ? array_values(array_filter(stall_cats_on((int)$me['stall_id']), 'cat_in_scope')) : cats_on(); if ($edit && $ev('category') !== '' && !in_array($ev('category'), $formCats, true) && cat_valid($ev('category'))) $formCats[] = $ev('category'); ?>
    <label class="field" id="catField"><span><?= e(t('cat.category')) ?></span>
      <select name="category" id="catSel"><?php foreach ($formCats as $c): ?><option value="<?= e($c) ?>" <?= $ev('category') === $c ? 'selected' : '' ?>><?= e(cat_name($c)) ?></option><?php endforeach; ?></select></label>
    <?php if (uec_ready()): ?>
    <fieldset class="field" id="multiCatField" hidden><legend><?= e(t('cat.category')) ?></legend>
      <?php foreach ($formCats as $c): ?><label class="cat-chip mini" data-bc="<?= cat_mode($c) === 'barcode' ? '1' : '' ?>" data-cat="<?= e($c) ?>"><input type="checkbox" name="cats[]" value="<?= e($c) ?>" <?= in_array($c, $eCats, true) ? 'checked' : '' ?> disabled> <?= e(cat_icon($c)) ?> <?= e(cat_name($c)) ?></label><?php endforeach; ?>
      <small class="muted"><?= e(t('ucat.form_note')) ?></small>
    </fieldset>
    <?php endif; ?>
    <?php if ($stalls !== null && admincats_ready()): ?>
    <fieldset class="field adm-cats-field" id="adminCatsField" hidden><legend><?= e(t('cat.admin_perm')) ?></legend>
      <?php foreach (cat_all() as $c): ?><label class="cat-chip mini" data-cat="<?= e($c) ?>"><input type="checkbox" name="admin_cats[]" value="<?= e($c) ?>" <?= ($eAdm === null || in_array($c, $eAdm, true)) ? 'checked' : '' ?>> <?= e(cat_icon($c)) ?> <?= e(cat_name($c)) ?></label><?php endforeach; ?>
      <small class="muted"><?= e(t('cat.admin_note')) ?></small>
    </fieldset>
    <?php endif; ?>
    <label class="field"><span><?= e(t('th.permission')) ?></span>
      <select name="pay_perm"><?php foreach (['both', 'cash', 'online'] as $p): ?><option value="<?= $p ?>" <?= $ev('pay_perm') === $p ? 'selected' : '' ?>><?= e(perm_label($p)) ?></option><?php endforeach; ?></select></label>
    <?php if ($stalls !== null && sa_sections_ready() && section_ready()): $dflt = ($edit && in_array($ev('sections'), ['food', 'book', 'both'], true)) ? $ev('sections') : ($edit ? 'both' : (is_book() ? 'book' : 'food')); ?>
    <label class="field" id="cashSecField" hidden><span><?= e(t('ss.label')) ?></span>
      <select name="staff_sections"><option value="food" <?= $dflt === 'food' ? 'selected' : '' ?>>🍽 <?= e(t('msa.food')) ?></option><option value="book" <?= $dflt === 'book' ? 'selected' : '' ?>>📚 <?= e(t('msa.book')) ?></option><option value="both" <?= $dflt === 'both' ? 'selected' : '' ?>>🍽📚 <?= e(t('msa.both')) ?></option></select></label>
    <?php endif; ?>
    <?php if ($stalls !== null && audit_ready()): ?><div id="audWrap" hidden><?= audit_stall_picker('audNew', $edit && $eRole === 'auditor' ? auditor_stall_ids((int)$edit['id']) : [], $edit && in_array($ev('sections'), ['food', 'book', 'both'], true) && $eRole === 'auditor' ? $ev('sections') : (is_book() ? 'book' : 'food')) ?></div><?php endif; ?>
    <?php if ($stalls !== null && chat_ready()): ?><div id="techWrap" hidden><?= tech_stall_picker('techNew', $edit && $eRole === 'tech' ? tech_stall_ids((int)$edit['id']) : []) ?></div><?php endif; ?>
    <?php if (in_array('mgodown', $roles, true)): $mkAll = mfg_makers(db()); $mkSel = $edit && $eRole === 'mgodown' ? mfg_links((int)$edit['id']) : []; ?>
    <fieldset class="field adm-cats-field" id="makerField" hidden><legend>🏭 <?= e(t('role.maker')) ?></legend>
      <?php foreach ($mkAll as $mi => $mn): ?><label class="cat-chip mini"><input type="checkbox" name="makers[]" value="<?= (int)$mi ?>" <?= in_array((int)$mi, $mkSel, true) ? 'checked' : '' ?>> <?= e($mn) ?></label><?php endforeach; ?>
      <small class="muted"><?= e(t($mkAll ? 'mfg.makers_note' : 'mfg.makers_none')) ?></small>
    </fieldset>
    <?php endif; ?>
    <div class="field-actions"><button class="btn btn-primary"><?= e(t($edit ? 'users.btn_save' : 'users.btn_add')) ?></button><?php if ($edit): ?> <a class="btn btn-ghost" href="<?= e(url('super/users.php')) ?>"><?= e(t('common.cancel')) ?></a><?php endif; ?></div>
  </form>
  <script>(function(){var r=document.getElementById('roleSel'),w=document.getElementById('audWrap');if(r&&w){var u=function(){w.hidden=r.value!=='auditor';};r.addEventListener('change',u);u();}})();</script>
  <script>(function(){var r=document.getElementById('roleSel'),w=document.getElementById('techWrap');if(r&&w){var u=function(){w.hidden=r.value!=='tech';var c=w.querySelectorAll('input');for(var i=0;i<c.length;i++)c[i].disabled=r.value!=='tech';};r.addEventListener('change',u);u();}})();</script>
  <script>(function(){var r=document.getElementById('roleSel'),f=document.getElementById('cashSecField');if(r&&f){var u=function(){f.hidden=['cash','fund','stock'].indexOf(r.value)<0;};r.addEventListener('change',u);u();}})();</script>
  <script>(function(){var r=document.getElementById('roleSel'),m=document.getElementById('makerField'),s=document.getElementById('stallSel');if(!r)return;var p=r.form.querySelector('[name=pay_perm]');var u=function(){var no=['maker','mgodown','packer'].indexOf(r.value)>-1;if(m)m.hidden=r.value!=='mgodown';if(s)s.closest('.field').hidden=no;if(p)p.closest('.field').hidden=no||r.value==='kitchen'||r.value==='waiter'||r.value==='tech';};r.addEventListener('change',u);u();   /* these roles have no stall and take no money */
  })();</script>
  <?php if (!$formCats): ?><p class="muted small">⚠️ <?= e(t($stalls === null ? 'cat.none_stall' : 'cat.none_on')) ?></p><?php endif; ?>
  <script>(function(){var r=document.getElementById('roleSel'),f=document.getElementById('catField');if(r&&f){var u=function(){f.hidden=!(r.value==='user'||r.value==='seller');};r.addEventListener('change',u);u();}
    var af=document.getElementById('adminCatsField');   // stall admin: tick the categories he manages (only those of the chosen stall)
    var ss=document.getElementById('stallSel'),cs=document.getElementById('catSel');
    if(af&&r){var ua=function(){af.hidden=r.value!=='stall_admin';};r.addEventListener('change',ua);ua();
      if(ss){var fa=function(keep){var ok=(ss.options[ss.selectedIndex].getAttribute('data-acats')||'').split(',');Array.prototype.forEach.call(af.querySelectorAll('label[data-cat]'),function(l){var on=ok.indexOf(l.getAttribute('data-cat'))>-1,cb=l.querySelector('input');l.hidden=!on;cb.disabled=!on;cb.checked=(keep===true)?(on&&cb.checked):on;});};ss.addEventListener('change',function(){fa(false);});fa(<?= $edit ? 'true' : 'false' ?>);}}   // super admin: only the categories ticked for the chosen stall can be picked
    if(ss&&cs){var fc=function(){var ok=(ss.options[ss.selectedIndex].getAttribute('data-cats')||'').split(',');var first=null;Array.prototype.forEach.call(cs.options,function(o){var on=ok.indexOf(o.value)>-1;o.disabled=!on;o.hidden=!on;if(on&&first===null)first=o;});if(cs.selectedOptions.length&&cs.selectedOptions[0].disabled&&first)cs.value=first.value;};ss.addEventListener('change',fc);fc();}})();</script>
  <script>(function(){   // Coupon Cashier of a stall with 2+ Scan & Delivery categories (or 2+ Barcode categories): tick the categories instead of picking one (one cashier, one cart)
    var r=document.getElementById('roleSel'),f=document.getElementById('multiCatField'),cf=document.getElementById('catField'),cs=document.getElementById('catSel'),ss=document.getElementById('stallSel');
    if(!r||!f||!cs)return;
    var BCm=<?= json_encode(array_values(array_filter(cat_all(), fn($c) => cat_mode($c) === 'barcode'))) ?>;
    function run(){
      var ok=ss?(ss.options[ss.selectedIndex].getAttribute('data-cats')||'').split(','):<?= json_encode($stalls === null ? $formCats : []) ?>;
      var scan=ok.filter(function(c){return c&&BCm.indexOf(c)<0;}),bcl=ok.filter(function(c){return c&&BCm.indexOf(c)>-1;});
      var multi=r.value==='user'&&(scan.length>=2||bcl.length>=2);   // 2+ categories of the same order system
      f.hidden=!multi;if(cf)cf.hidden=multi||!(r.value==='user'||r.value==='seller');cs.disabled=multi;
      Array.prototype.forEach.call(f.querySelectorAll('label[data-cat]'),function(l){var on=ok.indexOf(l.getAttribute('data-cat'))>-1,cb=l.querySelector('input');l.hidden=!on;cb.disabled=!(multi&&on);if(!(multi&&on))cb.checked=false;});   // every category of the stall is listed
    }
    f.addEventListener('change',function(e){   // Scan & Delivery categories can be combined with each other, Barcode categories with each other, never the two systems
      var cb=e.target;if(!cb||!cb.checked)return;var bc=cb.parentNode.getAttribute('data-bc')==='1';
      Array.prototype.forEach.call(f.querySelectorAll('label[data-cat]'),function(l){var o=l.querySelector('input');if(o!==cb&&((l.getAttribute('data-bc')==='1')!==bc))o.checked=false;});
    });
    r.addEventListener('change',run);if(ss)ss.addEventListener('change',function(){setTimeout(run,0);});run();
  })();</script>
  <script>(function(){   // Barcode system: such a category has no sellers - the role Seller cannot be chosen for it
    var BC=<?= json_encode(array_values(array_filter(cat_all(), fn($c) => cat_is_barcode($c)))) ?>,r=document.getElementById('roleSel'),cs=document.getElementById('catSel'),ss=document.getElementById('stallSel');
    if(!BC.length||!r||!cs)return;
    var so=null;Array.prototype.forEach.call(r.options,function(o){if(o.value==='seller')so=o;});
    function run(){
      var seller=r.value==='seller';
      Array.prototype.forEach.call(cs.options,function(o){if(seller&&BC.indexOf(o.value)>-1){o.disabled=true;o.hidden=true;o.dataset.bcoff='1';}else if(o.dataset.bcoff){o.disabled=false;o.hidden=false;delete o.dataset.bcoff;}});
      if(cs.selectedOptions.length&&cs.selectedOptions[0].disabled){for(var i=0;i<cs.options.length;i++){if(!cs.options[i].disabled){cs.selectedIndex=i;break;}}}
      if(so){   // Serving needs at least one non-Barcode category in the chosen stall (the first / selected option of the list is not what counts)
        var okc=ss?(ss.options[ss.selectedIndex].getAttribute('data-cats')||'').split(','):null,any=false;
        Array.prototype.forEach.call(cs.options,function(o){if(BC.indexOf(o.value)<0&&(!okc||okc.indexOf(o.value)>-1))any=true;});
        so.disabled=!any;so.hidden=!any;if(!any&&r.value==='seller')r.value='user';}
    }
    r.addEventListener('change',run);cs.addEventListener('change',run);if(ss)ss.addEventListener('change',function(){setTimeout(run,0);});run();
  })();</script>
  <p class="muted small"><?= e(t('users.form_note', ['time' => pw_reset_label()])) ?></p>
<?php }
