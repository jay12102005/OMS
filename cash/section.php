<?php
// Cash Collection: switch between the FOOD stalls and the BOOK stalls (the Book section is a twin event with its own stalls, rounds, categories and data). Only the view of this session changes.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_login(['cash']);
$to = (string)($_GET['to'] ?? 'food');
if (sa_sections() !== 'both') redirect('cash/stalls.php');   // limited to one section
$t = section_ready() ? book_twin_of(ev_base()) : 0;
if ($to === 'book' && $t > 0) $_SESSION['sec_ev'] = $t;
else { unset($_SESSION['sec_ev']); if ($to === 'book') flash(t('cash.no_book'), 'error'); }
redirect('cash/stalls.php');
