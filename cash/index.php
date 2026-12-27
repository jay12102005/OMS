<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/cash_day.php';
require_login(['cash']);
$twin = section_ready() ? book_twin_of(ev_base()) : 0;
if ($twin < 1 || sa_sections() !== 'both') { unset($_SESSION['sec_ev']); redirect('cash/stalls.php'); }   // a Book login (or an event without a Book section): straight to its stalls
$nEdit = fn(int $ev): string => ($n = count(cash_edit_days(db(), $ev))) ? '<small><span class="badge b-blue">✏️ ' . e(t('cd.days_n', ['n' => $n])) . '</span></small>' : '';   // days the super admin allowed to edit
render_header(t('nav.cash_collection'), 'cash');
?>
<h1 class="page-title"><?= e(t('nav.cash_collection')) ?></h1>
<p class="muted"><?= e(t('cash.pick_type')) ?></p>
<div class="tiles">
  <a class="tile" href="<?= e(url('cash/section.php?to=food')) ?>"><span class="tile-ico">🍽️</span><b><?= e(t('stall.type_food')) ?></b><?= $nEdit(ev_base()) ?></a>
  <a class="tile" href="<?= e(url('cash/section.php?to=book')) ?>"><span class="tile-ico">📚</span><b><?= e(t('stall.type_book')) ?></b><?= $nEdit($twin) ?></a>
</div>
<?php render_footer(); ?>
