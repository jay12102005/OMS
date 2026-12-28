<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/usermgmt.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['super_admin']);
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    if ($action === 'add') {
        $err = create_user($pdo, $me, $_POST, $newPw);
        if ($err) flash($err, 'error'); else flash(t('users.added_pw', ['pw' => $newPw]));
    } elseif ($action === 'update') {   // the Edit button: the same form as a new user, filled with the user
        $eu = managed_user($pdo, $me, (int)($_POST['id'] ?? 0));
        if (!$eu) { flash(t('err.access_denied'), 'error'); redirect('super/users.php'); }
        $err = create_user($pdo, $me, $_POST, $newPw, $eu);
        if ($err) { flash($err, 'error'); redirect('super/users.php?edit=' . (int)$eu['id'] . '#userForm'); }
        flash($newPw !== null ? t('users.updated_pw', ['pw' => $newPw]) : t('users.updated'));
    } else handle_user_action($pdo, $me, $action);
    redirect('super/users.php');
}

$stalls = $pdo->query('SELECT id, name, type FROM stalls WHERE event_id = ' . ev() . ' AND is_active = 1 ORDER BY type, name')->fetchAll();
require_once __DIR__ . '/../includes/fund.php'; require_once __DIR__ . '/../includes/chat.php'; require_once __DIR__ . '/../includes/mfg.php';
$roles = array_merge(['super_admin', 'stall_admin'], cash_role_on() ? ['cash'] : [], ['stock'], fund_ready() ? ['fund'] : [], (function_exists('audit_ready') && audit_ready()) ? ['auditor'] : [], chat_ready() ? ['tech'] : [], mfg_ready() ? array_merge(['maker', 'mgodown'], mfg_pack_ready() ? ['packer'] : []) : [], kt_ready() && !is_book() ? ['kitchen'] : [], dn_ready() && !is_book() ? ['waiter'] : [], ['seller', 'user']);
$roleSel = in_array($_GET['role'] ?? '', $roles, true) ? $_GET['role'] : '';   // '' = all
$catSel = in_array($_GET['cat'] ?? '', cat_all(), true) ? $_GET['cat'] : '';   // '' = all categories
$st = $pdo->prepare('SELECT u.*, s.name AS stall_name FROM users u LEFT JOIN stalls s ON s.id = u.stall_id WHERE ' . section_users_sql() . ($roleSel ? ' AND u.role = ?' : '') . ($catSel ? " AND (u.category = '$catSel'" . (uec_ready() ? " OR u.id IN (SELECT x.user_id FROM user_extra_cats x WHERE x.cat_key = '$catSel')" : '') . ')' : '') . ' ORDER BY u.id');
$st->execute($roleSel ? [$roleSel] : []);
$users = $st->fetchAll();
$editU = ($_GET['edit'] ?? '') !== '' ? managed_user($pdo, $me, (int)$_GET['edit']) : null;   // Edit: the form below is filled with this user
render_header(t('nav.users'), 'users');
?>
<h1 class="page-title"><?= e(t('nav.users')) ?></h1>
<?php if (!fund_ready()): ?><div class="card" style="border-left:4px solid #d97706"><p><b>⚠ <?= e(t('role.fund')) ?>:</b> <?= e(t('fund.not_ready')) ?></p></div><?php endif; ?>
<section class="card">
  <h2><?= e($editU ? t('users.edit_title', ['name' => $editU['username']]) : t('users.add_title_super')) ?></h2>
  <?php render_user_form($me, $stalls, $editU); ?>
</section>
<section class="card">
  <h2><?= e(t('users.all_title')) ?> <span class="muted">(<?= count($users) ?>)</span></h2>
  <?= cat_chips(cat_all(), $catSel, true, $roleSel ? 'role=' . urlencode($roleSel) : '') ?>
  <form method="get" class="filters inline-filter"><input type="hidden" name="cat" value="<?= e($catSel) ?>">
    <label class="field"><span><?= e(t('th.role')) ?></span>
      <select name="role" onchange="this.form.submit()">
        <option value=""><?= e(t('common.all')) ?></option>
        <?php foreach ($roles as $r): ?><option value="<?= e($r) ?>" <?= $roleSel === $r ? 'selected' : '' ?>><?= e(t('role.' . $r)) ?></option><?php endforeach; ?>
      </select></label>
  </form>
  <p class="muted small"><?= e(t('users.reset_note', ['time' => pw_reset_label()])) ?></p>
  <?php render_users_table($users, $me, true); ?>
</section>
<?php render_footer(); ?>
