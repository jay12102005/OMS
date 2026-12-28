<?php
// Super Admin: Godown Bhet records (given by the Godown Management, view only): photo, items, qty and value. The value is shown here only; no report uses it.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/doc_export.php';
$me = require_login(['super_admin']);
if (!function_exists('bhet_tabs')) { function bhet_tabs(string $on): string { $h = '<nav class="cat-tabs">'; foreach (['stall' => ['super/bhet.php', 'bhet.tab_stall'], 'godown' => ['super/gbhet.php', 'bhet.tab_godown']] as $k => [$u, $l]) { if ($k === 'godown' && !gbhet_ready()) continue; $h .= '<a href="' . e(url($u)) . '" class="' . ($on === $k ? 'on' : '') . '">' . e(t($l)) . '</a>'; } return $h . '</nav>'; } }
$pdo = db();
$ready = gbhet_ready();
if ($ready && isset($_GET['photo'])) gbhet_send_photo((int)$_GET['photo']);

$rows = []; $lines = []; $stalls = []; $sum = 0.0; $day = day_pick();
if ($ready) {
    $par = [ev()]; $dw = day_sql('r.created_at', $day, $par);
    $q = $pdo->prepare('SELECT r.*, u.name AS by_name FROM godown_bhet_records r JOIN users u ON u.id = r.created_by WHERE r.event_id = ?' . $dw . ' ORDER BY r.id DESC LIMIT 200');
    $q->execute($par); $rows = $q->fetchAll();
    if ($rows) {
        $q = $pdo->query('SELECT * FROM godown_bhet_items WHERE bhet_id IN (' . implode(',', array_map('intval', array_column($rows, 'id'))) . ') ORDER BY id');
        foreach (by_code($q->fetchAll()) as $r) $lines[$r['bhet_id']][] = $r;
        foreach ($rows as $r) $sum += (float)$r['total_value'];
    }
}
if ($ready && ($f = doc_requested()) !== '') {   // Word / PDF: every record with its items (the photos stay on the page)
    $blocks = [];
    if ($rows) $blocks[] = ['k' => 'text', 'b' => true, 'text' => t('bhet.sum', ['n' => count($rows)]) . ': ' . money($sum)];
    foreach ($rows as $o) $blocks[] = ['title' => '#' . seq_no('godown_bhet_records', (int)$o['id']) . ' - ' . $o['by_name'] . ' - ' . fmt_dt(strtotime($o['created_at'])) . ' - ' . money($o['total_value']),
        'head' => [t('th.item'), t('th.price'), t('th.qty'), t('bhet.th_val')],
        'rows' => array_merge(array_map(fn($l) => [$l['item_name'], (float)$l['price'], (int)$l['qty'], (float)($l['qty'] * $l['price'])], $lines[$o['id']] ?? []), [['c' => [t('bhet.total'), '', '', (float)$o['total_value']], 'b' => true]]), 'align' => ['L', 'R', 'R', 'R']];
    if (!$rows) $blocks[] = ['k' => 'text', 'text' => t('bhet.none')];
    doc_send($f, t('bhet.tab_godown'), t('bhet.godown_sub'), $blocks, 'godown-bhet-records-' . ($day[0] === 'all' ? 'all-dates' : $day[0]));
}
render_header(t('bhet.tab_godown'), 'bhet');
?>
<div class="page-head"><h1 class="page-title">🙏 <?= e(t('bhet.tab_godown')) ?></h1><?= $ready ? doc_bar('super/gbhet.php') : '' ?></div>
<?= day_bar($day) ?>
<?php if (!$ready): ?><p class="alert alert-error"><?= e(t('gbhet.sql_needed')) ?></p><?php else: ?>
<?= bhet_tabs('godown') ?>
<p class="muted small"><?= e(t('bhet.godown_note')) ?></p>
<?php if ($rows): ?><p><b><?= e(t('bhet.sum', ['n' => count($rows)])) ?>: <?= e(money($sum)) ?></b></p><?php endif; ?>
<section class="card tblkeep">
  <?php if (!$rows): ?><p class="empty"><?= e(t('bhet.none')) ?></p><?php endif; ?>
  <?php foreach ($rows as $o): $pu = url('super/gbhet.php?photo=' . (int)$o['id']); ?>
  <details class="ocard">
    <summary>
      <span class="oc-code mono">#<?= seq_no('godown_bhet_records', (int)$o['id']) ?></span>
      <span class="oc-cust"><?= e($o['by_name']) ?><small><?= e(fmt_dt(strtotime($o['created_at']))) ?></small></span>
      <span class="badge b-green"><?= e(money($o['total_value'])) ?></span>
    </summary>
    <div class="ocard-body bh-rec">
      <a href="<?= e($pu) ?>" target="_blank"><img loading="lazy" src="<?= e($pu) ?>" alt=""></a>
      <table class="rtable"><thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.price')) ?></th><th class="num"><?= e(t('th.qty')) ?></th><th class="num"><?= e(t('bhet.th_val')) ?></th></tr></thead><tbody>
        <?php foreach ($lines[$o['id']] ?? [] as $l): ?><tr>
          <td data-label="<?= e(t('th.item')) ?>"><?= e($l['item_name']) ?></td><td data-label="<?= e(t('th.price')) ?>" class="num"><?= e(money($l['price'])) ?></td>
          <td data-label="<?= e(t('th.qty')) ?>" class="num"><?= (int)$l['qty'] ?></td><td data-label="<?= e(t('bhet.th_val')) ?>" class="num"><?= e(money($l['qty'] * $l['price'])) ?></td></tr><?php endforeach; ?>
      </tbody><tfoot><tr><th colspan="3"><?= e(t('bhet.total')) ?></th><th class="num"><?= e(money($o['total_value'])) ?></th></tr></tfoot></table>
    </div>
  </details>
  <?php endforeach; ?>
</section>
<?php endif; ?>
<?php render_footer(); ?>
