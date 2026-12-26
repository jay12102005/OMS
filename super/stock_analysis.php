<?php
// Super Admin > Reports > Stock analysis: the raw material stock report (opening, inward, outward, closing; the closing stock with its cost price, first in first out)
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/mfg_report.php';
require_login(['super_admin']);
msr_page('super/stock_analysis.php', 'stockan', t('msr.menu_sa'));
