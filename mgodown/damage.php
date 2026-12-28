<?php
// Raw Material Godown Admin: Damage return, damaged raw material leaves the stock (no approval)
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/raw_entry.php';
raw_page('damage', 'mgodown/damage.php', 'rmd');
