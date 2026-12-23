<?php
require_once __DIR__ . '/includes/bootstrap.php';
$u = current_user();
$embed = isset($_GET['embed']);   // shown inside the login page (login.php): the login page breaks the splash into pixels when it ends
if (!$embed && !$u) redirect('login.php');   // a visitor who is not logged in never sees the splash on its own page: the login page plays it (with the animation)
$_SESSION['splash_seen'] = true;   // the splash is shown only once per session
$next = url($u ? home_for($u['role']) : 'login.php');
$v = fn(string $f) => (int)@filemtime(__DIR__ . '/assets/' . $f);   // a new image refreshes the browser cache
require_once __DIR__ . '/includes/splash.php';
// the event's own splash picture (uploaded by the main admin): the event of the logged-in user, else the active event
// several events active and nobody logged in: no event picture, only the Bhakti logo in the middle on a light blue gradient
$multi = !$u && count(active_events()) > 1;
$__eid = (int)($u['event_id'] ?? 0); if ($__eid < 1 && !$multi) { $__a = active_event(); $__eid = $__a ? (int)$__a['id'] : 0; }
$custom = ($__eid && !$multi) ? splash_theme($__eid) : null;   // null = no picture uploaded: the original splash below
// background of the page as a gradient, for the pixel effect of the login page (same colours as the CSS below)
$__bg = $multi ? ['a' => 160, 's' => [[0, '#eef8ff'], [.45, '#cfe8fb'], [1, '#a9d2f3']]]
      : ($custom ? ['a' => 90, 's' => [[0, $custom['bg1']], [1, $custom['bg2']]]] : ['a' => 90, 's' => [[0, '#e6dcca'], [1, '#e6dcca']]]);
