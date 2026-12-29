<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/usermgmt.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/doc_export.php';
$me = require_login(['stall_admin', 'super_admin']);
$stall = stall_ctx($me, true);
$sid = (int)$stall['id'];
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    if ($action === 'add') {   // only a stall admin ticked by the super admin (Password protection page); always in his own stall. The password of a technical person is shown only now (it is not kept in the list)
        $err = $me['role'] === 'stall_admin' && sadd_ok((int)$me['id']) ? create_user($pdo, $me, $_POST, $newPw) : t('sadd.err_off');
        flash($err ?: (pw_revealed() || ($_POST['role'] ?? '') === 'tech' ? t('users.added_pw', ['pw' => $newPw]) : t('users.added')), $err ? 'error' : 'success');
    } else handle_user_action($pdo, ['role' => 'stall_admin', 'stall_id' => $sid, 'id' => $me['id']], $action);
    redirect('stall/users.php' . ($me['role'] === 'super_admin' ? '?stall=' . $sid : ''));
}

$catScope = cat_scope();   // a stall admin limited to some categories sees only their users / sellers
$catSel = in_array($_GET['cat'] ?? '', $catScope ?? cat_all(), true) ? $_GET['cat'] : '';   // '' = all categories
$st = $pdo->prepare('SELECT u.*, s.name AS stall_name FROM users u LEFT JOIN stalls s ON s.id = u.stall_id WHERE (u.stall_id = ? AND u.role IN ("user","seller"' . (kt_ready() ? ',"kitchen"' : '') . (dn_ready() ? ',"waiter"' : '') . ')' . (chat_ready() ? ' OR u.role = "tech" AND u.id IN (SELECT x.user_id FROM tech_stalls x WHERE x.stall_id = ' . $sid . ')' : '') . ')' . ($catSel ? " AND (u.category = '$catSel'" . (uec_ready() ? " OR u.id IN (SELECT x.user_id FROM user_extra_cats x WHERE x.cat_key = '$catSel')" : '') . ')' : '') . ($catScope !== null ? " AND (u.role IN ('kitchen','waiter','tech') OR u.category IN ('" . implode("','", $catScope) . "'))" : '') . ' ORDER BY u.category, u.role DESC, u.name');
$st->execute([$sid]); $users = $st->fetchAll();
if (($f = doc_requested()) !== '') {   // Word / PDF of the list (the same columns as the page)
    $rows = [];
    foreach ($users as $u) {
        $pw = in_array($u['role'], RESET_ROLES, true) && $u['pw_plain'] !== null ? (pw_revealed() ? (string)$u['pw_plain'] : '••••••') : '-';
        $rows[] = [$u['name'], $u['username'], t('role.' . $u['role']), (!empty($u['category']) && cat_valid($u['category'])) ? cat_name($u['category']) : '-', $u['role'] === 'user' ? perm_label((string)$u['pay_perm']) : '-', $pw, $u['is_active'] ? t('common.active') : t('users.disabled')];
    }
    doc_send($f, t('nav.users') . ' - ' . $stall['name'], $catSel ? t('cat.category') . ': ' . cat_name($catSel) : '', [['title' => t('users.all_title') . ' (' . count($users) . ')', 'head' => [t('th.name'), t('th.username'), t('th.role'), t('cat.category'), t('th.permission'), t('th.password'), t('th.status')],
        'rows' => $rows, 'align' => ['L', 'L', 'L', 'L', 'L', 'L', 'L']]], 'users-stall' . $sid . '-' . date('Y-m-d'));
}
render_header(t('nav.users'), 'users');
render_stall_bar($me, $stall, 'users');
?>
<div class="page-head"><h1 class="page-title"><?= e(t('nav.users')) ?></h1><?= doc_bar('stall/users.php') ?></div>
<?php if ($me['role'] === 'stall_admin' && sadd_ok((int)$me['id'])): ?>
<section class="card">
  <h2><?= e(t('users.add_title_super')) ?></h2>
  <?php render_user_form($me, null); ?>
</section>
<?php endif; ?>
<section class="card tblkeep">
  <h2><?= e(t('users.all_title')) ?> <span class="muted">(<?= count($users) ?>)</span></h2>
  <?= cat_chips(stall_cats_seen($sid, false), $catSel, true, $me['role'] === 'super_admin' ? 'stall=' . $sid : '') ?>
  <p class="muted small"><?= e(t('users.reset_note_stall', ['time' => pw_reset_label()])) ?></p>
  <?php render_users_table($users, ['id' => $me['id'], 'stall_id' => $sid], false); ?>
</section>
<?php render_footer(); ?>
