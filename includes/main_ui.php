<?php
/** Main admin helpers: the main admin has his own login (main/login.php) and his own table (main_admins) */
function require_main(): array {
    if (!is_main_admin()) redirect('main/login.php');
    if (!main_ctx()['active']) { unset($_SESSION['main'], $_SESSION['main_ev']); redirect('main/login.php'); }   // a staff login that was switched off
    return $_SESSION['main'];
}
/** Pages only the owner (the original main admin) may open */
function require_main_owner(): array { $m = require_main(); if (!main_is_owner()) redirect('main/index.php'); return $m; }
