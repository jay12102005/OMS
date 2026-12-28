<?php
// Super Admin: Records > Material use (entries of the Raw Material Godown Admin)
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/raw_entry.php';
require_once __DIR__ . '/../includes/doc_export.php';
require_login(['super_admin']); $pdo = db(); $day = day_pick(); $title = t('raw.use');
raw_export($pdo, 'use', $day, $title, 'material-use-records');
render_header($title, 'rmurec'); ?>
<div class="page-head"><h1 class="page-title"><?= e($title) ?></h1><?= raw_ready() ? doc_bar('super/material_records.php') : '' ?></div>
<?= day_bar($day) ?>
<?php raw_admin_list($pdo, 'use', $day); ?>
<?php render_footer(); ?>
