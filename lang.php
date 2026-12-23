<?php
// Language switch endpoint: lang.php?set=gu|hi|en&next=/path
require_once __DIR__ . '/includes/bootstrap.php';
$set = $_GET['set'] ?? '';
if (is_string($set) && isset(LANGS[$set])) {
    $_SESSION['lang'] = $set;
    setcookie('lang', $set, ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Lax']);
}
$next = $_GET['next'] ?? '';
// Only a relative path on this site is allowed (prevents open redirects)
if (is_string($next) && preg_match('#^/(?!/)#', $next) && !preg_match('/[\r\n\\\\]/', $next)) { if (preg_match('#/login\.php(\?|$)#', $next)) $_SESSION['no_fx_once'] = true;
    // changing the language on the login page: no splash / animation again
    header('Location: ' . $next); exit; }
redirect('index.php');
