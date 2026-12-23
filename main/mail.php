<?php
// Main admin (owner): e-mail sending setup. Saved in the database, so it moves with the database to any hosting: no file has to be edited.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/main_ui.php';
require_once __DIR__ . '/../includes/event_delete.php';
require_once __DIR__ . '/../includes/mailer.php';
$me = require_main_owner();
unset($_SESSION['main_ev']);
$pdo = db();
function mailset(string $k, string $v): void { db()->prepare('INSERT INTO app_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute([$k, $v]); }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $a = $_POST['action'] ?? '';
    if ($a === 'save') {
        $host = trim($_POST['host'] ?? ''); $port = (int)($_POST['port'] ?? 0); $sec = in_array($_POST['secure'] ?? '', ['tls', 'ssl', ''], true) ? $_POST['secure'] : 'tls';
        $user = trim($_POST['user'] ?? ''); $pass = (string)($_POST['pass'] ?? ''); $from = trim($_POST['from'] ?? '');
        if ($host !== '' && !preg_match('/^[A-Za-z0-9.-]{3,100}$/', $host)) flash(t('mail.err_host'), 'error');
        elseif ($host !== '' && ($port < 1 || $port > 65535)) flash(t('mail.err_port'), 'error');
        elseif ($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) flash(t('main.err_email'), 'error');
        else {
            mailset('mail_host', $host); mailset('mail_port', $host === '' ? '' : (string)$port); mailset('mail_secure', $sec); mailset('mail_user', $user); mailset('mail_from', $from);
            if ($pass !== '') mailset('mail_pass', str_replace(' ', '', $pass));   // an empty box keeps the saved password (Google shows the app password with spaces)
            if ($host === '') mailset('mail_pass', '');
            flash(t('main.saved'));
        }
    } elseif ($a === 'test') {
        $to = main_email((int)$me['id']);
        $err = send_mail($to, '[OMS] Test e-mail', "This is a test mail from the Order Management System.\nIf you can read it, event backups and verification codes will reach you.");
        flash($err === '' ? t('mail.test_ok', ['to' => $to]) : t('mail.test_fail') . ' (' . $err . ')', $err === '' ? 'success' : 'error');
    }
    redirect('main/mail.php');
}
$c = mail_cfg(); $set = $c['host'] !== '';
render_header(t('mail.menu'), 'mainmail');
?>
<h1 class="page-title"><?= e(t('mail.menu')) ?></h1>
<p class="muted"><?= e(t('mail.intro')) ?></p>
<section class="card">
  <p><?= $set ? '✅ ' . e(t('mail.on', ['host' => $c['host'], 'user' => $c['user']])) : '⚠️ ' . e(t('mail.off')) ?></p>
  <div class="toolbar"><div class="pills">
    <button type="button" class="pill" data-p="smtp.gmail.com|587|tls">Gmail</button>
    <button type="button" class="pill" data-p="smtp-relay.brevo.com|587|tls">Brevo</button>
    <button type="button" class="pill" data-p="smtp.office365.com|587|tls">Outlook / Office 365</button>
    <button type="button" class="pill" data-p="smtp.zoho.in|587|tls">Zoho</button>
  </div></div>
  <form method="post" autocomplete="off" id="mailF">
    <?= csrf_field() ?><input type="hidden" name="action" value="save">
    <div class="form-row">
      <label class="field"><span><?= e(t('mail.host')) ?></span><input name="host" value="<?= e($c['host']) ?>" placeholder="smtp.gmail.com" autocapitalize="none" spellcheck="false"></label>
      <label class="field"><span><?= e(t('mail.port')) ?></span><input name="port" type="number" value="<?= $c['port'] ?: '' ?>" placeholder="587"></label>
      <label class="field"><span><?= e(t('mail.secure')) ?></span><select name="secure"><option value="tls" <?= $c['secure'] === 'tls' || $c['secure'] === '' && !$set ? 'selected' : '' ?>>TLS (587)</option><option value="ssl" <?= $c['secure'] === 'ssl' ? 'selected' : '' ?>>SSL (465)</option><option value="" <?= $set && $c['secure'] === '' ? 'selected' : '' ?>><?= e(t('mail.none')) ?></option></select></label>
    </div>
    <div class="form-row">
      <label class="field"><span><?= e(t('mail.user')) ?></span><input name="user" value="<?= e($c['user']) ?>" placeholder="you@gmail.com" autocapitalize="none" autocomplete="off"></label>
      <label class="field"><span><?= e(t('mail.pass')) ?></span><input type="password" name="pass" placeholder="<?= $c['pass'] !== '' ? '•••••••• (' . e(t('mail.saved')) . ')' : '' ?>" autocomplete="new-password"></label>
      <label class="field"><span><?= e(t('mail.from')) ?></span><input name="from" value="<?= e($c['from']) ?>" placeholder="<?= e(t('mail.from_ph')) ?>" autocapitalize="none"></label>
    </div>
    <div class="so-actions"><button class="btn btn-primary"><?= e(t('common.save')) ?></button></div>
  </form>
  <form method="post" style="margin-top:12px"><?= csrf_field() ?><input type="hidden" name="action" value="test">
    <button class="btn"><?= e(t('mail.test')) ?> → <?= e(main_email((int)$me['id'])) ?></button></form>
</section>
<section class="card">
  <h2><?= e(t('mail.help_title')) ?></h2>
  <ol class="help-list">
    <li><?= e(t('mail.h1')) ?></li><li><?= e(t('mail.h2')) ?></li><li><?= e(t('mail.h3')) ?></li><li><?= e(t('mail.h4')) ?></li><li><?= e(t('mail.h5')) ?></li>
  </ol>
</section>
<script>
document.querySelectorAll('[data-p]').forEach(function (b) { b.addEventListener('click', function () { var p = b.dataset.p.split('|'), f = document.getElementById('mailF');
  f.host.value = p[0]; f.port.value = p[1]; f.secure.value = p[2]; }); });
</script>
<?php render_footer(); ?>
