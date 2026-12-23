<?php
// Direct collection now lives on the User Cash page.
require_once __DIR__ . '/../includes/bootstrap.php';
$me = require_login(['stall_admin', 'super_admin']);
redirect('stall/user_cash.php' . (isset($_GET['stall']) ? '?stall=' . (int)$_GET['stall'] : ''));
