<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_login(['cash']);
$twin = section_ready() ? book_twin_of(ev_base()) : 0;
if ($twin < 1 || sa_sections() !== 'both') { unset($_SESSION['sec_ev']); redirect('cash/stalls.php'); }   // a Book login (or an event without a Book section): straight to its stalls
render_header(t('nav.cash_collection'), 'cash');
?>
<h1 class="page-title"><?= e(t('nav.cash_collection')) ?></h1>
<p class="muted"><?= e(t('cash.pick_type')) ?></p>
<div class="tiles">
  <a class="tile" href="<?= e(url('cash/section.php?to=food')) ?>"><span class="tile-ico">🍽️</span><b><?= e(t('stall.type_food')) ?></b></a>
  <a class="tile" href="<?= e(url('cash/section.php?to=book')) ?>"><span class="tile-ico">📚</span><b><?= e(t('stall.type_book')) ?></b></a>
</div>
<?php render_footer(); ?>
