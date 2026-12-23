<?php
require_once __DIR__ . '/includes/bootstrap.php';
// opening the app: a logged-in user (session still running, 30 min from the last activity) sees the splash and then goes straight to his page;
// anybody else goes to the login page, which plays the splash + pixel animation itself
redirect(current_user() ? 'splash.php' : 'login.php');
