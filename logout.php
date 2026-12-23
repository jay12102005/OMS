<?php
require_once __DIR__ . '/includes/bootstrap.php';
$wasMain = is_main_admin();
// the session is emptied (nobody stays logged in); the login page that opens right after a logout shows no splash + animation (one time only)
$_SESSION = ['no_fx_once' => true];
session_regenerate_id(true);
redirect($wasMain ? 'main/login.php' : 'login.php');
