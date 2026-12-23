<?php
// Profit / Loss report (Food and Book, the same logic) - Super Admin only. Production count, sponsor and prediction sponsor are typed here, per item (see includes/pl_report.php).
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/cash.php';
require_once __DIR__ . '/../includes/pl_report.php';
$me = require_login(['super_admin']);
$pdo = db();
$self = 'super/pl_report.php';
if (!pl_ready()) { render_header(t('pl.menu'), 'plrep'); echo '<div class="alert alert-error">' . e(t('pl.sql')) . '</div>'; render_footer(); exit; }
[$from, $to, $all] = pl_dates($_GET);
$mode = (($_GET['mode'] ?? '') === 'production') ? 'production' : 'sales';   // Sales = pieces really sold (orders); Production = the production count typed for each item
$allIt = !empty($_GET['allitems']);                                           // default: only the items that have a production count; 1 = every item
$item = max(0, (int)($_GET['item'] ?? 0));                                    // 0 = all items
$basis = (($_GET['basis'] ?? '') === 'actual' && pl_actual_ready()) ? 'actual' : 'cost';   // the report is seen on the cost price (default) or on the actual price of the items
$parts = []; if (!$all) { $parts[] = 'from=' . $from; $parts[] = 'to=' . $to; }
if ($mode === 'production') $parts[] = 'mode=production';
if ($item > 0) $parts[] = 'item=' . $item;
if ($allIt) $parts[] = 'allitems=1';
if ($basis === 'actual') $parts[] = 'basis=actual';
$qs = $parts ? '?' . implode('&', $parts) : '';
$qsx = $parts ? '?' . implode('&', $parts) . '&' : '?';
$modeUrl = function (string $m, ?string $b = null) use ($all, $from, $to, $item, $self, $allIt, $basis): string { $b = $b ?? $basis; $p = []; if ($b === 'actual') $p[] = 'basis=actual'; if (!$all) { $p[] = 'from=' . $from; $p[] = 'to=' . $to; } if ($m === 'production') $p[] = 'mode=production'; if ($item > 0) $p[] = 'item=' . $item; if ($allIt) $p[] = 'allitems=1'; return url($self) . ($p ? '?' . implode('&', $p) : ''); };
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $n = pl_save($pdo, $_POST);
    flash(t('pl.saved', ['n' => $n]));
    redirect($self . $qs);
}
$d = pl_data($pdo, $from, $to, $mode, $item, !$allIt, $basis);
if ($item > 0 && !in_array($item, array_column($d['choices'], 'id'), true)) { $item = 0; $d = pl_data($pdo, $from, $to, $mode, 0, !$allIt, $basis); }
$cur = fn($v) => number_format((float)$v, 2);
$cls = fn($v) => $v < 0 ? 'pl-neg' : ($v > 0 ? 'pl-pos' : '');
render_header(t('pl.menu'), 'plrep');
?>
<h1 class="page-title"><?= e(plk('title')) ?></h1>
<section class="card">
  <form method="get" class="filters">
    <label class="field"><span><?= e(t('rep.from')) ?></span><input type="date" name="from" value="<?= $all ? '' : e($from) ?>"></label>
    <label class="field"><span><?= e(t('rep.to')) ?></span><input type="date" name="to" value="<?= $all ? '' : e($to) ?>"></label>
    <?php if ($mode === 'production'): ?><input type="hidden" name="mode" value="production"><?php endif; ?>
    <?php if ($basis === 'actual'): ?><input type="hidden" name="basis" value="actual"><?php endif; ?>
    <?php if ($item > 0): ?><input type="hidden" name="item" value="<?= $item ?>"><?php endif; ?>
    <?php if ($allIt): ?><input type="hidden" name="allitems" value="1"><?php endif; ?>
    <div class="field-actions"><button class="btn btn-primary"><?= e(t('common.apply')) ?></button> <a class="btn btn-ghost" href="<?= e(url($self)) ?>"><?= e(t('pl.all_dates')) ?></a></div>
  </form>
  <p class="muted small"><?= e(plk('note')) ?></p>
