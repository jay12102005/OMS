<?php
// Petty Cash Provider with Food + Book access: switch between the FOOD stalls and the BOOK stalls (header buttons). Only the view of this session changes.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_login(['fund']);
$to = (string)($_GET['to'] ?? 'food');
if (sa_sections() !== 'both') redirect('fund/index.php');   // limited to one section
$t = section_ready() ? book_twin_of(ev_base()) : 0;
if ($to === 'book' && $t > 0) $_SESSION['sec_ev'] = $t;
else { unset($_SESSION['sec_ev']); if ($to === 'book') flash(t('cash.no_book'), 'error'); }
redirect('fund/index.php');
