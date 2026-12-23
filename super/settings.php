<?php
// Super admin: Settings home - one card per settings page
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/settings_ui.php';
require_login(['super_admin']);
render_header(t('nav.settings'), 'settings');
settings_tabs('');
?>
<h1 class="page-title"><?= e(t('nav.settings')) ?></h1>
<div class="set-hub">
<?php foreach (settings_pages() as $k => [$file, $label, $icon, $desc]): ?>
  <a class="set-card" href="<?= e(url($file)) ?>"><span class="set-ic"><?= $icon ?></span><b><?= e(t($label)) ?></b><small><?= e(t($desc)) ?></small></a>
<?php endforeach; ?>
</div>
<?php render_footer(); ?>
