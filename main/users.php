<?php
// Main admin (owner only): staff logins with page permissions. Staff open any event but only see the ticked pages.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/main_ui.php';
$me = require_main_owner();
unset($_SESSION['main_ev']);
$pdo = db(); $ready = main_staff_ready();

$bready = function_exists('main_book_perms_ready') && main_book_perms_ready();
function mp_clean($arr, bool $book = false): string { return implode(',', array_values(array_filter(array_intersect(array_keys(MAIN_PERMS), array_map('strval', (array)$arr)), fn($k) => true))); }

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $a = $_POST['action'] ?? ''; $id = (int)($_POST['id'] ?? 0);
    $staff = null;
    if ($id) { $q = $pdo->prepare('SELECT * FROM main_admins WHERE id = ? AND is_owner = 0'); $q->execute([$id]); $staff = $q->fetch() ?: null; }   // never an owner
    if ($a === 'add') {
        $name = trim($_POST['name'] ?? ''); $un = trim($_POST['username'] ?? ''); $pw = (string)($_POST['password'] ?? '');
        $perms = mp_clean($_POST['perm'] ?? []); $permsB = $bready ? mp_clean($_POST['perm_book'] ?? [], true) : null;
        $dup = $pdo->prepare('SELECT COUNT(*) FROM main_admins WHERE UPPER(username) = ?'); $dup->execute([strtoupper($un)]);
        if ($name === '' || str_len($name) > 100) flash(t('users.err_name'), 'error');
        elseif (!preg_match('/^[A-Za-z0-9_.]{3,30}$/', $un)) flash(t('users.err_username'), 'error');
        elseif ((int)$dup->fetchColumn() > 0) flash(t('mp.err_dup'), 'error');
        elseif (strlen($pw) < 6) flash(t('users.err_password'), 'error');
        elseif ($perms === '' && ($permsB === null || $permsB === '')) flash(t('mp.err_none'), 'error');
        else {
            $pdo->prepare('INSERT INTO main_admins (name, username, password, is_owner, perms' . ($bready ? ', perms_book' : '') . ', is_active) VALUES (?,?,?,0,?' . ($bready ? ',?' : '') . ',1)')->execute(array_merge([$name, strtoupper($un), password_hash($pw, PASSWORD_DEFAULT), $perms], $bready ? [$permsB] : []));
            flash(t('mp.added'));
        }
    } elseif ($staff && $a === 'perms') {
        $perms = mp_clean($_POST['perm'] ?? []); $permsB = $bready ? mp_clean($_POST['perm_book'] ?? [], true) : null;
        if ($perms === '' && ($permsB === null || $permsB === '')) flash(t('mp.err_none'), 'error');
        else { $pdo->prepare('UPDATE main_admins SET perms = ?' . ($bready ? ', perms_book = ?' : '') . ' WHERE id = ?')->execute(array_merge([$perms], $bready ? [$permsB] : [], [$id])); flash(t('main.saved')); }
    } elseif ($staff && $a === 'password') {
        $pw = (string)($_POST['password'] ?? '');
        if (strlen($pw) < 6) flash(t('users.err_password'), 'error');
        else { $pdo->prepare('UPDATE main_admins SET password = ? WHERE id = ?')->execute([password_hash($pw, PASSWORD_DEFAULT), $id]); flash(t('main.saved')); }
    } elseif ($staff && $a === 'toggle') {
        $pdo->prepare('UPDATE main_admins SET is_active = 1 - is_active WHERE id = ?')->execute([$id]); flash(t('main.saved'));
    } elseif ($staff && $a === 'delete') {
        $pdo->prepare('DELETE FROM main_admins WHERE id = ? AND is_owner = 0')->execute([$id]); flash(t('main.saved'));
    }
    redirect('main/users.php');
}
$rows = $ready ? $pdo->query('SELECT * FROM main_admins WHERE is_owner = 0 ORDER BY id')->fetchAll() : [];

