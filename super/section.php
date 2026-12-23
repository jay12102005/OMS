<?php
// Super admin: switch between the FOOD stall section and the BOOK stall section (header buttons). The book section is a twin event with its own stalls, categories,
// items, menus, users, orders and settings (made on first use). Only the view of this session changes.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_login(['super_admin']);
$to = (string)($_GET['to'] ?? 'food');
if (sa_sections() !== 'both') redirect('super/index.php');   // limited to one section by the main admin
if (!section_ready()) { flash(t('sec.sql_needed'), 'error'); redirect('super/index.php'); }
if ($to === 'book') {
    $t = book_twin_ensure();
    if ($t > 0) $_SESSION['sec_ev'] = $t; else { unset($_SESSION['sec_ev']); flash(t('api.server'), 'error'); }
} else unset($_SESSION['sec_ev']);
$back = (string)($_GET['back'] ?? '');
$dest = preg_match('#^super/[a-z_]+\.php$#', $back) ? $back : 'super/index.php';
if (!empty($_SESSION['main']) && !empty($_SESSION['main_ev']) && !main_is_owner()) {   // a staff login: go to a page he may open in THIS section (not to the dashboard when he has no right for it)
    $perm = MAIN_PAGE_PERM[$dest] ?? null;
    if ($perm === null || !main_has($perm)) $dest = main_first_page();
}
redirect($dest);
