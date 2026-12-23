<?php
// Godown Admin with Food + Book access: switch between the FOOD stalls and the BOOK stalls (header buttons). Only the view of this session changes.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_login(['stock']);
$to = (string)($_GET['to'] ?? 'food');
if (sa_sections() !== 'both') redirect('stock/index.php');   // limited to one section
$t = section_ready() ? book_twin_of(ev_base()) : 0;
if ($to === 'book' && $t > 0) $_SESSION['sec_ev'] = $t;
else { unset($_SESSION['sec_ev']); if ($to === 'book') flash(t('cash.no_book'), 'error'); }
redirect('stock/index.php');