?><!DOCTYPE html>
<html lang="<?= e(current_lang()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<link rel="icon" type="image/png" href="<?= e(url('assets/logo.png')) ?>">
<meta name="theme-color" content="<?= $multi ? '#d6ecfc' : e($custom ? $custom['bg1'] : '#e6dcca') ?>">
<title><?= e(t('app.name')) ?></title>
<style>
  :root{--cream:#e6dcca;--blue:#1f5b82;--maroon:#82302a}
  *{box-sizing:border-box}
  html,body{height:100%;margin:0}
  body{background:var(--cream);display:flex;align-items:center;justify-content:center;overflow:hidden;cursor:pointer;
       font-family:system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans","Noto Sans Gujarati",sans-serif}
  .wrap{display:flex;flex-direction:column;align-items:center;width:100%;padding:1rem .5rem;
        padding-top:max(1rem,env(safe-area-inset-top));padding-bottom:max(1rem,env(safe-area-inset-bottom))}

  /* Temple photo + the white text inside it (both in one frame, % positions => accurate on every screen) */
  .stage{position:relative;aspect-ratio:908/541;
         width:min(112vw,760px,calc((72vh - 80px) * 1.6784));
         width:min(112vw,760px,calc((72svh - 80px) * 1.6784))}
  .stage .bg{position:absolute;inset:0;width:100%;height:100%;display:block;
             /* the edges fade softly so the photo blends into the page's cream colour */
             -webkit-mask-image:linear-gradient(to right,transparent,#000 7%,#000 93%,transparent),linear-gradient(to bottom,transparent,#000 6%,#000 95.5%,transparent);
             -webkit-mask-composite:source-in;
             mask-image:linear-gradient(to right,transparent,#000 7%,#000 93%,transparent),linear-gradient(to bottom,transparent,#000 6%,#000 95.5%,transparent);
             mask-composite:intersect;
             animation:bgin 1s ease-out both}
  .stage .txt{position:absolute;left:20.595%;top:37.523%;width:59.361%;height:auto;display:block;
              animation:txtin .9s .55s cubic-bezier(.2,.8,.2,1) both}

  /* Bhakti Namkeen logo, centered below */
  .logo{display:block;height:auto;margin-top:clamp(.2rem,1.2vh,.8rem);
        width:min(46vw,230px,calc(25vh * 1.19));
        width:min(46vw,230px,calc(25svh * 1.19));
        animation:rise .9s 1.05s cubic-bezier(.2,.8,.2,1) both}
  .bar{width:min(46vw,200px);height:4px;background:rgba(31,91,130,.15);border-radius:4px;overflow:hidden;margin-top:clamp(.7rem,2.4vh,1.4rem);
       animation:fade .5s 1.2s both}
  .bar i{display:block;height:100%;width:0;background:linear-gradient(90deg,var(--blue),#2f80b5);border-radius:4px;
         animation:load 2s 1.25s cubic-bezier(.4,0,.2,1) forwards}
  .skip{position:fixed;bottom:max(.8rem,env(safe-area-inset-bottom));left:0;right:0;text-align:center;font-size:.78rem;color:#8a7a64;animation:fade .6s 1.6s both}

<?php if ($multi || !$custom): ?>
  /* no event picture (or several active events): only the Bhakti logo, in the middle */
  .wrap{justify-content:center}
  .logo{margin-top:0;width:min(62vw,300px,calc(34vh * 1.19));width:min(62vw,300px,calc(34svh * 1.19));filter:drop-shadow(0 8px 18px rgba(31,91,130,.18))}
<?php if ($multi): ?>  /* several active events: light blue gradient */
  body{background:#d6ecfc;background:linear-gradient(160deg,#eef8ff 0%,#cfe8fb 45%,#a9d2f3 100%)}
  .skip{color:#4a6f8f}
<?php endif; endif; ?>
<?php if ($custom): ?>
  /* the event's own picture: the page colours were picked from the picture (keeps the dark blue logo visible) */
  body{background:<?= e($custom['bg1']) ?>;background:linear-gradient(90deg,<?= e($custom['bg1']) ?>,<?= e($custom['bg2']) ?>)}   /* left colour -> right colour */
  .art{display:block;width:auto;height:auto;object-fit:contain;
       max-width:min(94vw,760px);max-height:calc(52vh);max-height:calc(52svh);
       <?= $custom['fx'] === '1' ? 'filter:drop-shadow(0 0 1px ' . e($custom['ink']) . ') drop-shadow(0 0 1px ' . e($custom['ink']) . ') drop-shadow(0 6px 14px rgba(0,0,0,.28));' : 'filter:drop-shadow(0 8px 18px rgba(0,0,0,.16));' ?>
       animation:bgin 1s ease-out both}   /* same entrance as the original photo */
  .skip{color:<?= e($custom['ink']) ?>}
<?php endif; ?>
  body.leave .wrap{animation:out .35s ease forwards}
  body.embed.leave .wrap{animation:none}
  @keyframes bgin{from{opacity:0;transform:scale(1.03)}to{opacity:1;transform:none}}
  @keyframes txtin{from{opacity:0;transform:translateY(10px) scale(.96)}to{opacity:1;transform:none}}
  @keyframes rise{from{opacity:0;transform:translateY(16px) scale(.95)}to{opacity:1;transform:none}}
  @keyframes fade{from{opacity:0}to{opacity:1}}
  @keyframes load{to{width:100%}}
  @keyframes out{to{opacity:0;transform:scale(1.02)}}
  @media (prefers-reduced-motion:reduce){*{animation-duration:.01s!important;animation-delay:0s!important}}
</style>
</head>
<body<?= $embed ? ' class="embed"' : '' ?>>
  <div class="wrap">
<?php if ($multi): ?>
<?php elseif ($custom): ?>
    <img class="art" src="<?= e(splash_url($__eid)) ?>" alt="<?= e((string)(event_row($__eid)["name"] ?? "")) ?>">
<?php endif; ?>
    <img class="logo" src="<?= e(url('assets/logo.png')) ?>?v=<?= $v('logo.png') ?>" alt="Bhakti Namkeen — Purity of Swaminarayan">
    <div class="bar" aria-hidden="true"><i></i></div>
  </div>
  <div class="skip"><?= e(t('splash.skip')) ?></div>
<script>
  var go = <?= json_encode($next) ?>, left = false, embed = <?= $embed ? 'true' : 'false' ?>;
  function leave(){
    if(left) return; left = true;
    if(embed){ try{ parent.postMessage({oms:'splash-done'}, location.origin); }catch(e){} return; }   // inside the login page: it takes over (pixel effect)
    document.body.classList.add('leave'); setTimeout(function(){ location.replace(go); }, 330);
  }
  setTimeout(leave, embed ? 2700 : 3800);
  // a picture of the splash as it looks right now (used by the login page to break it into pixels)
  window.__snap = function(W, H){
    var c = document.createElement('canvas'); c.width = W; c.height = H; var x = c.getContext('2d'), bg = <?= json_encode($__bg) ?>;
    var th = bg.a * Math.PI / 180, dx = Math.sin(th), dy = -Math.cos(th), L = Math.abs(W * dx) + Math.abs(H * dy), g = x.createLinearGradient(W / 2 - dx * L / 2, H / 2 - dy * L / 2, W / 2 + dx * L / 2, H / 2 + dy * L / 2);
    bg.s.forEach(function(s){ g.addColorStop(s[0], s[1]); }); x.fillStyle = g; x.fillRect(0, 0, W, H);
    function img(el, sh){ if(!el || !el.complete) return; var r = el.getBoundingClientRect(); x.save(); if(sh){ x.shadowColor = sh[0]; x.shadowBlur = sh[1]; x.shadowOffsetY = sh[2]; } x.drawImage(el, r.left, r.top, r.width, r.height); x.restore(); }
    img(document.querySelector('.art'), ['rgba(0,0,0,.16)', 18, 8]);
    img(document.querySelector('.logo'), <?= $multi || !$custom ? "['rgba(31,91,130,.18)', 18, 8]" : 'null' ?>);
    var b = document.querySelector('.bar'); if(b){ var r = b.getBoundingClientRect(), f = b.firstElementChild.getBoundingClientRect(); x.fillStyle = 'rgba(31,91,130,.15)'; x.beginPath(); x.roundRect ? x.roundRect(r.left, r.top, r.width, r.height, 4) : x.rect(r.left, r.top, r.width, r.height); x.fill();
      var g2 = x.createLinearGradient(f.left, 0, f.right || f.left + 1, 0); g2.addColorStop(0, '#1f5b82'); g2.addColorStop(1, '#2f80b5'); x.fillStyle = g2; x.fillRect(f.left, f.top, f.width, f.height); }
    var s = document.querySelector('.skip'); if(s){ var cs = getComputedStyle(s), r2 = s.getBoundingClientRect(); x.fillStyle = cs.color; x.font = cs.fontSize + ' ' + cs.fontFamily; x.textAlign = 'center'; x.textBaseline = 'middle'; x.fillText(s.textContent.trim(), W / 2, r2.top + r2.height / 2); }
    return c;
  };
  document.addEventListener('click', leave);
  document.addEventListener('keydown', leave);
</script>
<?php if (!$embed): ?><noscript><meta http-equiv="refresh" content="2;url=<?= e($next) ?>"></noscript><?php endif; ?>
</body>
</html>
