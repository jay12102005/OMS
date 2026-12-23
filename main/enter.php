<?php
// The main admin opens an event: from here on he works as the super admin of that event (active or not)
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/main_ui.php';
require_main();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('main/index.php');
csrf_verify();
$id = (int)($_POST['event'] ?? 0);
if (!event_row($id)) { flash(t('main.err_event'), 'error'); redirect('main/index.php'); }
$_SESSION['main_ev'] = $id;
unset($_SESSION['sel_stall'], $_SESSION['rep_all'], $_SESSION['sec_ev']);   // stall choices of another event
if (section_ready() && main_sections_allowed() === ['book']) book_twin_ensure($id);   // a staff login that may only work in the Book section
redirect(main_first_page());
