<?php
// Main admin: change his own password
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/main_ui.php';
require_once __DIR__ . '/../includes/event_delete.php';
$me = require_main();
unset($_SESSION['main_ev']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (($_POST['action'] ?? '') === 'email') {   // change e-mail: the login password must be typed twice
        $p1 = (string)($_POST['pw1'] ?? ''); $p2 = (string)($_POST['pw2'] ?? ''); $em = trim((string)($_POST['email'] ?? ''));
        if (!main_email_ready() || !main_is_owner()) flash(t('mp.sql_needed'), 'error');
        elseif (!filter_var($em, FILTER_VALIDATE_EMAIL) || strlen($em) > 150) flash(t('main.err_email'), 'error');
        elseif ($p1 === '' || $p1 !== $p2) flash(t('evdel.err_mismatch'), 'error');
        elseif (!main_pw_ok((int)$me['id'], $p1)) flash(t('main.err_current'), 'error');
        else { db()->prepare('UPDATE main_admins SET email = ? WHERE id = ?')->execute([$em, (int)$me['id']]); flash(t('main.email_changed')); }
        redirect('main/password.php');
    }
    $cur = (string)($_POST['current'] ?? ''); $new = (string)($_POST['password'] ?? '');
    $st = db()->prepare('SELECT password FROM main_admins WHERE id = ?'); $st->execute([(int)$me['id']]); $hash = (string)$st->fetchColumn();
    if (!(password_verify($cur, $hash) || password_verify(strtoupper($cur), $hash))) flash(t('main.err_current'), 'error');
    elseif (strlen($new) < 6) flash(t('users.err_password'), 'error');
    else { db()->prepare('UPDATE main_admins SET password = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), (int)$me['id']]); flash(t('main.pw_changed')); }
    redirect('main/password.php');
}
render_header(t('main.password'), 'mainpw');
?>
<h1 class="page-title"><?= e(t('main.password')) ?></h1>
<section class="card">
  <form method="post" class="form-row">
    <?= csrf_field() ?>
    <label class="field"><span><?= e(t('main.current_pw')) ?></span><input type="password" name="current" required autocomplete="current-password"></label>
    <label class="field"><span><?= e(t('main.new_pw')) ?></span><input type="password" name="password" required minlength="6" autocomplete="new-password"></label>
    <div class="field-actions"><button class="btn btn-primary"><?= e(t('common.save')) ?></button></div>
  </form>
</section>
<?php if (main_is_owner()): ?>
<h1 class="page-title"><?= e(t('main.email_title')) ?></h1>
<section class="card">
  <p class="muted"><?= e(t('main.email_now')) ?> <b><?= e(main_email((int)$me['id'])) ?></b> — <?= e(t('main.email_note')) ?> <a href="<?= e(url('main/mail.php')) ?>"><?= e(t('mail.menu')) ?></a></p>
  <?php if (!main_email_ready()): ?><p class="alert alert-error"><?= e(t('mp.sql_needed')) ?></p><?php else: ?>
  <form method="post" class="form-row" autocomplete="off">
    <?= csrf_field() ?><input type="hidden" name="action" value="email">
    <label class="field"><span><?= e(t('main.new_email')) ?></span><input type="email" name="email" required maxlength="150" autocomplete="off"></label>
    <label class="field"><span><?= e(t('evdel.pw1')) ?></span><input type="password" name="pw1" required autocomplete="current-password"></label>
    <label class="field"><span><?= e(t('evdel.pw2')) ?></span><input type="password" name="pw2" required autocomplete="off"></label>
    <div class="field-actions"><button class="btn btn-primary"><?= e(t('main.change_email')) ?></button></div>
  </form>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php render_footer(); ?>
