<?php
/** Raw material stock report: opening, inward, outward and closing quantity of every BOM item; ONLY the closing stock is multiplied by the cost price, first in first out.
 *  The same report for the Raw Material Godown Admin (Stock report) and the Super Admin (Reports > Stock analysis). Source: mfg_stock_log (every change of the stock since it began at 0). */
require_once __DIR__ . '/mfg.php';
require_once __DIR__ . '/report_ir.php';

/** rows of the period: open + in - out = close; 'lots' = the closing stock as [quantity, price or null], oldest purchase first; 'val' = null when nothing has a price */
function msr_rows(PDO $pdo, string $from, string $to): array {
    $a = day_window($from)[0]; $b = day_window($to)[1]; $cr = mfg_cost_ready(); $en = schema_has("SHOW COLUMNS FROM mfg_stock_log LIKE 'entry_id'");
    $q = $pdo->prepare('SELECT * FROM bom_items WHERE event_id = ? ORDER BY ' . code_order_sql('')); $q->execute([ev()]); $out = [];
    foreach ($q->fetchAll() as $r) $out[(int)$r['id']] = ['name' => $r['name'], 'code' => $r['barcode'], 'unit' => bom_unit(bom_final_unit($r)), 'ukey' => bom_final_unit($r), 'conv' => (string)($r['alt_unit'] ?? '') !== '' ? '1 ' . bom_unit((string)$r['unit']) . ' = ' . bom_num($r['alt_factor']) . ' ' . bom_unit((string)$r['alt_unit']) : '', 'cost' => mfg_unit_cost($r), 'on' => (int)$r['is_active'] === 1, 'open' => 0.0, 'in' => 0.0, 'out' => 0.0, 'lots' => []];
    $q = $pdo->prepare('SELECT bom_item_id, qty, ' . ($en ? 'COALESCE(dispatch_id, entry_id) AS dispatch_id' : 'dispatch_id') . ', created_at' . ($cr ? ', cost_price' : ', NULL AS cost_price') . ' FROM mfg_stock_log WHERE event_id = ? AND created_at < ? ORDER BY id'); $q->execute([ev(), $b]);
    while ($l = $q->fetch()) {
        $i = (int)$l['bom_item_id']; if (!isset($out[$i])) continue; $r = &$out[$i]; $n = (float)$l['qty']; $r['on'] = true;
        if ($l['created_at'] < $a) $r['open'] += $n; elseif ($l['dispatch_id'] !== null) $r['out'] -= $n; else $r['in'] += $n;
        if ($n > 0) $r['lots'][] = [$n, $l['cost_price'] === null ? $r['cost'] : (float)$l['cost_price']];
        else for ($n = -$n; $n > 0.0004 && $r['lots'];) {   // a dispatch (also Material use / Damage return) takes the OLDEST purchase first; a typed minus corrects a mistake, so it takes back the NEWEST entry
            $k = $l['dispatch_id'] !== null ? array_key_first($r['lots']) : array_key_last($r['lots']); $t = min($n, $r['lots'][$k][0]);
            $r['lots'][$k][0] = round($r['lots'][$k][0] - $t, 3); $n = round($n - $t, 3); if ($r['lots'][$k][0] < 0.0005) unset($r['lots'][$k]);
        }
        unset($r);
    }
    foreach ($out as $i => &$r) {
        if (!$r['on']) { unset($out[$i]); continue; }
        foreach (['open', 'in', 'out'] as $k) $r[$k] = round($r[$k], 3); $r['close'] = round($r['open'] + $r['in'] - $r['out'], 3);
        $m = []; foreach ($r['lots'] as [$n, $c]) { $e = $m ? array_key_last($m) : null; if ($e !== null && $m[$e][1] === $c) $m[$e][0] = round($m[$e][0] + $n, 3); else $m[] = [$n, $c]; }   // neighbours with the same price = one line
        $r['lots'] = $m; $r['miss'] = false; $r['val'] = 0.0; foreach ($m as [$n, $c]) if ($c === null) $r['miss'] = true; else $r['val'] += $n * $c;
        $r['val'] = round($r['val'], 2);
    }
    unset($r); return $out;
}
/** whole page (with Excel / PDF) */
function msr_page(string $self, string $nav, string $title): void {
    $pdo = db(); $ok = mfg_stock_ready(); $today = business_date();
    $vd = fn($d): bool => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && date('Y-m-d', (int)strtotime($d)) === $d;
    $from = $vd($_GET['from'] ?? '') ? $_GET['from'] : $today; $to = $vd($_GET['to'] ?? '') ? $_GET['to'] : max($today, $from); if ($to < $from) $to = $from;
    $rows = $ok ? msr_rows($pdo, $from, $to) : []; $sum = round(array_sum(array_column($rows, 'val')), 2); $miss = (bool)array_filter(array_column($rows, 'miss'));
    $ex = (string)($_GET['export'] ?? '');
    if ($ok && ($ex === 'xlsx' || $ex === 'pdf')) {
        $x = $ex === 'xlsx'; $qn = fn($r, $k) => $x ? (float)$r[$k] : mfg_q($r[$k]) . ' ' . $r['unit']; $out = [];
        foreach ($rows as $r) $out[] = array_merge([$r['code'], $r['name']], $x ? [$r['unit']] : [], [$qn($r, 'open'), $qn($r, 'in'), $qn($r, 'out'), $qn($r, 'close'), implode($x ? ' + ' : "\n", array_map(fn($l) => mfg_q($l[0]) . ' × ' . ($l[1] === null ? '—' : mfg_price($l[1])), $r['lots'])), (float)$r['val']]);
        if ($out) $out[] = ['c' => array_merge(['', t('common.total')], $x ? [''] : [], ['', '', '', '', '', (float)$sum]), 'b' => true];
        $tb = [['title' => $title . ' - ' . ir_period($from, $to), 'head' => array_merge([t('msr.code'), t('th.item')], $x ? [t('msr.unit')] : [], [t('msr.open'), t('msr.in'), t('msr.out'), t('msr.close'), t('msr.fifo'), t('msr.value')]), 'align' => array_merge(['L', 'L'], $x ? ['L'] : [], ['R', 'R', 'R', 'R', 'R', 'R']), 'rows' => $out]];
        if ($x) ir_xlsx_download([mb_substr($title, 0, 31) => $tb], 'raw-stock-' . ($from === $to ? $from : $from . '_to_' . $to) . '.xlsx');
        ir_print_html($title, ir_period($from, $to), $tb, 'raw-stock_' . ($from === $to ? $from : $from . '_to_' . $to));
    }
    $qs = http_build_query(['from' => $from, 'to' => $to]); render_header($title, $nav); ?>
<div class="page-head"><h1 class="page-title"><?= e($title) ?> <span class="muted small">· <?= e(ir_period($from, $to)) ?></span></h1>
  <?= $ok ? export_bar([['Excel', url($self) . '?' . $qs . '&export=xlsx'], ['PDF', url($self) . '?' . $qs . '&export=pdf', true]]) : '' ?></div>
<?php if (!$ok): ?><div class="alert alert-error"><?= e(t('rms.err_sql')) ?></div><?php render_footer(); return; endif; ?>
<form method="get" class="card filters">
  <label class="field"><span><?= e(t('rep.from')) ?></span><input type="date" name="from" value="<?= e($from) ?>"></label>
  <label class="field"><span><?= e(t('rep.to')) ?></span><input type="date" name="to" value="<?= e($to) ?>"></label>
  <div class="field-actions"><button class="btn btn-primary"><?= e(t('common.apply')) ?></button><a class="btn btn-ghost" href="<?= e(url($self)) ?>"><?= e(t('common.reset')) ?></a></div>
</form>
<section class="card"><p class="muted small"><?= e(t('msr.note')) ?></p>
  <?php if (!mfg_cost_ready()): ?><p class="alert alert-info">ℹ️ <?= e(t('msr.err_sql')) ?></p><?php endif; ?>
  <?php if ($miss): ?><p class="alert alert-error"><?= e(t('msr.miss')) ?></p><?php endif; ?>
  <?php if (!$rows): ?><p class="empty"><?= e(t('mfg.none')) ?></p><?php else: $c = fn($r, $k) => abs($r[$k]) < 0.0005 ? '<span class="muted">0</span>' : e(mfg_q($r[$k]) . ' ' . $r['unit']); ?>
  <div class="st-wrap"><table class="rtable mf-full"><thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('msr.open')) ?></th><th class="num"><?= e(t('msr.in')) ?></th><th class="num"><?= e(t('msr.out')) ?></th><th class="num"><?= e(t('msr.close')) ?></th><th class="num"><?= e(t('msr.fifo')) ?></th><th class="num"><?= e(t('msr.value')) ?></th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?><tr><td data-label="<?= e(t('th.item')) ?>"><span><span class="badge b-blue mono"><?= e($r['code']) ?></span> <b><?= e($r['name']) ?></b></span></td>
    <td data-label="<?= e(t('msr.open')) ?>" class="num"><?= $c($r, 'open') ?></td><td data-label="<?= e(t('msr.in')) ?>" class="num"><?= $c($r, 'in') ?></td><td data-label="<?= e(t('msr.out')) ?>" class="num"><?= $c($r, 'out') ?></td><td data-label="<?= e(t('msr.close')) ?>" class="num"><b><?= $c($r, 'close') ?></b></td>
    <td data-label="<?= e(t('msr.fifo')) ?>" class="num"><span class="muted small"><?= $r['lots'] ? implode('<br>', array_map(fn($l) => e(mfg_q($l[0]) . ' × ' . ($l[1] === null ? '—' : mfg_price($l[1]))), $r['lots'])) : '—' ?></span></td><td data-label="<?= e(t('msr.value')) ?>" class="num"><b class="<?= $r['miss'] ? 'mf-low' : '' ?>"><?= e(money($r['val'])) ?></b></td></tr><?php endforeach; ?></tbody>
  <tfoot><tr class="grand-row"><td colspan="6"><b><?= e(t('msr.total')) ?></b></td><td class="num"><b><?= e(money($sum)) ?></b></td></tr></tfoot></table></div><?php endif; ?>
</section>
<?php render_footer(); }
