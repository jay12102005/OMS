<?php
/** Satsang Sahitya Store (Book) PROFIT / LOSS REPORT (Super Admin).
 *  Item row: Amount = (selling price - cost price) x pieces sold. Sponsor of the item = (Sponsor amount / Production count) x pieces sold (never more pieces than the production count).
 *  Prediction sponsor = the same with its own amount, counted only while its Yes / No switch is Yes.
 *  Sold pieces = delivered pieces of the orders of the Book stalls (same as the Stall report). Discounts (item + combo) and the stock items given with orders are separate loss lines. */

/** the wording that says Pustak / Book stalls in the Book section reads neutral in the Food section */
function plk(string $k): string { return t((is_book() ? 'pl.' : 'plf.') . $k); }
/** title of the sheet with the section's name: "Bhakti Food Zone — ..." / "Satsang Sahitya Store — ..." */
function pl_title(): string { return report_brand() . ' — ' . plk('sheet_title'); }
function pl_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM items LIKE 'pl_pred_show'") && schema_has("SHOW COLUMNS FROM items LIKE 'cost_price'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** the optional "actual price" of an item (upgrade.sql section 81): the report can be seen on the cost price or on the actual price */
function pl_actual_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM items LIKE 'actual_price'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** heading of the cost column: Cost Amount, or Actual Amount when the report is seen on the actual price */
function pl_cost_lab(array $d): string { return ($d['basis'] ?? 'cost') === 'actual' ? t('pl.actual_amt') : t('pl.cost'); }
function pl_dates(array $g): array {
    $valid = fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d) && strtotime($d) !== false;
    $f = $valid($g['from'] ?? '') ? $g['from'] : ''; $t = $valid($g['to'] ?? '') ? $g['to'] : '';
    if ($f === '' && $t === '') return ['2000-01-01', '2099-12-31', true];   // no date = every day
    $f = $f ?: $t; $t = $t ?: $f; if ($f > $t) [$f, $t] = [$t, $f];
    return [$f, $t, false];
}
/** the sponsor share of an item: amount / production count x pieces sold (at most the production count) */
function pl_share(?float $amount, ?int $prod, int $sold): float {
    if ($amount === null || $amount <= 0 || !$prod || $prod < 1 || $sold < 1) return 0.0;
    return round($amount / $prod * min($sold, $prod), 2);
}
/** mode: 'sales' = pieces really sold (orders); 'production' = the production count typed for each item. $item > 0: only that item (no stall columns; stock items given and free coupons are not item-wise, so they are left out) */
function pl_data(PDO $pdo, string $from, string $to, string $mode = 'sales', int $item = 0, bool $onlyProd = false, string $basis = 'cost'): array {
    $mode = $mode === 'production' ? 'production' : 'sales'; $prodMode = $mode === 'production';
    $basis = ($basis === 'actual' && pl_actual_ready()) ? 'actual' : 'cost';   // 'actual': the report is seen on the actual price and lists only the items that have one; 'cost': only the items that have a cost price
    $H = (int)DAY_ROLLOVER_HOUR;
    $day = fn(string $col) => "$col >= DATE_ADD(?, INTERVAL $H HOUR) AND $col < DATE_ADD(?, INTERVAL " . (24 + $H) . " HOUR)";
    $stalls = $pdo->query('SELECT id, name FROM stalls WHERE event_id = ' . ev() . ' ORDER BY id')->fetchAll();
    $ids = array_map(fn($s) => (int)$s['id'], $stalls);
    $out = ['stalls' => $stalls, 'items' => [], 'sub' => 0.0, 'sponsor' => 0.0, 'pred' => 0.0, 'has_pred' => false, 'total' => 0.0, 'disc' => [], 'disc_total' => 0.0, 'direct' => [], 'direct_total' => 0.0, 'gives' => [], 'gives_total' => 0.0, 'coupons' => [], 'coupons_total' => 0.0, 'cdirect' => [], 'cdirect_total' => 0.0, 'grand' => 0.0, 'from' => $from, 'to' => $to,
        'entry' => [], 'only_prod' => $onlyProd, 'mode' => $mode, 'basis' => $basis, 'item_id' => $item, 'show_stalls' => !$prodMode && $item === 0, 'choices' => []];
    if (!$ids) return $out;
    $in = implode(',', $ids);
    $net = '(oi.price - oi.pack_charge)'; $lst = "(CASE WHEN COALESCE(oi.list_price, 0) > 0 THEN oi.list_price ELSE $net END)";
    $q = $pdo->prepare("SELECT oi.item_id, o.stall_id sid, SUM(d.qty) q, SUM(d.qty * $lst) amt FROM deliveries d JOIN order_items oi ON oi.id = d.order_item_id JOIN orders o ON o.id = oi.order_id
        WHERE o.stall_id IN ($in) AND " . $day('d.delivered_at') . ' GROUP BY oi.item_id, o.stall_id');
    $q->execute([$from, $to]);
    $sold = []; $amt = [];
    foreach ($q->fetchAll() as $r) { $k = (int)$r['item_id']; $sold[$k][(int)$r['sid']] = (int)$r['q']; $amt[$k] = ($amt[$k] ?? 0.0) + (float)$r['amt']; }
    // discounts (item discount + every combo) of the pieces sold, per item: only those of the items that are LISTED are taken off (added up below, when the list is known)
    $dsc = [];
    $dq = $pdo->prepare("SELECT oi.item_id, COALESCE(NULLIF(oi.combo_name, ''), '') cn, SUM(d.qty * ($lst - $net)) dsc FROM deliveries d JOIN order_items oi ON oi.id = d.order_item_id JOIN orders o ON o.id = oi.order_id
        WHERE o.stall_id IN ($in)" . ($item > 0 ? ' AND oi.item_id = ' . (int)$item : '') . " AND " . $day('d.delivered_at') . ' GROUP BY oi.item_id, cn ORDER BY (cn = \'\') DESC, cn');
    try { $dq->execute([$from, $to]); $dsc = $dq->fetchAll(); } catch (Throwable $e) { /* discount columns not created */ }
    // DIRECT expense: the stock items that are defined for an item (stock_item_links) go down by themselves when that item is sold (stock_item_use): pieces x the price of the stock item.
    // With one item chosen only the stock items used for THAT item count. Read per item: the items that are not in the report (no cost price / production count) are left out below.
    $use = []; $cpl = []; $hide = [];
    try {
        $uq = $pdo->prepare('SELECT oi.item_id, s.id, s.name, s.price, SUM(u.qty) q FROM stock_item_use u JOIN order_items oi ON oi.id = u.order_item_id JOIN orders o ON o.id = oi.order_id JOIN items s ON s.id = u.stock_item_id
            WHERE o.stall_id IN (' . $in . ')' . ($item > 0 ? ' AND oi.item_id = ' . (int)$item : '') . ' AND ' . $day('o.created_at') . ' GROUP BY oi.item_id, s.id, s.name, s.price ORDER BY s.name, s.id');
        $uq->execute([$from, $to]);
        $use = by_code($uq->fetchAll(), 'id');
    } catch (Throwable $e) { /* stock-for-item tables not created */ }
    // INDIRECT expense (not part of the grand total): stock items given with the orders (by the day of the order): quantity x the price of the stock item
    if ($item === 0 && function_exists('og_ready') && og_ready()) {
        $gq = $pdo->prepare("SELECT i.id, i.name, i.price, SUM(g.qty) q FROM order_gives g JOIN orders o ON o.id = g.order_id JOIN items i ON i.id = g.item_id
            WHERE o.stall_id IN ($in) AND " . $day('o.created_at') . ' GROUP BY i.id, i.name, i.price ORDER BY i.name');
        $gq->execute([$from, $to]);
        foreach (by_code($gq->fetchAll(), 'id') as $r) $out['gives'][] = ['id' => (int)$r['id'], 'name' => $r['name'], 'qty' => (int)$r['q'], 'price' => (float)$r['price'], 'amt' => round((int)$r['q'] * (float)$r['price'], 2)];
        $out['gives_total'] = round(array_sum(array_column($out['gives'], 'amt')), 2);
    }
    // free coupons given with the orders (by the day of the order): number given x the price typed for the coupon (Settings > Free coupon). A coupon without a price counts 0.
    // A coupon that has items = DIRECT expense: its amount is shared equally between its items (above the grand total, taken off); one item chosen = only that item's share.
    // A coupon without an item = INDIRECT expense (below the grand total, not taken off, only when no single item is chosen).
    if (function_exists('fcoupon_ready') && fcoupon_ready()) {
        $pc = function_exists('fcoupon_price_col') && fcoupon_price_col(); $lk = function_exists('fcoupon_links_ready') && fcoupon_links_ready();
        try {
            $cq = $pdo->prepare('SELECT oc.coupon_id cid, oc.coupon_name nm, ' . ($pc ? 'COALESCE(fc.price, 0)' : '0') . " pr, COUNT(*) q FROM order_coupons oc JOIN orders o ON o.id = oc.order_id LEFT JOIN free_coupons fc ON fc.id = oc.coupon_id
                WHERE o.stall_id IN ($in) AND " . $day('o.created_at') . ' GROUP BY oc.coupon_id, oc.coupon_name, pr ORDER BY oc.coupon_name');
            $cq->execute([$from, $to]);
            $links = [];
            if ($lk) { $lq = $pdo->prepare('SELECT l.coupon_id, l.item_id FROM free_coupon_items l JOIN items i ON i.id = l.item_id AND i.event_id = ? AND i.stock_only = 0'); $lq->execute([ev()]); foreach ($lq->fetchAll() as $l) $links[(int)$l['coupon_id']][] = (int)$l['item_id']; }
            foreach ($cq->fetchAll() as $r) {
                $its = $links[(int)$r['cid']] ?? []; $camt = (int)$r['q'] * (float)$r['pr'];
                $row = ['name' => (string)$r['nm'], 'qty' => (int)$r['q'], 'price' => (float)$r['pr'], 'amt' => round($camt, 2)];
                if ($its) $cpl[] = [$row, $camt, $its];   // shared between its items, below
                elseif ($item === 0) $out['coupons'][] = $row;
            }
        } catch (Throwable $e) { /* coupon tables not created */ }
        $out['coupons_total'] = round(array_sum(array_column($out['coupons'], 'amt')), 2);
    }
    // the items in BARCODE sequence (natural order: MA2 before MA10; an item without a barcode comes last, by id); the barcode is shown in front of the name
    $bc = function_exists('barcode_ready') && barcode_ready();
    $itemRows = $pdo->query('SELECT id, name, ' . ($bc ? 'barcode' : "NULL AS barcode") . ', ' . ctry_report_price() . ', cost_price, ' . (pl_actual_ready() ? 'actual_price' : 'NULL AS actual_price') . ', pl_production, pl_sponsor, pl_pred, pl_pred_show, is_active FROM items WHERE event_id = ' . ev() . ' AND stock_only = 0 ORDER BY id')->fetchAll();
    usort($itemRows, fn($x, $y) => code_cmp((string)$x['barcode'], (string)$y['barcode']) ?: (int)$x['id'] <=> (int)$y['id']);
    foreach ($itemRows as $i) {
        $i['name'] = (trim((string)$i['barcode']) !== '' ? trim((string)$i['barcode']) . ' · ' : '') . $i['name'];
        $id = (int)$i['id']; $per = []; $tq = 0;
        foreach ($stalls as $s) { $n = (int)($sold[$id][(int)$s['id']] ?? 0); $per[(int)$s['id']] = $n; $tq += $n; }
        if ($prodMode) { $per = []; $tq = $i['pl_production'] !== null ? (int)$i['pl_production'] : 0; }   // production mode: the production count replaces the pieces sold
        if ((int)$i['is_active'] !== 1 && $tq === 0) continue;
        $hasB = ($basis === 'actual' ? $i['actual_price'] : $i['cost_price']) !== null;   // the report shows only the items that have the price it is seen on (cost price / actual price)
        if ($hasB) $out['choices'][] = ['id' => $id, 'name' => $i['name']];
        if (!$hasB || ($onlyProd && $i['pl_production'] === null)) $hide[$id] = true;   // not in the report: its discounts and direct expenses are not taken off either
        if ($item > 0 && $id !== $item) continue;
        $prod = $i['pl_production'] !== null ? (int)$i['pl_production'] : null; $sp = $i['pl_sponsor'] !== null ? (float)$i['pl_sponsor'] : null; $pr = $i['pl_pred'] !== null ? (float)$i['pl_pred'] : null;
        $show = (int)$i['pl_pred_show'] === 1;
        $out['entry'][] = ['id' => $id, 'name' => $i['name'], 'prod' => $prod, 'sp' => $sp, 'pr' => $pr, 'show' => $show];   // the typing table always lists every item
        if ($onlyProd && $prod === null) continue;   // the report itself: only the items that have a production count
        if (!$hasB) continue;
        $unit = (!$prodMode && $tq > 0) ? round(($amt[$id] ?? 0.0) / $tq, 2) : (float)$i['price'];   // selling price (the original price; discounts are separate lines)
        $cb = $basis === 'actual' ? $i['actual_price'] : $i['cost_price'];   // the price the report is seen on
        $cost = (float)$cb;
        $rate = round($unit - $cost, 2); $amount = round($rate * $tq, 2);
        if (!$prodMode && isset(mp_ids()[$id])) $amount = round(($amt[$id] ?? 0.0) - $cost * $tq, 2);   // Multi price: sold at different prices, the selling price shown is the average
        $spShare = pl_share($sp, $prod, $tq); $prShare = $show ? pl_share($pr, $prod, $tq) : 0.0;
        $out['items'][] = ['id' => $id, 'name' => $i['name'], 'per' => $per, 'qty' => $tq, 'cost' => $cost, 'cost_set' => $cb !== null, 'unit' => $unit, 'rate' => $rate, 'amount' => $amount,
            'prod' => $prod, 'sp' => $sp, 'pr' => $pr, 'show' => $show, 'sp_share' => $spShare, 'pr_share' => $prShare, 'net' => round($amount + $spShare + $prShare, 2)];
        $out['sub'] += $amount; $out['sponsor'] += $spShare; $out['pred'] += $prShare; if ($show) $out['has_pred'] = true;
    }
    foreach (['sub', 'sponsor', 'pred'] as $k) $out[$k] = round($out[$k], 2);
    foreach ($use as $r) {   // direct expense: one row per stock item
        if (isset($hide[(int)$r['item_id']])) continue; $k = (int)$r['id'];
        $out['direct'][$k] ??= ['id' => $k, 'name' => $r['name'], 'qty' => 0, 'price' => (float)$r['price'], 'amt' => 0.0];
        $out['direct'][$k]['qty'] += (int)$r['q']; $out['direct'][$k]['amt'] = round($out['direct'][$k]['qty'] * (float)$r['price'], 2);
    }
    $out['direct'] = array_values($out['direct']); $out['direct_total'] = round(array_sum(array_column($out['direct'], 'amt')), 2);
    foreach ($cpl as [$row, $camt, $its]) {   // free coupon with items: only the shares of the items of the report
        $n = count(array_filter($its, fn($x) => !isset($hide[$x]) && ($item === 0 || $x === $item))); if ($n < 1) continue;
        $row['amt'] = round($camt * $n / count($its), 2); $out['cdirect'][] = $row;
    }
    $out['cdirect_total'] = round(array_sum(array_column($out['cdirect'], 'amt')), 2);
    $listed = array_flip(array_column($out['items'], 'id')); $by = [];   // one discount line per combo name ('' = the item discount)
    foreach ($dsc as $r) { if (!isset($listed[(int)$r['item_id']])) continue; $k = mb_strtolower(trim((string)$r['cn']), 'UTF-8'); $by[$k] ??= ['name' => (string)$r['cn'], 'amt' => 0.0]; $by[$k]['amt'] += (float)$r['dsc']; }
    foreach ($by as $x) if (($x['amt'] = round($x['amt'], 2)) > 0) $out['disc'][] = $x;
    $out['disc_total'] = round(array_sum(array_column($out['disc'], 'amt')), 2);
    $out['total'] = round($out['sub'] + $out['sponsor'] + $out['pred'], 2);
    $out['grand'] = round($out['total'] - $out['disc_total'] - $out['direct_total'] - $out['cdirect_total'], 2);   // indirect expenses (stock items given, free coupons) are shown below it and not taken off
    return $out;
}
/** saves the production count / sponsor / prediction sponsor (+ Yes/No) typed on the report. Returns the number of items saved */
function pl_save(PDO $pdo, array $post): int {
    $n = 0;
    $ids = array_map('intval', $pdo->query('SELECT id FROM items WHERE event_id = ' . ev() . ' AND stock_only = 0')->fetchAll(PDO::FETCH_COLUMN));
    $up = $pdo->prepare('UPDATE items SET pl_production = ?, pl_sponsor = ?, pl_pred = ?, pl_pred_show = ? WHERE id = ? AND event_id = ?');
    $num = function ($v, bool $int) { $v = trim((string)$v); if ($v === '' || !is_numeric($v) || $v < 0 || $v > 999999999) return null; return $int ? (int)$v : round((float)$v, 2); };
    foreach ($ids as $id) {
        if (!isset($post['prod'][$id]) && !isset($post['sp'][$id])) continue;
        $up->execute([$num($post['prod'][$id] ?? '', true), $num($post['sp'][$id] ?? '', false), $num($post['pr'][$id] ?? '', false), !empty($post['show'][$id]) ? 1 : 0, $id, ev()]); $n++;
    }
    return $n;
}

/** the report sheet (the format of the Pustak Sponsor & Sales Report): used by the page and by the print / PDF page */
function pl_render_sheet(array $d, callable $cur): void {
?>
<?php $showSt = !empty($d['show_stalls']); $ns = $showSt ? max(1, count($d['stalls'])) : 0; $nc = $ns + 6; $totLab = ($d['mode'] ?? 'sales') === 'production' ? t('pl.total_prod') : t('pl.total_sales'); $fl = fn(string $label, string $val, bool $b = false) => '<tr class="pl-f' . ($b ? ' b' : '') . '"><td colspan="' . ($nc - 1) . '" class="r">' . e($label) . '</td><td class="num">' . $val . '</td></tr>'; ?>
  <div class="table-wrap pl-scroll"><table class="pl-fmt">
    <tr><th colspan="<?= $nc ?>" class="pl-ttl"><?= e(pl_title()) ?></th></tr>
    <tr class="pl-gap"><td colspan="<?= $nc ?>"></td></tr>
    <?php if ($showSt): ?>
    <tr><th rowspan="2"><?= e(t('th.item')) ?></th><th colspan="<?= $ns ?>"><?= e(t('common.stall')) ?></th><th rowspan="2"><?= e($totLab) ?></th><th rowspan="2"><?= e(pl_cost_lab($d)) ?></th><th rowspan="2"><?= e(t('pl.sales')) ?></th><th rowspan="2"><?= e(t('pl.rate')) ?></th><th rowspan="2"><?= e(t('th.amount')) ?></th></tr>
    <tr><?php foreach ($d['stalls'] as $s): ?><th><?= e($s['name']) ?></th><?php endforeach; ?></tr>
    <?php else: ?>
    <tr><th><?= e(t('th.item')) ?></th><th><?= e($totLab) ?></th><th><?= e(pl_cost_lab($d)) ?></th><th><?= e(t('pl.sales')) ?></th><th><?= e(t('pl.rate')) ?></th><th><?= e(t('th.amount')) ?></th></tr>
    <?php endif; ?>
    <?php foreach ($d['items'] as $i): $q = (int)$i['qty']; ?>
    <tr>
      <td class="l"><b><?= e($i['name']) ?></b></td>
      <?php if ($showSt) foreach ($d['stalls'] as $s): $n = (int)$i['per'][(int)$s['id']]; ?><td class="num"><?= $n ?: '' ?></td><?php endforeach; ?>
      <td class="num"><?= $q ?></td>
      <td class="num"><?= $q > 0 && $i['cost_set'] ? e(rtrim(rtrim(number_format($i['cost'], 2, '.', ''), '0'), '.')) : '' ?></td>
      <td class="num"><?= $q > 0 ? e(rtrim(rtrim(number_format($i['unit'], 2, '.', ''), '0'), '.')) : '' ?></td>
      <td class="num"><?= $cur($q > 0 ? $i['rate'] : 0) ?></td>
      <td class="num"><?= $cur($i['amount']) ?></td>
    </tr>
    <?php endforeach; ?>
    <?= $fl(t('mx.sub_total'), $cur($d['sub']), true) ?>
    <?= $fl(plk('sponsor_line'), $cur($d['sponsor'])) ?>
    <?php if ($d['has_pred']) echo $fl(plk('pred_line'), $cur($d['pred'])); ?>
    <?= $fl(t('pl.total_pm'), $cur($d['total']), true) ?>
    <?php if (($d['mode'] ?? 'sales') !== 'production'): ?>
    <?php foreach ($d['disc'] as $x) echo $fl($x['name'] === '' ? t('pl.item_disc') : t('pl.special_disc', ['name' => $x['name']]), '−' . $cur($x['amt'])); ?>
    <?= $fl(t('pl.direct_line'), ($d['direct_total'] > 0 ? '−' : '') . $cur($d['direct_total'])) ?>
    <?= $fl(t('pl.direct_coupons'), ($d['cdirect_total'] > 0 ? '−' : '') . $cur($d['cdirect_total'])) ?>
    <?= $fl(t('pl.grand'), $cur($d['grand']), true) ?>
    <?php if (empty($d['item_id'])): ?>
    <?= $fl(t('pl.indirect_gives'), $cur($d['gives_total'])) ?>
    <?= $fl(t('pl.indirect_coupons'), $cur($d['coupons_total'])) ?>
    <?php endif; ?>
    <?php endif; /* production: the sheet ends at Total (+ / −) */ ?>
  </table></div>
<?php
}

function pl_xlsx(array $d, string $filename): void {
    if (!class_exists('ZipArchive')) { http_response_code(500); exit(t('exp.err_zip')); }
    $x = fn($v) => htmlspecialchars(preg_replace('/[^\P{C}\n]/u', '', (string)$v), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $col = function (int $i): string { $s = ''; for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s; return $s; };
    // styles: 0 normal, 1 title, 2 italic, 3 header (bold, centre, border), 4 text bordered, 5 integer bordered, 6 money bordered, 7 money bold bordered, 8 label bold right bordered, 9 label right bordered
    $rows = []; $merges = []; $showSt = !empty($d['show_stalls']); $n = $showSt ? max(1, count($d['stalls'])) : 0; $last = $n + 5; $totLab = ($d['mode'] ?? 'sales') === 'production' ? t('pl.total_prod') : t('pl.total_sales');   // 0-based index of the Amount column
    $put = function (int $r, int $c, $v, int $s) use (&$rows) { $rows[$r][$c] = [$v, $s]; };
    $money = fn($v) => round((float)$v, 2);
    $r = 0; $put($r, 0, pl_title(), 3); for ($c = 1; $c <= $last; $c++) $put($r, $c, '', 3); $merges[] = 'A1:' . $col($last) . '1'; $r += 2;
    $h1 = $r;
    if ($showSt) {
        $put($r, 0, t('th.item'), 3); $put($r, 1, t('common.stall'), 3); for ($c = 2; $c <= $n; $c++) $put($r, $c, '', 3);
        foreach ([$totLab, pl_cost_lab($d), t('pl.sales'), t('pl.rate'), t('th.amount')] as $k => $lab) $put($r, $n + 1 + $k, $lab, 3);
        $r++; $put($r, 0, '', 3); foreach ($d['stalls'] as $i => $s) $put($r, 1 + $i, $s['name'], 3); if (!$d['stalls']) $put($r, 1, '', 3);
        for ($c = $n + 1; $c <= $last; $c++) $put($r, $c, '', 3);
        $merges[] = 'A' . ($h1 + 1) . ':A' . ($h1 + 2); if ($n > 1) $merges[] = 'B' . ($h1 + 1) . ':' . $col($n) . ($h1 + 1);
        for ($c = $n + 1; $c <= $last; $c++) $merges[] = $col($c) . ($h1 + 1) . ':' . $col($c) . ($h1 + 2);
    } else {
        $put($r, 0, t('th.item'), 3);
        foreach ([$totLab, pl_cost_lab($d), t('pl.sales'), t('pl.rate'), t('th.amount')] as $k => $lab) $put($r, 1 + $k, $lab, 3);
    }
    $r++;
    foreach ($d['items'] as $it) {
        $q = (int)$it['qty']; $put($r, 0, $it['name'], 4);
        if ($showSt) { foreach ($d['stalls'] as $i => $s) { $v = (int)$it['per'][(int)$s['id']]; $put($r, 1 + $i, $v ?: '', $v ? 5 : 4); } if (!$d['stalls']) $put($r, 1, '', 4); }
        $put($r, $n + 1, $q, 5);
        if ($q > 0 && $it['cost_set']) $put($r, $n + 2, $money($it['cost']), 6); else $put($r, $n + 2, '', 4);
        if ($q > 0) $put($r, $n + 3, $money($it['unit']), 6); else $put($r, $n + 3, '', 4);
        $put($r, $n + 4, $q > 0 ? $money($it['rate']) : 0.0, 6); $put($r, $n + 5, $money($it['amount']), 6); $r++;
    }
    $sum = function (string $lab, float $v, bool $bold) use (&$r, $put, $last, &$merges, $col) {
        for ($c = 0; $c < $last; $c++) $put($r, $c, $c === 0 ? $lab : '', $bold ? 8 : 9);
        $put($r, $last, $v, $bold ? 7 : 6); $merges[] = 'A' . ($r + 1) . ':' . $col($last - 1) . ($r + 1); $r++;
    };
    $sum(t('mx.sub_total'), $money($d['sub']), true);
    $sum(plk('sponsor_line'), $money($d['sponsor']), false);
    if ($d['has_pred']) $sum(plk('pred_line'), $money($d['pred']), false);
    $sum(t('pl.total_pm'), $money($d['total']), true);
    if (($d['mode'] ?? 'sales') !== 'production') {
    foreach ($d['disc'] as $dx) $sum($dx['name'] === '' ? t('pl.item_disc') : t('pl.special_disc', ['name' => $dx['name']]), -$money($dx['amt']), false);
    $sum(t('pl.direct_line'), -$money($d['direct_total']), false);
    $sum(t('pl.direct_coupons'), -$money($d['cdirect_total']), false);
    $sum(t('pl.grand'), $money($d['grand']), true);
    if (empty($d['item_id'])) { $sum(t('pl.indirect_gives'), $money($d['gives_total']), false); $sum(t('pl.indirect_coupons'), $money($d['coupons_total']), false); }
    }
    $n2 = $n;

    $data = '';
    foreach ($rows as $ri => $cells) {
        ksort($cells); $data .= '<row r="' . ($ri + 1) . '">';
        foreach ($cells as $ci => [$v, $s]) {
            $ref = $col($ci) . ($ri + 1);
            if (is_int($v) || is_float($v)) $data .= '<c r="' . $ref . '" s="' . $s . '"><v>' . $v . '</v></c>';
            elseif ($v === '') $data .= '<c r="' . $ref . '" s="' . $s . '"/>';
            else $data .= '<c r="' . $ref . '" s="' . $s . '" t="inlineStr"><is><t xml:space="preserve">' . $x($v) . '</t></is></c>';
        }
        $data .= '</row>';
    }
    $mg = $merges ? '<mergeCells count="' . count($merges) . '">' . implode('', array_map(fn($z) => '<mergeCell ref="' . $z . '"/>', $merges)) . '</mergeCells>' : '';
    $cols = '<col min="1" max="1" width="44" customWidth="1"/><col min="2" max="' . ($n2 + 6) . '" width="14" customWidth="1"/>';
    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0" showGridLines="0"/></sheetViews><cols>' . $cols . '</cols><sheetData>' . $data . '</sheetData>' . $mg . '</worksheet>';
    $bd = '<border><left style="thin"/><right style="thin"/><top style="thin"/><bottom style="thin"/><diagonal/></border>';
    $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts>'
        . '<fonts count="4"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="14"/><name val="Calibri"/></font><font><i/><sz val="10"/><color rgb="FF555555"/><name val="Calibri"/></font></fonts>'
        . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFEEF3F6"/><bgColor indexed="64"/></patternFill></fill></fills>'
        . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border>' . $bd . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="10"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1"/>'
        . '<xf numFmtId="1" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
        . '<xf numFmtId="164" fontId="1" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1"/>'
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right"/></xf>'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="right"/></xf></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    $tmp = tempnam(sys_get_temp_dir(), 'smx');
    $zip = new ZipArchive(); $zip->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="' . $x(mb_substr(t('rep.heading'), 0, 31)) . '" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $zip->addFromString('xl/styles.xml', $styles);
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
    $zip->close();
    bk_xlsx_hook($tmp);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp); unlink($tmp);
    exit;
}