function mp_boxes(array $on, string $name = 'perm', bool $book = false): void { ?>
  <div class="perm-grid">
  <?php foreach (MAIN_PERMS as $k => $lk): if ($book && $k === 'ev_manage') continue; ?>
    <label class="chk"><input type="checkbox" name="<?= e($name) ?>[]" value="<?= e($k) ?>" <?= in_array($k, $on, true) ? 'checked' : '' ?>> <?= e(t($lk)) ?></label>
  <?php endforeach; ?>
  </div>
<?php }
/** both lists: the Food stall pages and the Book stall pages (own tick boxes + all / none buttons) */
function mp_both(array $food, array $bookOn, bool $bready): void { ?>
  <div class="mp-sec" data-box><h3 class="sub-title">🍽 <?= e(t('mp.pages_food')) ?></h3><?php mp_boxes($food); ?>
    <p><button type="button" class="btn btn-ghost btn-sm" data-all="1"><?= e(t('mp.all')) ?></button> <button type="button" class="btn btn-ghost btn-sm" data-all="0"><?= e(t('mp.none')) ?></button></p></div>
  <?php if ($bready): ?>
  <div class="mp-sec" data-box><h3 class="sub-title">📚 <?= e(t('mp.pages_book')) ?></h3><?php mp_boxes($bookOn, 'perm_book', true); ?>
    <p><button type="button" class="btn btn-ghost btn-sm" data-all="1"><?= e(t('mp.all')) ?></button> <button type="button" class="btn btn-ghost btn-sm" data-all="0"><?= e(t('mp.none')) ?></button></p></div>
  <?php else: ?><p class="alert alert-error"><?= e(t('mp.book_sql')) ?></p><?php endif; ?>
<?php }
render_header(t('mp.menu'), 'mainstaff');
?>
<h1 class="page-title"><?= e(t('mp.menu')) ?></h1>
<?php if (!$ready): ?><p class="alert alert-error"><?= e(t('mp.sql_needed')) ?></p><?php else: ?>
<p class="muted"><?= e(t('mp.intro')) ?></p>
<section class="card">
  <h2><?= e(t('mp.add_title')) ?></h2>
  <form method="post" autocomplete="off">
    <?= csrf_field() ?><input type="hidden" name="action" value="add">
    <div class="form-row">
      <label class="field"><span><?= e(t('th.name')) ?></span><input name="name" required maxlength="100"></label>
      <label class="field"><span><?= e(t('login.username')) ?></span><input name="username" required pattern="[A-Za-z0-9_.]{3,30}" autocapitalize="none" autocomplete="off"></label>
      <label class="field"><span><?= e(t('login.password')) ?></span><input type="text" name="password" required minlength="6" autocomplete="off"></label>
    </div>
    <?php mp_both(['dash'], ['dash'], $bready); ?>
    <div class="so-actions"><button class="btn btn-primary"><?= e(t('main.create')) ?></button></div>
  </form>
</section>
<section class="card">
  <h2><?= e(t('mp.list_title')) ?> <span class="muted">(<?= count($rows) ?>)</span></h2>
  <?php if (!$rows): ?><p class="empty"><?= e(t('mp.none_yet')) ?></p><?php endif; ?>
  <?php foreach ($rows as $r): $on = array_filter(explode(',', (string)$r['perms'])); ?>
  <details class="card-lite so-cat">
    <summary class="sub-title"><span><?= e($r['name']) ?> <span class="muted mono">· <?= e($r['username']) ?></span></span>
      <span class="badge <?= $r['is_active'] ? 'b-green' : 'b-grey' ?>"><?= e($r['is_active'] ? t('common.active') : t('users.disabled')) ?></span></summary>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="perms"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
      <?php $onB = $bready && $r['perms_book'] !== null ? array_filter(explode(',', (string)$r['perms_book'])) : $on; mp_both($on, $onB, $bready); ?>
      <div class="so-actions"><button class="btn btn-primary btn-sm"><?= e(t('common.save')) ?></button></div></form>
    <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:10px;align-items:end">
      <form method="post" style="display:flex;gap:6px"><?= csrf_field() ?><input type="hidden" name="action" value="password"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
        <input type="text" name="password" minlength="6" required placeholder="<?= e(t('main.new_pw')) ?>" autocomplete="off"><button class="btn btn-sm"><?= e(t('users.set')) ?></button></form>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-sm"><?= e($r['is_active'] ? t('users.disable') : t('users.enable')) ?></button></form>
      <form method="post" onsubmit="return confirm(<?= e(json_encode(t('mp.confirm_del'))) ?>)"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-danger btn-sm"><?= e(t('mp.delete')) ?></button></form>
    </div>
  </details>
  <?php endforeach; ?>
</section>
<script>
document.querySelectorAll('[data-all]').forEach(function (b) { b.addEventListener('click', function () { (b.closest('[data-box]') || b.closest('form')).querySelectorAll('input[type=checkbox]').forEach(function (c) { c.checked = b.dataset.all === '1'; }); }); });
</script>
<?php endif; ?>
<?php render_footer(); ?>