</section>
<form method="post" class="card pl-card"><?= csrf_field() ?>
  <div class="table-wrap pl-scroll"><table class="pl-table pl-input">
    <thead><tr><th><?= e(t('th.item')) ?></th><th><?= e(t('pl.prod')) ?></th><th><?= e(t('pl.sponsor')) ?></th><th><?= e(t('pl.pred')) ?></th><th><?= e(t('pl.pred_show')) ?></th></tr></thead>
    <tbody>
    <?php foreach ($d['entry'] as $i): $id = (int)$i['id']; ?>
      <tr>
        <td class="pl-name"><b><?= e($i['name']) ?></b></td>
        <td><input class="pl-in" type="number" min="0" step="1" inputmode="numeric" name="prod[<?= $id ?>]" value="<?= $i['prod'] !== null ? (int)$i['prod'] : '' ?>"></td>
        <td><input class="pl-in" type="number" min="0" step="0.01" inputmode="decimal" name="sp[<?= $id ?>]" value="<?= $i['sp'] !== null ? e($i['sp']) : '' ?>"></td>
        <td><input class="pl-in" type="number" min="0" step="0.01" inputmode="decimal" name="pr[<?= $id ?>]" value="<?= $i['pr'] !== null ? e($i['pr']) : '' ?>"></td>
        <td><input type="hidden" name="show[<?= $id ?>]" value="<?= $i['show'] ? 1 : 0 ?>"><button type="button" class="pl-yn <?= $i['show'] ? 'on' : '' ?>" data-yes="<?= e(t('common.yes')) ?>" data-no="<?= e(t('common.no')) ?>"><?= e($i['show'] ? t('common.yes') : t('common.no')) ?></button></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$d['entry']): ?><tr><td colspan="5" class="muted"><?= e(t('pl.no_items')) ?></td></tr><?php endif; ?>
    </tbody>
  </table></div>
  <div class="pl-actions"><button class="btn btn-primary"><?= e(t('common.save')) ?></button> <span class="muted small"><?= e(t('pl.save_note')) ?></span></div>
</form>
<section class="card">
  <div class="pl-modebar">
    <div class="pl-seg" role="tablist">
      <a class="<?= $mode === 'production' ? 'on' : '' ?>" href="<?= e($modeUrl('production')) ?>"><?= e(t('pl.mode_prod')) ?></a>
      <a class="<?= $mode === 'sales' ? 'on' : '' ?>" href="<?= e($modeUrl('sales')) ?>"><?= e(t('pl.mode_sales')) ?></a>
    </div>
    <?php if (pl_actual_ready()): ?><div class="pl-seg" role="tablist">
      <a class="<?= $basis === 'cost' ? 'on' : '' ?>" href="<?= e($modeUrl($mode, 'cost')) ?>"><?= e(t('pl.basis_cost')) ?></a>
      <a class="<?= $basis === 'actual' ? 'on' : '' ?>" href="<?= e($modeUrl($mode, 'actual')) ?>"><?= e(t('pl.basis_actual')) ?></a>
    </div><?php endif; ?>
    <form method="get" class="pl-itemf">
      <?php if (!$all): ?><input type="hidden" name="from" value="<?= e($from) ?>"><input type="hidden" name="to" value="<?= e($to) ?>"><?php endif; ?>
      <?php if ($mode === 'production'): ?><input type="hidden" name="mode" value="production"><?php endif; ?>
      <?php if ($basis === 'actual'): ?><input type="hidden" name="basis" value="actual"><?php endif; ?>
      <?php if ($allIt): ?><input type="hidden" name="allitems" value="1"><?php endif; ?>
      <label class="field"><span><?= e(t('pl.item_filter')) ?></span>
        <select name="item" onchange="this.form.submit()"><option value="0"><?= e(t('pl.all_items')) ?></option>
        <?php foreach ($d['choices'] as $c): ?><option value="<?= (int)$c['id'] ?>" <?= $item === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select></label>
    </form>
  </div>
  <?php $togP = []; if (!$all) { $togP[] = 'from=' . $from; $togP[] = 'to=' . $to; } if ($mode === 'production') $togP[] = 'mode=production'; if ($basis === 'actual') $togP[] = 'basis=actual'; if ($item > 0) $togP[] = 'item=' . $item; if (!$allIt) $togP[] = 'allitems=1'; ?>
  <p class="muted small"><?= e(t($allIt ? 'pl.show_all_on' : 'pl.show_all_off')) ?> <a href="<?= e(url($self) . ($togP ? '?' . implode('&', $togP) : '')) ?>"><?= e(t($allIt ? 'pl.only_prod_link' : 'pl.show_all_link')) ?></a></p>
  <?php if ($mode === 'production'): ?><p class="muted small"><?= e(t('pl.note_prod')) ?></p><?php endif; ?>
  <?php if (pl_actual_ready()): ?><p class="muted small"><?= e(t($basis === 'actual' ? 'pl.note_actual' : 'pl.note_cost')) ?></p><?php endif; ?>
  <?php if ($item > 0): ?><p class="muted small"><?= e(t('pl.note_item')) ?></p><?php endif; ?>
  <div class="pl-tools"><?= export_bar([[t('pl.x_excel'), url('super/pl_export.php') . $qsx . 'format=xlsx'], [t('pl.x_pdf'), url('super/pl_export.php') . $qsx . 'format=pdf', true]]) ?></div>
  <?php pl_render_sheet($d, $cur); ?>
</section>
<script>document.querySelectorAll('.pl-yn').forEach(function(b){b.addEventListener('click',function(){var h=b.previousElementSibling,on=h.value!=='1';h.value=on?'1':'0';b.classList.toggle('on',on);b.textContent=on?b.dataset.yes:b.dataset.no;});});</script>
<?php render_footer(); ?>
