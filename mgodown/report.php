<?php
// Raw Material Godown Admin: Stock report (opening, inward, outward, closing; the closing stock with its cost price, first in first out)
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/mfg_report.php';
require_login(['mgodown']);
msr_page('mgodown/report.php', 'msr', t('msr.menu'));
