<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/cash_day.php';
require_login(['cash']);
$book = section_ready() && is_book();   // the Book section's stalls work exactly like food stalls (own data); the section is chosen on cash/index.php
$pdo = db(); $date = business_date();
$stalls = [];
$stalls = $pdo->prepare('SELECT * FROM stalls WHERE event_id = ? AND is_active = 1 ORDER BY (type = \'food\') DESC, id'); $stalls->execute([ev()]); $stalls = $stalls->fetchAll();   // old-style book stalls (type book, online collection only) stay at the end
render_header(t($book ? 'stall.type_book' : 'stall.type_food'), 'cash');
?>
<div class="page-head"><h1 class="page-title"><?= e(t($book ? 'stall.type_book' : 'stall.type_food')) ?></h1><?php if (section_ready() && sa_sections() === 'both' && book_twin_of(ev_base()) > 0): ?><a class="btn btn-ghost btn-sm" href="<?= e(url('cash/index.php')) ?>">← <?= e(t('common.back')) ?></a><?php endif; ?></div>
<?php if (!$stalls): ?>
  <p class="empty card"><?= e(t($book ? 'cash.no_stalls_book' : 'cash.no_stalls')) ?></p>
<?php else: render_cash_edit_days(cash_edit_days($pdo, ev())); ?>
<p class="muted"><?= e(t('cash.pick_stall')) ?></p>
<div class="tiles">
  <?php foreach ($stalls as $s):
    $en = cash_entries_for($pdo, (int)$s['id'], $date); $done = 0; $act = cash_rounds(); $cc = cash_stall_cats((int)$s['id']); foreach ($en as $rn => $r) if (isset($act[$rn])) $done += count(array_intersect_key($r, array_flip($cc)));
    $day = cash_day_row($pdo, (int)$s['id'], $date); $all = count(cash_rounds()) * count($cc); ?>
    <a class="tile" href="<?= e(url('cash/rounds.php?stall=' . (int)$s['id'])) ?>"><span class="tile-ico">🏪</span><b><?= e($s['name']) ?></b>
      <?php if ($s['type'] === 'food'): ?><small><?= $day ? '✔ ' . e(t('cash.day_done')) : e(t('cash.progress', ['n' => $done, 'total' => $all])) ?></small><?php endif; ?></a>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<?php render_footer(); ?>
