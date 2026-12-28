<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

if ($u = current_user()) redirect(home_for($u['role']));

$error = '';
$evs = active_events();   // every active event is open for login: the username decides the event (usernames are different in every event)
$aev = $evs ? true : null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $evs) {
    csrf_verify();
    $username = trim($_POST['username'] ?? ''); $pw = (string)($_POST['password'] ?? '');
    // the username is looked up in the active events only; the user belongs to ONE event, so nothing of another event is ever touched
    $st = db()->prepare('SELECT u.*, s.is_active AS stall_active FROM users u JOIN events ev ON ev.id = u.event_id AND ev.is_active = 1 LEFT JOIN stalls s ON s.id = u.stall_id WHERE (u.username = ? OR UPPER(u.username) = ?) AND u.is_active = 1');
    $st->execute([$username, strtoupper($username)]);
    $hits = []; $stallOff = false; $lockW = login_lock_wait('user', $username);   // too many wrong passwords for this username (or from this address): wait
    if ($lockW <= 0) foreach ($st->fetchAll() as $row) {
        if (!password_verify($pw, $row['password']) && !password_verify(strtoupper($pw), $row['password'])) continue;
        if ($row['stall_id'] === null || (int)$row['stall_active'] === 1) $hits[] = $row; else $stallOff = true;   // right password, but the stall is switched OFF
    }
    if ($lockW > 0) $error = login_locked_msg($lockW);
    elseif (count($hits) > 1) $error = t('login.dup');   // the same username AND password in two active events: cannot tell which one (the admin must change one)
    elseif ($hits) {
        $row = $hits[0]; login_ok('user', $username);
        $cashOff = false;   // the Cash Collection role is switched OFF for this event: the cash person cannot log in
        if ($row['role'] === 'cash') { try { $off = db()->prepare("SELECT v FROM event_settings WHERE event_id = ? AND k = 'cash_role_off'"); $off->execute([(int)$row['event_id']]); $cashOff = (string)$off->fetchColumn() === '1'; } catch (Throwable $e) { $cashOff = false; } }
        $sellerOff = false;   // the Serving (seller) role is switched OFF for this event: the seller cannot log in
        if ($row['role'] === 'seller') { try { $off = db()->prepare("SELECT v FROM event_settings WHERE event_id = ? AND k = 'seller_role_off'"); $off->execute([(int)$row['event_id']]); $sellerOff = (string)$off->fetchColumn() === '1'; } catch (Throwable $e) { $sellerOff = false; } }
        if ($sellerOff) $error = t('sro.off_login');
        elseif (!$cashOff) {
            session_regenerate_id(true);
            unset($_SESSION['main'], $_SESSION['main_ev']);
            $_SESSION['user'] = ['id' => (int)$row['id'], 'name' => $row['name'], 'username' => $row['username'], 'role' => $row['role'],
                'stall_id' => $row['stall_id'] !== null ? (int)$row['stall_id'] : null, 'event_id' => (int)$row['event_id'], 'slot' => reset_slot()];
            if (in_array($row['role'], SEC_ROLES, true) && ($row['sections'] ?? 'both') === 'book') book_twin_ensure((int)$row['event_id']);   // a Book-only super admin always has the Book section
            redirect(home_for($row['role']));
        }
        if (!$sellerOff) $error = t('cr.off_login');
    } elseif ($stallOff) { $error = t('stall.off_login');
    } else { $error = t('login.error'); login_fail('user', $username); }
}
// the splash (splash.php) is shown on this page the first time in a session; when it ends it is broken into pixels (assets/login-fx.js)
// the splash + pixel animation plays every time the login page is opened - except right after a logout (once) and when the page comes back after a wrong password
$anim = (bool)$evs && $_SERVER['REQUEST_METHOD'] !== 'POST' && empty($_SESSION['no_fx_once']);
unset($_SESSION['no_fx_once']);
$sb = '#e6dcca';   // colour of the splash (shown while the splash page loads)
if (count($evs) > 1) $sb = '#cfe8fb';
elseif ($evs) { require_once __DIR__ . '/includes/splash.php'; $__c = splash_theme((int)$evs[0]['id']); if ($__c) $sb = $__c['bg1']; }
$v = fn(string $f) => (int)@filemtime(__DIR__ . '/assets/' . $f);
render_header(t('login.title'));
?>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;500;600;700;800&family=Playfair+Display:ital,wght@1,700&display=swap" media="print" onload="this.media='all'">
<div class="lxw" id="lxw">
<?php if ($anim): ?><script>(function(){
  var nav = (performance.getEntriesByType && performance.getEntriesByType('navigation')[0]) || null;
  var reload = nav ? nav.type === 'reload' : (performance.navigation && performance.navigation.type === 1);
  if (reload) { addEventListener('load', function () { var u = document.getElementById('lgUser'); if (u) u.focus(); }); return; }   // refresh of the login page: only the page reloads, no splash / animation
  try { var last = +sessionStorage.getItem('lxFx') || 0; if (Date.now() - last < 12000) return; sessionStorage.setItem('lxFx', Date.now()); } catch (e) {}   // the same tab loading the login page twice within seconds: the animation plays only once
  if (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  var f = document.createElement('iframe'); f.id = 'lxSplash'; f.setAttribute('aria-hidden', 'true'); f.tabIndex = -1; f.title = ''; f.src = <?= json_encode(url('splash.php') . '?embed=1') ?>;
  f.style.cssText = 'position:fixed;inset:0;width:100%;height:100%;border:0;z-index:60;background:<?= e($sb) ?>';
  document.getElementById('lxw').appendChild(f); document.documentElement.classList.add('lx-anim');
})();</script><?php endif; ?>
  <div class="lx-card" id="lxCard">
    <header class="lx-head">
      <img class="lx-hero" src="<?= e(url('assets/lg-hero.jpg')) ?>?v=<?= $v('lg-hero.jpg') ?>" alt="" aria-hidden="true">
      <div class="lx-shade"></div>
      <img class="lx-hero-d" src="<?= e(url('assets/lg-hero-d.jpg')) ?>?v=<?= $v('lg-hero-d.jpg') ?>" alt="" aria-hidden="true">
      <div class="lx-shade lx-shade-d"></div>
      <!-- desktop only (>= 900px wide): wave band, dots, rings and the three food photos of the "Royal Blue desktop" design -->
      <svg class="lx-dwave" aria-hidden="true" viewBox="0 0 1440 900" preserveAspectRatio="none"><path d="M0 330 C260 220 430 400 720 240 C990 90 1170 230 1440 60 L1440 560 C1200 720 990 560 740 700 C500 840 300 700 0 860 Z" fill="#fff" opacity=".10" transform="translate(0 -46)"/><path d="M0 330 C260 220 430 400 720 240 C990 90 1170 230 1440 60 L1440 560 C1200 720 990 560 740 700 C500 840 300 700 0 860 Z" fill="#5d8be0" opacity=".18" transform="translate(0 46)"/><path d="M0 330 C260 220 430 400 720 240 C990 90 1170 230 1440 60" fill="none" stroke="#f2b23a" stroke-width="2" transform="translate(0 -16)" vector-effect="non-scaling-stroke"/><path d="M1440 560 C1200 720 990 560 740 700 C500 840 300 700 0 860" fill="none" stroke="#f2b23a" stroke-width="2" stroke-dasharray="2 8" stroke-linecap="round" transform="translate(0 16)" vector-effect="non-scaling-stroke"/><path d="M0 330 C260 220 430 400 720 240 C990 90 1170 230 1440 60 L1440 560 C1200 720 990 560 740 700 C500 840 300 700 0 860 Z" fill="#fff"/><path d="M0 330 C260 220 430 400 720 240 C990 90 1170 230 1440 60" fill="none" stroke="#e8eef9" stroke-width="10" transform="translate(0 12)" opacity=".7"/></svg>
      <svg class="lx-drings" aria-hidden="true" viewBox="0 0 400 400" fill="none" stroke="#5d8be0" stroke-width="1"><circle cx="200" cy="200" r="190"/><circle cx="200" cy="200" r="150" stroke-dasharray="2 6"/><circle cx="200" cy="200" r="110"/></svg>
      <svg class="lx-ddots" aria-hidden="true" viewBox="0 0 120 60"><g fill="#f2b23a" opacity=".75"><circle cx="6" cy="6" r="2"/><circle cx="6" cy="26" r="2"/><circle cx="6" cy="46" r="2"/><circle cx="26" cy="6" r="2"/><circle cx="26" cy="26" r="2"/><circle cx="26" cy="46" r="2"/><circle cx="46" cy="6" r="2"/><circle cx="46" cy="26" r="2"/><circle cx="46" cy="46" r="2"/><circle cx="66" cy="6" r="2"/><circle cx="66" cy="26" r="2"/><circle cx="66" cy="46" r="2"/><circle cx="86" cy="6" r="2"/><circle cx="86" cy="26" r="2"/><circle cx="86" cy="46" r="2"/><circle cx="106" cy="6" r="2"/><circle cx="106" cy="26" r="2"/><circle cx="106" cy="46" r="2"/></g></svg>
      <div class="lx-foods" aria-hidden="true"><span class="lx-fd s"><img src="<?= e(url('assets/lg-food1.jpg')) ?>" alt=""></span><span class="lx-fd b"><img src="<?= e(url('assets/lg-food2.jpg')) ?>" alt=""></span><span class="lx-fd s"><img src="<?= e(url('assets/lg-food3.jpg')) ?>" alt=""></span></div>
<?php if (count($evs) === 1): ?>
      <div class="lx-ev"><span class="lx-tag"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M3 10h18M8 3v4M16 3v4"/></svg><?= e(t('ev.event')) ?></span><?= e($evs[0]['name']) ?></div>
<?php elseif ($evs): ?>
      <div class="lx-ev lx-evs"><span class="lx-tag"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M3 10h18M8 3v4M16 3v4"/></svg><?= e(t('ev.events')) ?></span>
        <?php foreach ($evs as $x): ?><b><?= e($x['name']) ?></b><?php endforeach; ?></div>
<?php endif; ?>
      <h1 class="lx-brand"><?= e(t('app.brand')) ?></h1>
      <svg class="lx-arch" aria-hidden="true" viewBox="0 0 390 150" preserveAspectRatio="xMidYMax slice"><path d="M80 122 V118 A115 115 0 0 1 310 118 V122" fill="none" stroke="#f2b23a" stroke-width="1.5" stroke-dasharray="1.5 6" stroke-linecap="round" opacity="0.8"/><path d="M88 122 V118 A107 107 0 0 1 302 118 V122" fill="none" stroke="#f2b23a" stroke-width="2"/><path d="M0 122 H95 V118 A100 100 0 0 1 295 118 V122 H390 V150 H0Z" fill="#ffffff"/></svg>
    </header>
    <div class="lx-mid">
      <img class="lx-logo" id="lxLogo" src="<?= e(url('assets/lg-logo.png')) ?>?v=<?= $v('lg-logo.png') ?>" alt="Bhakti Namkeen">
      <div class="lx-ring"><img src="<?= e(url('assets/lg-namaste.png')) ?>?v=<?= $v('lg-namaste.png') ?>" alt="" aria-hidden="true"></div>
      <p class="lx-g1"><?= e(t('login.greet1')) ?></p>
      <span class="lx-g2"><?= e(t('login.greet2')) ?></span>
    </div>
<?php if ($error): ?><div class="lx-err" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if (!$evs): ?><div class="lx-err" role="alert"><?= e(t('ev.none_active')) ?></div><?php else: ?>
    <form method="post" autocomplete="on" class="lx-form" id="lgForm">
      <?= csrf_field() ?>
      <label class="lx-lbl"><?= e(t('login.username')) ?>
        <span class="lx-fld"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="#1a4fb4" stroke-width="1.8" stroke-linecap="round"><path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4 21c0-4 4-6 8-6s8 2 8 6"/></svg>
          <input name="username" id="lgUser" required <?= $anim ? '' : 'autofocus' ?> autocomplete="username" autocapitalize="characters" spellcheck="false" placeholder="<?= e(t('login.ph_user')) ?>" value="<?= e(strtoupper($_POST['username'] ?? '')) ?>"></span></label>
      <label class="lx-lbl"><?= e(t('login.password')) ?>
        <span class="lx-fld lx-pw"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="#1a4fb4" stroke-width="1.8" stroke-linecap="round"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg>
          <input type="password" name="password" id="lgPass" required autocomplete="current-password" autocapitalize="characters" spellcheck="false" placeholder="<?= e(t('login.ph_pass')) ?>">
          <button type="button" class="lx-eye" id="lgEye" aria-label="<?= e(t('login.show_pw')) ?>" aria-pressed="false" data-show="<?= e(t('login.show_pw')) ?>" data-hide="<?= e(t('login.hide_pw')) ?>">
            <svg class="eye-on" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="#5a6680" stroke-width="1.8"><path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
            <svg class="eye-off" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="#5a6680" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" hidden><path d="M17.94 17.94A10.9 10.9 0 0 1 12 19c-6 0-10-7-10-7a19.8 19.8 0 0 1 5.06-5.94M9.9 4.24A10.9 10.9 0 0 1 12 5c6 0 10 7 10 7a19.8 19.8 0 0 1-3.17 4.19M1 1l22 22"/></svg>
          </button></span></label>
      <button class="lx-btn"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 17l5-5-5-5M15 12H3M15 4h4a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-4"/></svg><?= e(t('login.title')) ?></button>
    </form>
<?php endif; ?>
    <nav class="lx-lang" aria-label="<?= e(t('common.language')) ?>">
      <?php foreach (LANGS as $code => $name): ?><a href="<?= e(lang_url($code)) ?>" class="<?= $code === current_lang() ? 'active' : '' ?>" hreflang="<?= e($code) ?>" lang="<?= e($code) ?>" <?= $code === current_lang() ? 'aria-current="true"' : '' ?>><?= e($name) ?></a><?php endforeach; ?>
    </nav>
  </div>
</div>
<?php if ($evs): ?><script>(function(){
  var u=document.getElementById('lgUser'),p=document.getElementById('lgPass'),e=document.getElementById('lgEye');
  // username: really converted to capitals. Password: shown in capitals (CSS) but sent as typed - the server accepts it as typed or in capitals, so older mixed-case passwords still work
  u.addEventListener('input',function(){var a=u.selectionStart,b=u.selectionEnd,v=u.value.toUpperCase();if(v!==u.value){u.value=v;try{u.setSelectionRange(a,b);}catch(x){}}});
  e.addEventListener('click',function(){
    var show=p.type==='password';p.type=show?'text':'password';
    e.setAttribute('aria-pressed',show?'true':'false');e.setAttribute('aria-label',show?e.dataset.hide:e.dataset.show);
    e.querySelector('.eye-on').hidden=show;e.querySelector('.eye-off').hidden=!show;p.focus();
  });
  if(u.value)u.value=u.value.toUpperCase();
})();</script><?php endif; ?>
<script>(function(){
  var w=document.getElementById('lxw'),c=document.getElementById('lxCard');
  function fit(){ w.classList.remove('lx-nobrand'); if(c.scrollHeight>c.clientHeight+1) w.classList.add('lx-nobrand'); }
  fit(); addEventListener('resize',fit); addEventListener('orientationchange',fit);
  if(document.fonts&&document.fonts.ready) document.fonts.ready.then(fit); addEventListener('load',fit);
})();</script>
<?php if ($anim): ?><script src="<?= e(url('assets/login-fx.js')) ?>?v=<?= $v('login-fx.js') ?>"></script><?php endif; ?>
<?php render_footer(); ?>
