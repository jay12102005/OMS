<?php
// Personal login page of the MAIN admin (not linked from the normal login page). Works whether an event is active or not.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/main_ui.php';
if (is_main_admin()) redirect('main/index.php');
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $username = trim($_POST['username'] ?? ''); $pw = (string)($_POST['password'] ?? '');
    $st = db()->prepare('SELECT * FROM main_admins WHERE UPPER(username) = ?'); $st->execute([strtoupper($username)]);
    $row = $st->fetch(); $lockW = login_lock_wait('main', $username);
    if ($row && isset($row['is_active']) && !(int)$row['is_active']) { $row = null; }   // switched off
    if ($lockW > 0) { $error = login_locked_msg($lockW); }
    elseif ($row && (password_verify($pw, $row['password']) || password_verify(strtoupper($pw), $row['password']))) {
        login_ok('main', $username);
        session_regenerate_id(true);
        unset($_SESSION['user'], $_SESSION['main_ev']);
        $_SESSION['main'] = ['id' => (int)$row['id'], 'name' => $row['name'], 'username' => $row['username']];
        redirect('main/index.php');
    } else { $error = t('login.error'); login_fail('main', $username); }
}
render_header(t('main.login_title'));
?>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&display=swap" media="print" onload="this.media='all'">
<div class="mxw">
  <div class="mx-card">
    <svg class="mx-dec mx-tl" aria-hidden="true" viewBox="0 0 260 150"><path d="M0 0 H260 C200 40 120 30 70 80 C40 110 30 140 0 150Z" fill="#1a4fb4"/><path d="M0 0 H180 C140 30 90 30 50 60 C30 75 20 90 0 96Z" fill="#3a6ccc"/></svg>
    <svg class="mx-dec mx-dots" aria-hidden="true" viewBox="0 0 90 100"><circle cx="6" cy="14" r="2" fill="#f2b23a"/><circle cx="6" cy="28" r="2" fill="#f2b23a"/><circle cx="6" cy="42" r="2" fill="#f2b23a"/><circle cx="6" cy="56" r="2" fill="#f2b23a"/><circle cx="6" cy="70" r="2" fill="#f2b23a"/><circle cx="6" cy="84" r="2" fill="#f2b23a"/><circle cx="20" cy="14" r="2" fill="#f2b23a"/><circle cx="20" cy="28" r="2" fill="#f2b23a"/><circle cx="20" cy="42" r="2" fill="#f2b23a"/><circle cx="20" cy="56" r="2" fill="#f2b23a"/><circle cx="20" cy="70" r="2" fill="#f2b23a"/><circle cx="20" cy="84" r="2" fill="#f2b23a"/><circle cx="34" cy="14" r="2" fill="#f2b23a"/><circle cx="34" cy="28" r="2" fill="#f2b23a"/><circle cx="34" cy="42" r="2" fill="#f2b23a"/><circle cx="34" cy="56" r="2" fill="#f2b23a"/><circle cx="34" cy="70" r="2" fill="#f2b23a"/><circle cx="34" cy="84" r="2" fill="#f2b23a"/><circle cx="48" cy="14" r="2" fill="#f2b23a"/><circle cx="48" cy="28" r="2" fill="#f2b23a"/><circle cx="48" cy="42" r="2" fill="#f2b23a"/><circle cx="48" cy="56" r="2" fill="#f2b23a"/><circle cx="48" cy="70" r="2" fill="#f2b23a"/><circle cx="48" cy="84" r="2" fill="#f2b23a"/><circle cx="62" cy="14" r="2" fill="#f2b23a"/><circle cx="62" cy="28" r="2" fill="#f2b23a"/><circle cx="62" cy="42" r="2" fill="#f2b23a"/><circle cx="62" cy="56" r="2" fill="#f2b23a"/><circle cx="62" cy="70" r="2" fill="#f2b23a"/><circle cx="62" cy="84" r="2" fill="#f2b23a"/><circle cx="76" cy="14" r="2" fill="#f2b23a"/><circle cx="76" cy="28" r="2" fill="#f2b23a"/><circle cx="76" cy="42" r="2" fill="#f2b23a"/><circle cx="76" cy="56" r="2" fill="#f2b23a"/><circle cx="76" cy="70" r="2" fill="#f2b23a"/><circle cx="76" cy="84" r="2" fill="#f2b23a"/></svg>
    <svg class="mx-dec mx-br" aria-hidden="true" viewBox="0 0 200 120"><path d="M200 120 H0 C60 90 120 100 160 50 C180 25 190 10 200 0Z" fill="#eaf0fb"/></svg>
    <div class="mx-in">
      <img class="mx-logo" src="<?= e(url('assets/logo.png')) ?>" alt="Bhakti Namkeen">
      <h1 class="mx-title"><?= e(t('main.login_title')) ?></h1>
      <p class="mx-sub"><?= e(t('main.login_sub')) ?></p>
      <?php if ($error): ?><div class="mx-err" role="alert"><?= e($error) ?></div><?php endif; ?>
      <form method="post" autocomplete="on" class="mx-form">
        <?= csrf_field() ?>
        <label class="mx-lbl"><?= e(t('login.username')) ?>
          <span class="mx-fld"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="#1a4fb4" stroke-width="1.8" stroke-linecap="round"><path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4 21c0-4 4-6 8-6s8 2 8 6"/></svg>
            <input name="username" id="mUser" required autofocus autocomplete="username" autocapitalize="characters" spellcheck="false" placeholder="<?= e(t('login.ph_user')) ?>" value="<?= e(strtoupper($_POST['username'] ?? '')) ?>"></span></label>
        <label class="mx-lbl"><?= e(t('login.password')) ?>
          <span class="mx-fld mx-pw"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="#1a4fb4" stroke-width="1.8" stroke-linecap="round"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg>
            <input type="password" name="password" id="mPass" required autocomplete="current-password" spellcheck="false" placeholder="<?= e(t('login.ph_pass')) ?>">
            <button type="button" class="mx-eye" id="mEye" aria-label="<?= e(t('login.show_pw')) ?>" aria-pressed="false" data-show="<?= e(t('login.show_pw')) ?>" data-hide="<?= e(t('login.hide_pw')) ?>">
              <svg class="eye-on" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="#6b7690" stroke-width="1.8"><path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
              <svg class="eye-off" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="#6b7690" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" hidden><path d="M17.94 17.94A10.9 10.9 0 0 1 12 19c-6 0-10-7-10-7a19.8 19.8 0 0 1 5.06-5.94M9.9 4.24A10.9 10.9 0 0 1 12 5c6 0 10 7 10 7a19.8 19.8 0 0 1-3.17 4.19M1 1l22 22"/></svg>
            </button></span></label>
        <button class="mx-btn"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 17l5-5-5-5M15 12H3M15 4h4a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-4"/></svg><?= e(t('login.button')) ?></button>
      </form>
      <div class="mx-hr"></div>
      <nav class="mx-lang" aria-label="<?= e(t('common.language')) ?>">
        <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="#6b7690" stroke-width="1.7"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c3 3 3 15 0 18M12 3c-3 3-3 15 0 18"/></svg>
        <?php foreach (LANGS as $code => $name): ?><a href="<?= e(lang_url($code)) ?>" class="<?= $code === current_lang() ? 'active' : '' ?>" hreflang="<?= e($code) ?>" lang="<?= e($code) ?>"><?= e($name) ?></a><?php endforeach; ?>
      </nav>
    </div>
  </div>
</div>
<script>(function(){
  var u=document.getElementById('mUser'),p=document.getElementById('mPass'),e=document.getElementById('mEye');
  u.addEventListener('input',function(){var a=this.selectionStart,b=this.selectionEnd;this.value=this.value.toUpperCase();try{this.setSelectionRange(a,b);}catch(x){}});
  e.addEventListener('click',function(){var show=p.type==='password';p.type=show?'text':'password';e.setAttribute('aria-pressed',show?'true':'false');e.setAttribute('aria-label',show?e.dataset.hide:e.dataset.show);e.querySelector('.eye-on').hidden=show;e.querySelector('.eye-off').hidden=!show;p.focus();});
})();</script>
<?php render_footer(); ?>
