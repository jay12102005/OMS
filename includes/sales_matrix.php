<?php
/**
 * Sales report in one sheet (item x stall):
 *   Item | Stall 1 | Stall 2 ... | Total Sales | Rate | Amount
 *   Sub Total, Refund Amount, Packing Charges, Total, Cash + Online (stalls), Difference (+/-), Grand Total (Cash Collection), Unsold Item
 * Rules (all by BUSINESS DAY, the day changes at DAY_ROLLOVER_HOUR = 2 AM, same as the cash collection):
 *  - Sold qty = quantity DELIVERED, counted in the stall that TOOK the order (whoever delivered it). Amount uses the item price without packaging.
 *  - Packing Charges = packaging of the delivered packets. Refund Amount = 0 (refunds are not recorded in the system).
 *  - Cash + Online = cash collection entries + online collection of the same stalls and dates. Difference = Cash + Online - Total. Grand Total = Total + Difference.
 *  - Unsold Item = value of the packets ordered on these days but not delivered yet.
 */
require_once __DIR__ . '/cash.php';
function matrix_dates(array $g): array {
    $valid = fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d) && strtotime($d) !== false;
    $date = $valid($g['date'] ?? '') ? $g['date'] : '';
    $from = $date ?: ($valid($g['from'] ?? '') ? $g['from'] : business_date());
    $to   = $date ?: ($valid($g['to'] ?? '')   ? $g['to']   : max(business_date(), $from));
    if ($from > $to) [$from, $to] = [$to, $from];
    return [$from, $to];
}

/** What the person asked for: 'all' = no filter (every item, stalls as columns), 'single' = one date (only items that sold, stalls as columns),
 *  'range' = several dates (only items that sold, DATES as columns; two or more stalls: every stall has its own dates + its total). */
function matrix_mode(array $g): string {
    $valid = fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$d) && strtotime($d) !== false;
    $hasDate = $valid($g['date'] ?? ''); $hasRange = $valid($g['from'] ?? '') || $valid($g['to'] ?? '');
    if (!$hasDate && !$hasRange) return 'all';
    [$f, $t] = matrix_dates($g);
    return ($hasDate || $f === $t) ? 'single' : 'range';
}

/** $stallIds: stalls shown as columns (food stalls only) */
/** The category chosen in the filter: ?cat=garam|namkeen|ice. Only an ON category counts; '' = every ON category. */
function matrix_cat(array $g): string { return implode(',', array_filter(matrix_cats_raw($g), 'cat_is_on')); }
/** every valid category of ?cat= (one or several: cat=nasta,ice), ON or OFF, in display order */
function matrix_cats_raw(array $g): array { $c = $g['cat'] ?? ''; return is_string($c) && $c !== '' ? array_values(array_intersect(cat_all(), explode(',', $c))) : []; }

/** $cat: one category ('' = every category that is ON) */
/** the Item filter and the "Show" filter of the report: item id (0 = all items) and source 'orders' (sale from orders) | 'godown' (stock given from the godown: first assign + dispatched stock orders) */
function matrix_item(array $g): int { return max(0, (int)($g['item'] ?? 0)); }
/** Satsang Sahitya Store (Book) only: 'all' = every sale, 'split' = every sale + two columns (in combo / without combo) between the stalls and the total, 'combo' = only the pieces sold inside a combo, 'nocombo' = only the pieces sold outside a combo (single), 'c:NAME' = only the pieces sold inside the combo NAME */
function matrix_ctype(array $g): string { $c = (string)($g['ctype'] ?? ''); return ((in_array($c, ['combo', 'nocombo', 'split'], true) || (strncmp($c, 'c:', 2) === 0 && trim(substr($c, 2)) !== '' && mb_strlen($c) <= 110)) && function_exists('is_book') && is_book()) ? $c : 'all'; }
/** Book: the names of the combos - of the menus and of the pieces sold (a combo that was renamed or deleted later) - of the whole event, or only of the days $from .. $to. A new combo is in the list as soon as it is on a menu. */
function matrix_combos(PDO $pdo, string $from = '', string $to = ''): array {
    if (!is_book() || !combo_ready()) return [];
    $H = (int)DAY_ROLLOVER_HOUR; $e = (int)ev(); $w1 = $w2 = ''; $p = [];
    if ($from !== '') { $w1 = ' AND m.menu_date BETWEEN ? AND ?'; $w2 = " AND d.delivered_at >= DATE_ADD(?, INTERVAL $H HOUR) AND d.delivered_at < DATE_ADD(?, INTERVAL " . (24 + $H) . ' HOUR)'; $p = [$from, $to]; }
    $out = [];
    foreach (["SELECT DISTINCT c.name n FROM menu_combos c JOIN menus m ON m.id = c.menu_id WHERE m.event_id = $e$w1",
              "SELECT DISTINCT oi.combo_name n FROM orders o JOIN order_items oi ON oi.order_id = o.id JOIN deliveries d ON d.order_item_id = oi.id WHERE o.event_id = $e AND oi.combo_name <> ''$w2"] as $sql) {
        try { $q = $pdo->prepare($sql); $q->execute($p); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $n) if (trim((string)$n) !== '') $out[matrix_ckey((string)$n)] ??= trim((string)$n); } catch (Throwable $x) { /* combo tables / columns not created */ }
    }
    natcasesort($out); return $out;
}
/** the database does not look at capitals in a combo name, so the columns do not either */
function matrix_ckey(string $n): string { return mb_strtolower(trim($n), 'UTF-8'); }
/** the picked sale type as words for the exports; '' = everything */
function matrix_ct_label(array $m): string { $c = (string)($m['ctype'] ?? 'all'); return $c === 'combo' ? t('ct.in_combo') : ($c === 'nocombo' ? t('ct.no_combo') : (strncmp($c, 'c:', 2) === 0 ? substr($c, 2) : '')); }
/** Food and Book, super admin only: ?rep=half = the half report - only item, stalls and sold count, no rate, no amounts, nothing below. Else the full report as always. */
function matrix_half(array $g): bool { return ($g['rep'] ?? '') === 'half' && (current_user()['role'] ?? '') === 'super_admin'; }
/** the two keys Full report / Half report. $keep = everything that stays in the address */
function matrix_rep_keys(bool $half, array $keep): string {
    $l = fn(string $r) => e('?' . http_build_query(array_filter(['rep' => $r] + $keep, fn($v) => $v !== '')));
    return '<nav class="cat-tabs"><a href="' . $l('') . '" class="' . ($half ? '' : 'on') . '">' . e(t('mx.rep_full')) . '</a><a href="' . $l('half') . '" class="' . ($half ? 'on' : '') . '">' . e(t('mx.rep_half')) . '</a></nav>';
}
/** counts of the total row under the columns (Book): [stall / date => pieces], the sum of all and [combo => pieces] */
function matrix_half_totals(array $m): array {
    $per = []; foreach ($m['stalls'] as $s) $per[$s['id']] = array_sum(array_map(fn($it) => (int)$it['per'][$s['id']], $m['items']));
    $cb = []; foreach ($m['split'] ?? [] as $k => $_) $cb[$k] = array_sum(array_map(fn($it) => (int)($it['cb'][$k] ?? 0), $m['items']));
    return [$per, array_sum(array_column($m['items'], 'qty')), $cb];
}
/** Book, full report: the amount under every column - each stall / date, each combo, single: [label, [stall / date => amount], [combo => amount], total]. First at the original price, then after the discount (= the lines Total at original price / Final price below) */
function matrix_amount_rows(array $m): array {
    if (empty($m['cnt'])) return [];
    $r = []; $a = $m['camt'] ?? [];
    foreach (!empty($m['bk']) ? [0 => 'mx.tot_orig', 1 => 'mx.tot_final'] : [0 => 'mx.tot_amt'] as $i => $lab) {
        $per = []; $sum = 0.0; foreach ($m['stalls'] as $s) { $per[$s['id']] = round((float)($a['col'][$s['id']][$i] ?? 0), 2); if (empty($s['tot'])) $sum += $per[$s['id']]; }
        $cb = []; foreach ($m['split'] ?? [] as $k => $_) $cb[$k] = round((float)($a['cb'][$k][$i] ?? 0), 2);
        $r[] = [t($lab), $per, $cb, round($sum, 2)];
    }
    return $r;
}
/** header cells over the columns: one per stall (several stalls in a date range) or one over all */
function matrix_group_heads(array $m): string {
    $g = ($m['groups'] ?? []) ?: [['name' => $m['colhead'] ?? t('common.stall'), 'n' => max(1, count($m['stalls']))]];
    return implode('', array_map(fn($x) => '<th colspan="' . (int)$x['n'] . '">' . e($x['name']) . '</th>', $g));
}
function render_half_matrix(array $m): void {
    $n = count($m['stalls']); $sp = $m['split'] ?? []; $rg = ($m['mode'] ?? '') === 'range'; [$per, $all, $cb] = matrix_half_totals($m); ?>
<div class="st-wrap"><table class="matrix<?= !empty($m['groups']) ? ' mx-wide' : '' ?>">
  <thead>
    <tr><th rowspan="2" class="l"><?= e(t('th.item')) ?></th><?= matrix_group_heads($m) ?><?php foreach ($sp as $cn): ?><th rowspan="2"><?= e($cn) ?></th><?php endforeach; ?><th rowspan="2"><?= e(t(($m['src'] ?? '') === 'godown' ? 'if.godown_out' : 'mx.total_sales')) ?></th></tr>
    <tr><?php foreach ($m['stalls'] as $s): ?><th<?= !empty($s['tot']) ? ' class="st"' : '' ?>><?= e($s['name']) ?></th><?php endforeach; if (!$n): ?><th></th><?php endif; ?></tr>
  </thead>
  <tbody>
  <?php foreach ($m['items'] as $it): ?>
    <tr><td class="l"><?= e($it['name']) ?></td>
      <?php foreach ($m['stalls'] as $s): ?><td class="num<?= !empty($s['tot']) ? ' st' : '' ?>"><?= ($v = (int)$it['per'][$s['id']]) ? $v : ($rg ? '' : 0) ?></td><?php endforeach; if (!$n): ?><td></td><?php endif; ?>
      <?php foreach ($sp as $ck => $_): ?><td class="num"><?= (int)($it['cb'][$ck] ?? 0) ?></td><?php endforeach; ?><td class="num"><?= (int)$it['qty'] ?></td></tr>
  <?php endforeach; ?>
    <tr class="sum b"><td class="l"><?= e(t('common.total')) ?></td><?php foreach ($m['stalls'] as $s): ?><td class="num"><?= $per[$s['id']] ?></td><?php endforeach; if (!$n): ?><td></td><?php endif; ?>
      <?php foreach ($cb as $v): ?><td class="num"><?= $v ?></td><?php endforeach; ?><td class="num"><?= $all ?></td></tr>
  </tbody>
</table></div>
<?php }
/** report views under the category chips: '' = everything, or one / several of 'sold' (only what was sold), 'unsold', 'susp' (the open packets as an item list), e.g. 'sold,unsold' */
function matrix_views(): array { return ['sold' => 'view.sold'] + (seller_role_on() ? ['unsold' => 'view.unsold'] : []) + (suspect_on() ? ['susp' => 'view.susp'] : []); }
function matrix_view(array $g): string { $v = $g['view'] ?? ''; return is_string($v) ? implode(',', array_intersect(array_keys(matrix_views()), explode(',', $v))) : ''; }
/** The two chip rows of the report: several chips of a row can be ON together; "All" clears its row. $keep = the parameters that stay in the address, $item = the picked item (dropped when the categories change).
 *  The page opens once, a moment after the last click; without JavaScript every chip is a normal link that switches only itself. */
function matrix_chips(array $cats, string $cat, string $view, array $keep, string $item = '', bool $views = true): string {
    $row = function (string $p, array $opts, string $sel, string $all) use ($cat, $view, $keep, $item): string {
        $on = $sel === '' ? [] : explode(',', $sel);
        $link = function (array $s) use ($p, $cat, $view, $keep, $item) { $q = [$p => implode(',', $s)] + ['cat' => $cat, 'view' => $view] + $keep + ($p === 'view' ? ['item' => $item] : []); return '?' . http_build_query(array_filter($q, fn($v) => $v !== '')); };
        $h = '<nav class="cat-tabs mchips" data-p="' . $p . '"><a data-k="" href="' . e($link([])) . '" class="' . ($on ? '' : 'on') . '">' . e($all) . '</a>';
        foreach ($opts as $k => [$label, $off]) { $k = (string)$k; $is = in_array($k, $on, true); $h .= '<a data-k="' . e($k) . '" href="' . e($link($is ? array_diff($on, [$k]) : array_merge($on, [$k]))) . '" class="' . ($is ? 'on' : '') . $off . '">' . $label . '</a>'; }
        return $h . '</nav>';
    };
    $co = []; foreach ($cats as $c) $co[$c] = [cat_icon($c) . ' ' . e(cat_name($c)), cat_is_on($c) ? '' : ' off'];
    $vo = array_map(fn($l) => [e(t($l)), ''], matrix_views());
    $base = json_encode(['keep' => array_filter($keep, fn($v) => $v !== ''), 'item' => $item], JSON_HEX_TAG | JSON_HEX_AMP);
    return $row('cat', $co, $cat, t('cat.all')) . ($views ? $row('view', $vo, $view, t('view.all')) : '') . '<script>(function () {
  var B = ' . $base . ', R = document.querySelectorAll(".mchips"), T, catChanged = false;
  function on(n) { return [].slice.call(n.querySelectorAll("a.on")).map(function (a) { return a.dataset.k; }).filter(Boolean); }
  R.forEach(function (n) { n.addEventListener("click", function (ev) {
    var a = ev.target.closest("a"); if (!a || ev.ctrlKey || ev.metaKey || ev.shiftKey) return;
    ev.preventDefault();
    if (a.dataset.k === "") n.querySelectorAll("a.on").forEach(function (x) { x.classList.remove("on"); }); else a.classList.toggle("on");
    n.querySelector("a").classList.toggle("on", on(n).length === 0);
    if (n.dataset.p === "cat") catChanged = true;
    clearTimeout(T); T = setTimeout(function () {
      var q = new URLSearchParams(B.keep);
      R.forEach(function (r) { var v = on(r).join(","); if (v) q.set(r.dataset.p, v); });
      if (B.item && !catChanged) q.set("item", B.item);
      location.href = "?" + q.toString();
    }, 700);
  }); });
  window.addEventListener("pageshow", function (ev) { if (ev.persisted) location.reload(); });
})();</script>';
}
/** food stalls of the event: [id => name] */
function matrix_food_stalls(PDO $pdo): array { return $pdo->query('SELECT id, name FROM stalls WHERE event_id = ' . ev() . " AND type = 'food' ORDER BY name, id")->fetchAll(PDO::FETCH_KEY_PAIR); }
/** ?stall=9 | ?stall=9,10 | ?stall[]=9&stall[]=10 -> the picked food stalls of this event; [] = every stall ('all', nothing valid, or all of them ticked) */
function matrix_stalls_raw($v, array $food): array {
    $l = is_array($v) ? array_filter($v, 'is_string') : explode(',', (string)$v);
    if (in_array('all', $l, true)) return [];
    $ids = array_values(array_filter(array_unique(array_map('intval', $l)), fn($x) => isset($food[$x]))); sort($ids);
    return count($ids) > 1 && count($ids) === count($food) ? [] : $ids;
}
/** Super admin: the stall box with tick boxes (one stall = its detailed report, several stalls = one sheet of these stalls). $sel = picked ids, [] = all; $keep = the filters that stay */
function render_stall_pick(array $food, array $sel, array $keep): void {
    $lab = $sel ? implode(', ', array_map(fn($x) => $food[$x] ?? '', $sel)) : t('mx.all_stalls'); ?>
<form method="get" class="stall-bar"><span><?= e(t('common.stall')) ?>:</span>
  <?php foreach ($keep as $k => $v): if (is_string($v) && $v !== ''): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endif; endforeach; ?>
  <input type="hidden" name="stall[]" value="">
  <details class="stall-pick"><summary><span><?= e($lab) ?></span></summary>
    <div class="stall-pick-box">
      <label><input type="checkbox" name="stall[]" value="all" <?= $sel ? '' : 'checked' ?>> <b><?= e(t('mx.all_stalls')) ?></b></label>
      <?php foreach ($food as $id => $n): ?><label><input type="checkbox" name="stall[]" value="<?= (int)$id ?>" <?= in_array((int)$id, $sel, true) ? 'checked' : '' ?>> <?= e($n) ?></label><?php endforeach; ?>
      <button class="btn btn-primary btn-sm"><?= e(t('common.apply')) ?></button>
    </div></details></form>
<script>(function () {
  var d = document.querySelector('.stall-pick'), all = d.querySelector('input[value=all]'), one = [].slice.call(d.querySelectorAll('input:not([value=all])'));
  d.addEventListener('change', function (ev) {
    if (ev.target === all) { if (all.checked) one.forEach(function (x) { x.checked = false; }); } else all.checked = false;
    if (!one.some(function (x) { return x.checked; })) all.checked = true;
  });
  document.addEventListener('click', function (ev) { if (d.open && !d.contains(ev.target)) d.open = false; });
})();</script>
<?php }
/** the report itself for the picked view(s): '' = the full sheet; several views = one table with the picked figures side by side */
function render_matrix_views(PDO $pdo, array $m, array $stallIds, string $views, int $itemId = 0): void {
    if ($views === '') { render_sales_matrix($m); return; }
    if (strpos($views, ',') !== false) { render_matrix_mix(matrix_mix($pdo, $m, $stallIds, $views, $itemId)); return; }
    if ($views === 'sold') render_sales_matrix($m, true); else render_flow_view($pdo, $m, $stallIds, $views, $itemId);
}
/** Several view keys ON together (Sold + Unsold + Suspected): ONE table - under every date / stall one column per picked key, side by side. $m = sales_matrix(). Used by the page, the Excel and the PDF.
 *  Returns kinds [key => label], heads [[name, slots]], slots [[id, name, tot]], rows, qty / amt [slot][key], sum [key => [qty, amount, packing]] */
function matrix_mix(PDO $pdo, array $m, array $stallIds, string $views, int $itemId = 0): array {
    $lab = ['sold' => t(($m['src'] ?? '') === 'godown' ? 'if.godown_out' : 'so.flow_sold'), 'unsold' => t('so.flow_unsold'), 'susp' => t('so.flow_susp')];
    $kinds = []; foreach (explode(',', $views) as $v) $kinds[$v] = $lab[$v];
    $ids = array_values(array_unique(array_map('intval', $stallIds))); $in = implode(',', $ids ?: [0]); $H = (int)DAY_ROLLOVER_HOUR; $rg = ($m['mode'] ?? '') === 'range';
    $real = $m['real'] ?? []; $many = $rg && count($real) > 1;
    // the open packets (coupon given, item not given) by item and column: the day is the day the coupon was taken
    require_once __DIR__ . '/orders.php'; $sus = suspect_is_sql('o'); $ct = (string)($m['ctype'] ?? 'all'); $cmb = "COALESCE(oi.combo_name, '') <> ''";
    $w = cat_exact_sql('o.category', (string)($m['cat'] ?? '')) . ($itemId ? ' AND oi.item_id = ' . $itemId : '') . (order_items_has_is_open() ? ' AND oi.is_open = 1' : '')
       . ($ct === 'combo' ? " AND $cmb" : ($ct === 'nocombo' ? " AND NOT ($cmb)" : (strncmp($ct, 'c:', 2) === 0 ? ' AND oi.combo_name = ' . $pdo->quote(substr($ct, 2)) : '')));
    $d = "DATE(DATE_SUB(o.created_at, INTERVAL $H HOUR))"; $col = $many ? "CONCAT(o.stall_id, '|', $d)" : ($rg ? $d : 'o.stall_id');
    $q = $pdo->prepare("SELECT x.item_id, x.ck, x.s, SUM(x.q) q, SUM(x.q * x.net) a, SUM(x.q * x.pc) p FROM (SELECT oi.item_id, $col ck, CASE WHEN $sus THEN 1 ELSE 0 END s, oi.qty - oi.delivered_qty q, oi.price - oi.pack_charge net, oi.pack_charge pc
        FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE o.stall_id IN ($in) AND o.created_at >= DATE_ADD(?, INTERVAL $H HOUR) AND o.created_at < DATE_ADD(?, INTERVAL " . (24 + $H) . " HOUR)$w) x WHERE x.q > 0 GROUP BY x.item_id, x.ck, x.s");
    $q->execute([$m['from'], $m['to']]); $open = []; $sum = array_fill_keys(array_keys($kinds), [0, 0.0, 0.0]); $has = [];
    foreach ($q->fetchAll() as $r) {
        $k = (int)$r['s'] ? 'susp' : 'unsold'; if (!isset($kinds[$k])) continue;
        $open[(int)$r['item_id']][(string)$r['ck']][$k] = [(int)$r['q'], (float)$r['a']]; $has[(int)$r['ck']] = 1;
        $sum[$k] = [$sum[$k][0] + (int)$r['q'], $sum[$k][1] + (float)$r['a'], $sum[$k][2] + (float)$r['p']];
    }
    // the columns: every stall with its dates + total, or the dates, or the stalls
    $slots = []; $heads = []; $sold = isset($kinds['sold']);
    if ($many) {
        $days = []; for ($t = strtotime($m['from']); $t <= strtotime($m['to']); $t = strtotime('+1 day', $t)) $days[date('Y-m-d', $t)] = date('d-m-Y', $t);
        if ($sold) foreach ($m['stalls'] as $s) $has[(int)$s['id']] = 1;
        $show = count($real) >= count(matrix_food_stalls($pdo)) ? (array_values(array_filter($real, fn($s) => isset($has[(int)$s['id']]))) ?: $real) : $real;   // All stalls: a stall with nothing at all gets no empty columns
        foreach ($show as $s) {
            $heads[] = [$s['name'], count($days) + 1];
            foreach ($days as $k => $n) $slots[] = ['id' => $s['id'] . '|' . $k, 'name' => $n];
            $slots[] = ['id' => $s['id'] . '|T', 'name' => t('common.total'), 'tot' => 1];
        }
    } else { foreach ($m['stalls'] as $s) $slots[] = ['id' => (string)$s['id'], 'name' => $s['name']]; $heads[] = [$m['colhead'] ?? t('common.stall'), count($slots)]; }
    // the rows: everything sold + every item that has open packets, in the order of the sheet
    $items = []; if ($sold) foreach ($m['items'] as $it) $items[(int)$it['id']] = $it;
    if ($miss = array_diff(array_keys($open), array_keys($items))) foreach ($pdo->query('SELECT id, name, price FROM items WHERE id IN (' . implode(',', array_map('intval', $miss)) . ')')->fetchAll() as $r) $items[(int)$r['id']] = ['id' => (int)$r['id'], 'name' => $r['name'], 'per' => [], 'qty' => 0, 'rate' => (float)$r['price'], 'amt' => 0.0, 'cb' => []];
    ksort($items); $rows = []; $qty = []; $amt = [];
    foreach ($items as $id => $it) {
        $row = ['name' => $it['name'], 'rate' => (float)$it['rate'], 'c' => [], 'q' => array_fill_keys(array_keys($kinds), 0), 'a' => array_fill_keys(array_keys($kinds), 0.0), 'cb' => $it['cb'] ?? []];
        if ($sold) { $row['q']['sold'] = (int)$it['qty']; $row['a']['sold'] = (float)$it['amt']; $sum['sold'][0] += (int)$it['qty']; $sum['sold'][1] += (float)$it['amt']; }
        $run = [];   // the open packets of the stall up to its total column
        foreach ($slots as $i => $s) foreach ($kinds as $k => $_) {
            if ($k === 'sold') { $v = (int)($it['per'][$s['id']] ?? 0); $a = 0.0; }
            elseif (!empty($s['tot'])) { [$v, $a] = $run[$k] ?? [0, 0.0]; unset($run[$k]); }
            else { [$v, $a] = $open[$id][$s['id']][$k] ?? [0, 0.0]; $run[$k] = [($run[$k][0] ?? 0) + $v, ($run[$k][1] ?? 0.0) + $a]; $row['q'][$k] += $v; $row['a'][$k] += $a; }
            $row['c'][$i][$k] = $v; $qty[$i][$k] = ($qty[$i][$k] ?? 0) + $v; $amt[$i][$k] = ($amt[$i][$k] ?? 0.0) + $a;
        }
        if (array_sum($row['q']) > 0) $rows[] = $row;
    }
    if ($sold) foreach ($slots as $i => $s) $amt[$i]['sold'] = (float)($m['camt']['col'][$s['id']][0] ?? 0);
    $lines = [];   // under the table: [label, amount, bold]
    if ($sold) $lines = ($m['src'] ?? '') === 'godown' ? [[t('if.godown_amt'), (float)$m['sub'], true]] : (!empty($m['bk']) ? [[t('mx.sub_orig'), $m['sub'], true], [t('mx.disc_total'), -$m['disc'], false], [t('mx.final_price'), round($m['sub'] - $m['disc'], 2), true]] : [[t('mx.sub_total'), (float)$m['sub'], true]]);
    if (isset($kinds['unsold'])) { $lines[] = [t('mx.i_unsold', ['n' => $sum['unsold'][0]]), $sum['unsold'][1], true]; if ($sum['unsold'][2] > 0) $lines[] = [t('mx.i_unsold_pack'), $sum['unsold'][2], false]; }
    if (isset($kinds['susp'])) { $lines[] = [t('mx.i_susp', ['n' => $sum['susp'][0]]), $sum['susp'][1], true]; if ($sum['susp'][2] > 0) $lines[] = [t('mx.suspect_pack'), $sum['susp'][2], false]; }
    return ['kinds' => $kinds, 'heads' => $heads, 'slots' => $slots, 'rows' => $rows, 'qty' => $qty, 'amt' => $amt, 'sum' => $sum, 'lines' => $lines, 'split' => $sold ? ($m['split'] ?? []) : []];
}
/** an amount in a narrow cell: no .00, empty when 0 */
function matrix_short(float $v): string { $v = round($v, 2); return $v == 0.0 ? '' : number_format($v, floor($v) == $v ? 0 : 2); }
function render_matrix_mix(array $x): void {
    $K = $x['kinds']; $k = count($K); $ns = count($x['slots']); $sp = $x['split']; $all = 1 + $ns * $k + count($sp) + $k + 1 + $k;
    $cls = fn(string $kind, bool $st) => 'num' . ($kind === 'sold' ? '' : ($kind === 'susp' ? ' sp' : ' un')) . ($st ? ' st' : '');
    $sub = function () use ($K) { foreach ($K as $kind => $l) echo '<th' . ($kind === 'sold' ? '' : ' class="' . ($kind === 'susp' ? 'sp' : 'un') . '"') . '>' . e($l) . '</th>'; }; ?>
<div class="st-wrap"><table class="matrix mx-wide mx-mix">
  <thead>
    <tr><th rowspan="3" class="l"><?= e(t('th.item')) ?></th><?php foreach ($x['heads'] as [$n, $c]): ?><th colspan="<?= max(1, $c * $k) ?>"><?= e($n) ?></th><?php endforeach; ?><?php foreach ($sp as $cn): ?><th rowspan="3"><?= e($cn) ?></th><?php endforeach; ?><th colspan="<?= $k ?>" rowspan="2"><?= e(t('common.total')) ?></th><th rowspan="3"><?= e(t('th.rate')) ?></th><th colspan="<?= $k ?>" rowspan="2"><?= e(t('th.amount')) ?></th></tr>
    <tr><?php foreach ($x['slots'] as $s): ?><th colspan="<?= $k ?>"><?= e($s['name']) ?></th><?php endforeach; ?></tr>
    <tr><?php foreach ($x['slots'] as $_) $sub(); $sub(); $sub(); ?></tr>
  </thead>
  <tbody>
  <?php foreach ($x['rows'] as $r): ?>
    <tr><td class="l"><?= e($r['name']) ?></td><?php foreach ($x['slots'] as $i => $s) foreach ($K as $kind => $_): ?><td class="<?= $cls($kind, !empty($s['tot'])) ?>"><?= $r['c'][$i][$kind] ?: '' ?></td><?php endforeach; ?><?php foreach ($sp as $ck => $_): ?><td class="num"><?= (int)($r['cb'][$ck] ?? 0) ?: '' ?></td><?php endforeach; ?><?php foreach ($K as $kind => $_): ?><td class="<?= $cls($kind, true) ?>"><?= $r['q'][$kind] ?: '' ?></td><?php endforeach; ?><td class="num"><?= e(matrix_num($r['rate'])) ?></td><?php foreach ($K as $kind => $_): ?><td class="<?= $cls($kind, false) ?>"><?= e(matrix_short($r['a'][$kind])) ?></td><?php endforeach; ?></tr>
  <?php endforeach; ?>
  <?php if (!$x['rows']): ?><tr><td colspan="<?= $all ?>" class="muted"><?= e(t('view.none')) ?></td></tr><?php endif; ?>
    <tr class="sum b"><td class="l"><?= e(t('mx.tot_qty')) ?></td><?php foreach ($x['slots'] as $i => $_s) foreach ($K as $kind => $_): ?><td class="num"><?= ($x['qty'][$i][$kind] ?? 0) ?: '' ?></td><?php endforeach; ?><?php foreach ($sp as $ck => $_): ?><td class="num"><?= array_sum(array_map(fn($r) => (int)($r['cb'][$ck] ?? 0), $x['rows'])) ?: '' ?></td><?php endforeach; ?><?php foreach ($K as $kind => $_): ?><td class="num"><?= (int)$x['sum'][$kind][0] ?></td><?php endforeach; ?><?= str_repeat('<td></td>', 1 + $k) ?></tr>
    <tr class="sum b"><td class="l"><?= e(t('mx.tot_amt')) ?></td><?php foreach ($x['slots'] as $i => $_s) foreach ($K as $kind => $_): ?><td class="num"><?= e(matrix_short((float)($x['amt'][$i][$kind] ?? 0))) ?></td><?php endforeach; ?><?= str_repeat('<td></td>', count($sp) + $k + 1) ?><?php foreach ($K as $kind => $_): ?><td class="num"><?= e(matrix_short($x['sum'][$kind][1])) ?></td><?php endforeach; ?></tr>
  </tbody>
</table></div>
<table class="matrix mx-lines"><tbody><?php foreach ($x['lines'] as [$l, $v, $b]): ?><tr class="sum <?= $b ? 'b' : '' ?>"><td class="r"><?= e($l) ?></td><td class="num"><?= e(matrix_num((float)$v)) ?></td></tr><?php endforeach; ?></tbody></table>
<?php foreach (['unsold' => 'view.note_unsold', 'susp' => 'view.note_susp'] as $kind => $n) if (isset($K[$kind])): ?><p class="muted small"><?= e($K[$kind] . ': ' . t($n)) ?></p><?php endif; ?>
<?php }
function matrix_mix_xlsx(array $x, array $m, string $filename): void {
    $rows = []; $mg = []; $put = function (int $r, int $c, $v, int $s) use (&$rows) { $rows[$r][$c] = [$v, $s]; }; $L = 'matrix_xlsx_col';
    $K = array_keys($x['kinds']); $k = count($K); $sp = $x['split']; $w = count($x['slots']) * $k; $a = 1 + $w; $b = $a + count($sp); $last = $b + 2 * $k;   // $a = first combo column, $b = first total column, $last = last amount column
    $put(0, 0, report_brand() . ' — ' . t('rep.heading'), 1); $put(1, 0, t('exp.period') . ': ' . matrix_period($m) . ' · ' . implode(' + ', $x['kinds']) . (($cl = matrix_ct_label($m)) !== '' ? ' · ' . t('ct.label') . ': ' . $cl : ''), 2);
    for ($r = 3; $r <= 5; $r++) for ($c = 0; $c <= $last; $c++) $put($r, $c, '', 3);
    $head = function (int $r1, int $c1, int $r2, int $c2, string $t) use ($put, &$mg, $L) { $put($r1, $c1, $t, 3); if ($r1 !== $r2 || $c1 !== $c2) $mg[] = $L($c1) . ($r1 + 1) . ':' . $L($c2) . ($r2 + 1); };
    $head(3, 0, 5, 0, t('th.item')); $c = 1; foreach ($x['heads'] as [$n, $cnt]) { if ($cnt) $head(3, $c, 3, $c + $cnt * $k - 1, (string)$n); $c += $cnt * $k; }
    foreach ($x['slots'] as $i => $s) { $head(4, 1 + $i * $k, 4, $i * $k + $k, (string)$s['name']); foreach ($K as $j => $kind) $put(5, 1 + $i * $k + $j, $x['kinds'][$kind], 3); }
    foreach (array_values($sp) as $i => $cn) $head(3, $a + $i, 5, $a + $i, (string)$cn);
    $head(3, $b, 4, $b + $k - 1, t('common.total')); $head(3, $b + $k, 5, $b + $k, t('th.rate')); $head(3, $b + $k + 1, 4, $last, t('th.amount'));
    foreach ($K as $j => $kind) { $put(5, $b + $j, $x['kinds'][$kind], 3); $put(5, $b + $k + 1 + $j, $x['kinds'][$kind], 3); }
    $r = 6; $cell = fn($v, int $s) => $v ? [$v, $s] : ['', 4];
    foreach ($x['rows'] as $it) {
        $put($r, 0, $it['name'], 4);
        foreach ($x['slots'] as $i => $s) foreach ($K as $j => $kind) $put($r, 1 + $i * $k + $j, ...$cell((int)$it['c'][$i][$kind], !empty($s['tot']) ? 10 : 5));
        foreach (array_keys($sp) as $i => $ck) $put($r, $a + $i, ...$cell((int)($it['cb'][$ck] ?? 0), 5));
        foreach ($K as $j => $kind) { $put($r, $b + $j, ...$cell((int)$it['q'][$kind], 10)); $put($r, $b + $k + 1 + $j, ...$cell(round((float)$it['a'][$kind], 2), 6)); }
        $put($r, $b + $k, (float)$it['rate'], 6); $r++;
    }
    for ($i = 0; $i < 2; $i++) for ($c = 0; $c <= $last; $c++) $put($r + $i, $c, '', 4);
    $put($r, 0, t('mx.tot_qty'), 8); $put($r + 1, 0, t('mx.tot_amt'), 8);
    foreach ($x['slots'] as $i => $s) foreach ($K as $j => $kind) { $put($r, 1 + $i * $k + $j, ...$cell((int)($x['qty'][$i][$kind] ?? 0), 10)); $put($r + 1, 1 + $i * $k + $j, ...$cell(round((float)($x['amt'][$i][$kind] ?? 0), 2), 7)); }
    foreach (array_keys($sp) as $i => $ck) $put($r, $a + $i, ...$cell(array_sum(array_map(fn($it) => (int)($it['cb'][$ck] ?? 0), $x['rows'])), 10));
    foreach ($K as $j => $kind) { $put($r, $b + $j, (int)$x['sum'][$kind][0], 10); $put($r + 1, $b + $k + 1 + $j, round((float)$x['sum'][$kind][1], 2), 7); }
    $r += 3;
    foreach ($x['lines'] as [$l, $v, $bold]) { $put($r, 0, $l, $bold ? 8 : 9); $put($r, 1, round((float)$v, 2), $bold ? 7 : 6); $r++; }
    matrix_xlsx_out($rows, $mg, $last + 1, $filename);
}
/** Unsold / Suspected view: the open packets item by item (qty + amount) for the picked stalls, days and category */
function render_flow_view(PDO $pdo, array $m, array $stallIds, string $view, int $itemId = 0): void {
    $oCat = cat_exact_sql('o.category', (string)($m['cat'] ?? ''));
    $fl = stall_item_flow($pdo, $stallIds, $m['from'], $m['to'], $itemId, $oCat, true);
    $k = $view === 'susp' ? 'susp' : 'unsold'; $ak = $view === 'susp' ? 'susp_amt' : 'uns_amt';
    $nm = []; foreach ($pdo->query('SELECT id, name FROM items WHERE event_id = ' . ev())->fetchAll() as $r) $nm[(int)$r['id']] = $r['name'];
    $rows = []; $tq = 0; $ta = 0.0; $tp = 0.0;
    foreach ($fl as $id => $f) { if ((int)$f[$k] <= 0) continue; $rows[] = [$nm[$id] ?? ('#' . $id), (int)$f[$k], (float)$f[$ak], (float)($view === 'susp' ? 0 : $f['uns_pack'])]; $tq += (int)$f[$k]; $ta += (float)$f[$ak]; $tp += $view === 'susp' ? 0 : (float)$f['uns_pack']; }
    usort($rows, fn($a, $b) => strcasecmp($a[0], $b[0]));
    $pk = $view !== 'susp'; ?>
<div class="st-wrap"><table class="matrix">
  <thead><tr><th class="l"><?= e(t('th.item')) ?></th><th><?= e(t('th.qty')) ?></th><th><?= e(t('th.amount')) ?></th><?php if ($pk): ?><th><?= e(t('mx.packing')) ?></th><?php endif; ?></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?><tr><td class="l"><?= e($r[0]) ?></td><td class="num"><?= (int)$r[1] ?></td><td class="num"><?= e(matrix_num($r[2])) ?></td><?php if ($pk): ?><td class="num"><?= e(matrix_num($r[3])) ?></td><?php endif; ?></tr><?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="<?= $pk ? 4 : 3 ?>" class="muted"><?= e(t('view.none')) ?></td></tr><?php endif; ?>
  <tr class="sum b"><td class="l"><?= e(t('common.total')) ?></td><td class="num"><?= $tq ?></td><td class="num"><?= e(matrix_num($ta)) ?></td><?php if ($pk): ?><td class="num"><?= e(matrix_num($tp)) ?></td><?php endif; ?></tr>
  </tbody>
</table></div>
<p class="muted small"><?= e(t($view === 'susp' ? 'view.note_susp' : 'view.note_unsold')) ?></p>
<?php }
function matrix_src(array $g): string { return (($g['src'] ?? '') === 'godown') ? 'godown' : 'orders'; }
function sales_matrix(PDO $pdo, array $stallIds, string $from, string $to, string $mode = 'all', string $cat = '', int $itemId = 0, string $src = 'orders', string $ctype = 'all'): array {
    $cmb = "COALESCE(oi.combo_name, '') <> ''"; $cfilter = $ctype === 'combo' ? " AND $cmb" : ($ctype === 'nocombo' ? " AND NOT ($cmb)" : (strncmp($ctype, 'c:', 2) === 0 ? ' AND oi.combo_name = ' . $pdo->quote(substr($ctype, 2)) : ''));
    $split = ($ctype === 'split' && $src === 'orders' && function_exists('is_book') && is_book() && function_exists('disc_ready') && disc_ready());
    $stallIds0 = array_values(array_unique(array_map('intval', $stallIds)));
    $oCat = cat_exact_sql('o.category', $cat); $iCat = cat_exact_sql('category', $cat);   // a category of a group is reported on its own
    $combined = cat_group_label($cat, $stallIds0);   // cash / online are collected together for a group: shown only in the All view
    $stallIds = array_values(array_unique(array_map('intval', $stallIds)));
    if (!$stallIds) return ['stalls' => [], 'items' => [], 'sub' => 0.0, 'refund' => 0.0, 'pack' => 0.0, 'total' => 0.0, 'cash' => 0.0, 'diff' => 0.0, 'grand' => 0.0, 'unsold' => 0.0, 'unsold_pack' => 0.0, 'from' => $from, 'to' => $to];
    $in = implode(',', array_fill(0, count($stallIds), '?'));
    $stalls = $pdo->prepare("SELECT id, name FROM stalls WHERE event_id = " . ev() . " AND id IN ($in) ORDER BY id"); $stalls->execute($stallIds); $stalls = $stalls->fetchAll();
    $H = (int)DAY_ROLLOVER_HOUR;
    // business day range (index friendly): from 02:00 of the first day up to 02:00 after the last day. Params: [from, to]
    $day = fn(string $col) => "$col >= DATE_ADD(?, INTERVAL $H HOUR) AND $col < DATE_ADD(?, INTERVAL " . (24 + $H) . " HOUR)";

    // sold (delivered) per item and per stall that took the order
    // columns: the stalls, or (date range) one column per business date
    $byDate = $mode === 'range'; $perStall = $byDate && count($stalls) > 1;   // several stalls: the column id is "stall|date", and "stall|T" = the total of the stall
    $dCol = fn(string $sid, string $d) => $perStall ? "CONCAT($sid, '|', $d)" : $d;
    $colExpr = $byDate ? $dCol('o.stall_id', "DATE(DATE_SUB(d.delivered_at, INTERVAL $H HOUR))") : 'o.stall_id';
    $bk = function_exists('is_book') && is_book() && function_exists('disc_ready') && disc_ready() && $src === 'orders';   // Satsang Sahitya Store: the sheet shows the ORIGINAL price; the discount (item + combo) is one line below
    $net = '(oi.price - oi.pack_charge)'; $lst = $bk ? "(CASE WHEN COALESCE(oi.list_price, 0) > 0 THEN oi.list_price ELSE $net END)" : $net;
    $st = $pdo->prepare("SELECT oi.item_id, $colExpr sid, SUM(d.qty) q, SUM(d.qty * $lst) amt, " . ($bk ? "SUM(d.qty * ($lst - $net))" : '0') . " dsc, SUM(d.qty * oi.pack_charge) pack
        FROM deliveries d JOIN order_items oi ON oi.id = d.order_item_id JOIN orders o ON o.id = oi.order_id
        WHERE o.stall_id IN ($in) AND " . $day('d.delivered_at') . $oCat . ($itemId ? ' AND oi.item_id = ' . $itemId : '') . $cfilter . " GROUP BY oi.item_id, $colExpr");
    $st->execute(array_merge($stallIds, [$from, $to]));
    $sold = []; $packTotal = 0.0; $dayAmt = [];
    $godown = $src === 'godown';
    if ($godown) {   // stock given from the godown: first assign (by its date) + dispatched stock orders (by business day of the dispatch)
        $gi = $itemId ? ' AND %s = ' . $itemId : '';
        $gc1 = $byDate ? $dCol('a.stall_id', 'a.assign_date') : 'a.stall_id'; $gc2 = $byDate ? $dCol('so.stall_id', "DATE(DATE_SUB(so.dispatched_at, INTERVAL $H HOUR))") : 'so.stall_id';
        $rowsG = [];
        try {
            $q1 = $pdo->prepare("SELECT a.item_id, $gc1 sid, SUM(a.qty) q FROM stock_first_assign a WHERE a.stall_id IN ($in) AND a.assign_date BETWEEN ? AND ?" . sprintf($gi, 'a.item_id') . " GROUP BY a.item_id, $gc1");
            $q1->execute(array_merge($stallIds, [$from, $to])); foreach ($q1->fetchAll() as $r) $rowsG[] = $r;
        } catch (Throwable $e) { /* first assign not installed */ }
        $q2 = $pdo->prepare("SELECT soi.item_id, $gc2 sid, SUM(soi.qty) q FROM stock_orders so JOIN stock_order_items soi ON soi.stock_order_id = so.id
            WHERE so.status = 'dispatched' AND so.stall_id IN ($in) AND " . $day('so.dispatched_at') . ($itemId ? ' AND soi.item_id = ' . $itemId : '') . " GROUP BY soi.item_id, $gc2");
        $q2->execute(array_merge($stallIds, [$from, $to])); foreach ($q2->fetchAll() as $r) $rowsG[] = $r;
        foreach ($rowsG as $r) { $k = (int)$r['item_id']; $ck = $byDate ? (string)$r['sid'] : (int)$r['sid']; $sold[$k][$ck] = ['q' => ($sold[$k][$ck]['q'] ?? 0) + (int)$r['q'], 'amt' => 0.0]; }
    }
    foreach ($godown ? [] : $st->fetchAll() as $r) {
        $k = (int)$r['item_id']; $ck = $byDate ? (string)$r['sid'] : (int)$r['sid'];
        $sold[$k][$ck] = ['q' => (int)$r['q'], 'amt' => (float)$r['amt'], 'dsc' => (float)$r['dsc']]; $discTotal = ($discTotal ?? 0.0) + (float)$r['dsc'];
        $packTotal += (float)$r['pack'];
        if ($byDate) $dayAmt[$ck] = ($dayAmt[$ck] ?? 0.0) + (float)$r['amt'];
    }
    $csplit = []; $ccols = []; $cbA = []; $camt = ['col' => [], 'cb' => []];   // item id => [combo => qty, '' => qty of single pieces]; the columns
    if ($split) {
        $cq = $pdo->prepare("SELECT oi.item_id, COALESCE(oi.combo_name, '') cn, SUM(d.qty) q, SUM(d.qty * $lst) a, SUM(d.qty * $net) f
            FROM deliveries d JOIN order_items oi ON oi.id = d.order_item_id JOIN orders o ON o.id = oi.order_id
            WHERE o.stall_id IN ($in) AND " . $day('d.delivered_at') . $oCat . ($itemId ? ' AND oi.item_id = ' . $itemId : '') . " GROUP BY oi.item_id, COALESCE(oi.combo_name, '')");
        $cq->execute(array_merge($stallIds, [$from, $to])); $ccols = matrix_combos($pdo, $from, $to);   // one column for every combo of these days, then the single pieces
        foreach ($cq->fetchAll() as $r) { $ck = matrix_ckey((string)$r['cn']); if ($ck !== '') $ccols[$ck] ??= trim((string)$r['cn']); $csplit[(int)$r['item_id']][$ck] = ($csplit[(int)$r['item_id']][$ck] ?? 0) + (int)$r['q']; $cbA[(int)$r['item_id']][] = [$ck, (float)$r['a'], (float)$r['f']]; }
        $ccols[''] = t('ct.single');
    }
    $realStalls = $stalls; $groups = [];
    if ($byDate) {
        $stalls = []; $days = [];
        for ($t = strtotime($from); $t <= strtotime($to); $t = strtotime('+1 day', $t)) $days[] = ['id' => date('Y-m-d', $t), 'name' => date('d-m-Y', $t)];
        if (!$perStall) $stalls = $days;
        else {
            $show = $realStalls;
            if (count($realStalls) >= count(matrix_food_stalls($pdo))) {   // All stalls: a stall that sold nothing in these days gets no empty columns (a ticked stall always has its columns)
                $has = []; foreach ($sold as $c) foreach ($c as $ck => $_) $has[(int)$ck] = 1;
                $show = array_values(array_filter($realStalls, fn($s) => isset($has[(int)$s['id']]))) ?: $realStalls;
            }
            foreach ($show as $s) {
                $groups[] = ['name' => $s['name'], 'n' => count($days) + 1];
                foreach ($days as $d) $stalls[] = ['id' => $s['id'] . '|' . $d['id'], 'name' => $d['name'], 'full' => $s['name'] . ' ' . $d['name']];
                $stalls[] = ['id' => $s['id'] . '|T', 'name' => t('common.total'), 'full' => $s['name'] . ' ' . t('common.total'), 'tot' => 1];
            }
        }
    }
    // every sellable item is a row (also an item that was hidden later but sold in these days)
    $items = [];
    foreach ($pdo->query('SELECT id, name, price, is_active FROM items WHERE event_id = ' . ev() . ' AND stock_only = 0' . $iCat . ($itemId ? ' AND id = ' . $itemId : '') . ' ORDER BY id')->fetchAll() as $i) {
        $id = (int)$i['id'];
        if ((int)$i['is_active'] !== 1 && empty($sold[$id])) continue;
        $per = []; $tq = 0; $ta = 0.0; $sq = 0;
        foreach ($stalls as $s) {
            if (!empty($s['tot'])) { $per[$s['id']] = $sq; $sq = 0; continue; }   // the total of this stall = its dates before it
            $c = $sold[$id][$s['id']] ?? ['q' => 0, 'amt' => 0.0];
            if ($godown) { $c['amt'] = $c['q'] * (float)$i['price']; if ($byDate) $dayAmt[$s['id']] = ($dayAmt[$s['id']] ?? 0.0) + $c['amt']; }
            $per[$s['id']] = $c['q']; $tq += $c['q']; $sq += $c['q']; $ta += $c['amt'];
            $camt['col'][$s['id']] = [($camt['col'][$s['id']][0] ?? 0.0) + $c['amt'], ($camt['col'][$s['id']][1] ?? 0.0) + $c['amt'] - ($c['dsc'] ?? 0.0)];
        }
        foreach ($cbA[$id] ?? [] as [$ck, $ca, $cf]) $camt['cb'][$ck] = [($camt['cb'][$ck][0] ?? 0.0) + $ca, ($camt['cb'][$ck][1] ?? 0.0) + $cf];
        if ($mode !== 'all' && $tq === 0) continue;   // a date / date range: only the items that were sold
        $items[] = ['id' => $id, 'name' => $i['name'], 'cb' => $csplit[$id] ?? [], 'per' => $per, 'qty' => $tq, 'rate' => $tq > 0 ? round($ta / $tq, 2) : (float)$i['price'], 'amt' => round($ta, 2)];
    }
    $sd = 0.0; $sc = [0.0, 0.0];   // the amounts of the stall totals
    if ($groups) foreach ($stalls as $s) {
        if (!empty($s['tot'])) { $dayAmt[$s['id']] = $sd; $camt['col'][$s['id']] = $sc; $sd = 0.0; $sc = [0.0, 0.0]; continue; }
        $sd += $dayAmt[$s['id']] ?? 0.0; $sc = [$sc[0] + ($camt['col'][$s['id']][0] ?? 0.0), $sc[1] + ($camt['col'][$s['id']][1] ?? 0.0)];
    }
    $sub = round(array_sum(array_column($items, 'amt')), 2);
    $disc = $bk ? round($discTotal ?? 0.0, 2) : 0.0;   // item discounts + combo discounts together
    $pack = round($packTotal, 2);
    // refunds of the period (information only: sold packets that were taken back are already out of the item rows, undelivered ones were never sold)
    $refund = 0.0;
    try {
        $rf = $pdo->prepare("SELECT COALESCE(SUM(r.amount), 0) FROM refunds r JOIN users ru ON ru.id = r.user_id LEFT JOIN orders ro ON ro.id = r.order_id WHERE r.stall_id IN ($in) AND " . $day('r.refunded_at') . cat_exact_sql('COALESCE(ro.category, ru.category)', $cat)); $rf->execute(array_merge($stallIds, [$from, $to]));
        $refund = round((float)$rf->fetchColumn(), 2);
    } catch (Throwable $e) { /* refunds table not created yet */ }
    $susp = suspect_on() ? suspect_summary($pdo, $stallIds, $from, $to, $oCat) : null;   // suspected coupons: the money was received, so amount + packaging belong to the Total
    $total = round($sub - $disc + $pack + (float)($susp['amt'] ?? 0) + (float)($susp['pack'] ?? 0), 2);

    $w = "entry_date BETWEEN ? AND ? AND stall_id IN ($in)"; $p = array_merge([$from, $to], $stallIds);
    $a = $pdo->prepare("SELECT COALESCE(SUM(total), 0) FROM cash_entries WHERE $w" . ($cat === '' ? cash_cat_sql('cash_entries.category', 'cash_entries.stall_id') : cat_exact_sql('category', implode(',', array_unique(array_merge(...array_map(fn($c) => cat_expand($c, 0, $stallIds), explode(',', $cat)))))))); $a->execute($p);   // all categories: a category that is OFF for a stall is left out for that stall
    // online collection is recorded per category (section 23); rows without a category count only when every category is shown
    $b = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM online_collections WHERE $w" . ($cat === '' ? (function_exists('online_cat_ready') && online_cat_ready() ? cash_cat_sql('online_collections.category', 'online_collections.stall_id') : '') : (function_exists('online_cat_ready') && online_cat_ready() ? cat_exact_sql('category', $cat) : ' AND 1 = 0'))); $b->execute($p);
    $cash = round((float)$a->fetchColumn() + (float)$b->fetchColumn(), 2);
    if (!cash_role_on()) {   // Cash Collection OFF: no cash person -> compare the sales with the money the stall admin collected (Coupon Cashiers + direct collection)
        $uq = $pdo->prepare("SELECT COALESCE(SUM(cash_total + online_amount), 0) FROM user_collections WHERE $w" . ($cat === '' ? '' : ' AND user_id IN (SELECT id FROM users WHERE 1 = 1' . cat_exact_sql('category', $cat) . ')')); $uq->execute($p);
        require_once __DIR__ . '/user_collect.php';
        $cash = round((float)$uq->fetchColumn() + array_sum(array_map(fn($r) => (float)$r['s'], admin_money($pdo, $from, $to, $stallIds, $cat === '' ? '' : cat_exact_sql('o.category', $cat)))), 2);
        if (function_exists('direct_ready') && direct_ready()) { $dq = $pdo->prepare("SELECT COALESCE(SUM(cash_amount + online_amount), 0) FROM direct_collections WHERE $w" . ($cat === '' ? '' : cat_exact_sql('category', $cat))); $dq->execute($p); $cash = round($cash + (float)$dq->fetchColumn(), 2); }
    }

    require_once __DIR__ . '/orders.php';   // order_items_has_is_open()
    $isOpen = order_items_has_is_open() ? ' AND oi.is_open = 1' : '';   // only the open lines have undelivered packets: they are found through their index, not by reading every order of the period
    $u = $pdo->prepare("SELECT COALESCE(SUM((oi.qty - oi.delivered_qty) * (oi.price - oi.pack_charge)), 0) a, COALESCE(SUM((oi.qty - oi.delivered_qty) * oi.pack_charge), 0) p FROM order_items oi JOIN orders o ON o.id = oi.order_id
        WHERE o.stall_id IN ($in) AND " . $day('o.created_at') . $oCat . $isOpen . ' AND NOT ' . suspect_is_sql('o'));   // a suspected coupon is counted under "Suspected", not as unsold
    $u->execute(array_merge($stallIds, [$from, $to]));
    $uns = $u->fetch();   // value and packing charge of the same undelivered packets
    return ['cat' => $cat, 'mode' => $mode, 'src' => $src, 'bk' => $bk, 'disc' => $disc, 'ctype' => $ctype, 'split' => $ccols, 'camt' => $camt, 'cnt' => function_exists('is_book') && is_book(), 'filtered' => ($itemId > 0 || $godown || $cfilter !== ''), 'stall_names' => implode(', ', array_column($realStalls, 'name')),
            'colhead' => $byDate ? (count($realStalls) === 1 || count($realStalls) < count(matrix_food_stalls($pdo)) ? implode(', ', array_column($realStalls, 'name')) : t('mx.all_stalls')) : t('common.stall'),
            'daytot' => array_map(fn($v) => round($v, 2), $dayAmt),
            'stalls' => $stalls, 'groups' => $groups, 'real' => $realStalls, 'items' => $items, 'sub' => $sub, 'refund' => $refund, 'pack' => $pack, 'total' => $total, 'cash' => $cash, 'combined' => $combined,
            'diff' => round($cash - $total, 2), 'grand' => $cash, 'unsold' => round((float)$uns['a'], 2), 'unsold_pack' => round((float)$uns['p'], 2), 'susp' => $susp,
            'iflow' => ($itemId > 0 && !$godown) ? (stall_item_flow($pdo, $stallIds, $from, $to, $itemId, $oCat)[$itemId] ?? ['sold' => 0, 'unsold' => 0, 'uns_amt' => 0.0, 'uns_pack' => 0.0, 'susp' => 0, 'susp_amt' => 0.0]) : null, 'ipack' => round($packTotal, 2), 'from' => $from, 'to' => $to];
}

/** The summary lines under the item rows: [label, amount, bold] */
function matrix_summary_lines(array $m): array {
    $dl = !empty($m['bk']) ? [[t('mx.sub_orig'), $m['sub'], true], [t('mx.disc_total'), -$m['disc'], false], [t('mx.final_price'), round($m['sub'] - $m['disc'], 2), true]] : [[t('mx.sub_total'), $m['sub'], true]];
    if (!empty($m['filtered'])) {
        if (($m['src'] ?? '') === 'godown') return [[t('if.godown_amt'), $m['sub'], true]];
        $f = $m['iflow'] ?? null; if (!$f) return $dl;   // one item: everything of that item - sales, packing, unsold and suspected coupons
        $ex = [];
        if ((float)($m['ipack'] ?? 0) > 0) $ex[] = [t('mx.i_pack'), (float)$m['ipack'], false];
        if (seller_role_on()) { $ex[] = [t('mx.i_unsold', ['n' => (int)$f['unsold']]), (float)$f['uns_amt'], false]; if ((float)$f['uns_pack'] > 0) $ex[] = [t('mx.i_unsold_pack'), (float)$f['uns_pack'], false]; }
        if (suspect_on()) $ex[] = [t('mx.i_susp', ['n' => (int)$f['susp']]), (float)$f['susp_amt'], false];
        return [...$dl, ...$ex];
    }   // an item / godown view: only the total of the rows shown (cash, packing, refund belong to the whole report)
    $names = $m['stall_names'] ?? implode(', ', array_column($m['stalls'], 'name'));
    return [
        ...$dl,
        ...(!empty($m['susp']) ? [[t('mx.suspect', ['n' => (int)$m['susp']['n']]), (float)$m['susp']['amt'], false]] : []),
        ...((float)($m['susp']['pack'] ?? 0) > 0 ? [[t('mx.suspect_pack'), (float)$m['susp']['pack'], false]] : []),   // only when packaging was charged on a suspected coupon
        [t('mx.packing'), $m['pack'], false], [t('common.total'), $m['total'], true],
        ...(($m['combined'] ?? '') !== '' ? [] : [[t(cash_role_on() ? 'mx.cash_online' : 'mx.cash_online_off', ['stalls' => $names]), $m['cash'], false], [t('mx.difference'), $m['diff'], false], [t(cash_role_on() ? 'mx.grand' : 'mx.grand_off'), $m['grand'], true]]),
        [t('mx.refund'), $m['refund'], false],
    ];
}
const MX_FMT = 'matrix_num';
function matrix_num(float $v): string { return number_format($v, 2); }
function matrix_period(array $m): string { return fmt_date(strtotime($m['from'])) . ($m['from'] === $m['to'] ? '' : ' – ' . fmt_date(strtotime($m['to']))); }

function render_sales_matrix(array $m, bool $soldOnly = false): void {
    if ($soldOnly) { $m['susp'] = null; $m['filtered'] = true; $m['iflow'] = null; $m['src'] = $m['src'] ?? 'orders'; }
    $n = count($m['stalls']); $sp = $m['split'] ?? []; $x = count($sp); ?>
<div class="st-wrap"><table class="matrix<?= !empty($m['groups']) ? ' mx-wide' : '' ?>">
  <thead>
    <tr><th rowspan="2" class="l"><?= e(t('th.item')) ?></th><?= matrix_group_heads($m) ?><?php foreach ($sp as $cn): ?><th rowspan="2"><?= e($cn) ?></th><?php endforeach; ?><th rowspan="2"><?= e(t(($m['src'] ?? '') === 'godown' ? 'if.godown_out' : 'mx.total_sales')) ?></th><th rowspan="2"><?= e(t('th.rate')) ?></th><th rowspan="2"><?= e(t('th.amount')) ?></th></tr>
    <tr><?php foreach ($m['stalls'] as $s): ?><th<?= !empty($s['tot']) ? ' class="st"' : '' ?>><?= e($s['name']) ?></th><?php endforeach; if (!$n): ?><th></th><?php endif; ?></tr>
  </thead>
  <tbody>
  <?php foreach ($m['items'] as $k => $it): ?>
    <tr><td class="l"><?= e($it['name']) ?></td>
      <?php foreach ($m['stalls'] as $s): ?><td class="num<?= !empty($s['tot']) ? ' st' : '' ?>"><?= ($v = (int)$it['per'][$s['id']]) ? $v : (($m['mode'] ?? '') === 'range' ? '' : 0) ?></td><?php endforeach; if (!$n): ?><td></td><?php endif; ?>
      <?php foreach ($sp as $ck => $_): ?><td class="num"><?= (int)($it['cb'][$ck] ?? 0) ?></td><?php endforeach; ?>
      <td class="num"><?= (int)$it['qty'] ?></td><td class="num"><?= e(matrix_num($it['rate'])) ?></td><td class="num"><?= e(matrix_num($it['amt'])) ?></td></tr>
  <?php endforeach; ?>
  <?php if (!empty($m['cnt'])): [$per, $all, $cb] = matrix_half_totals($m); /* Book: every column with its own total */ ?>
    <tr class="sum b"><td class="l"><?= e(t('mx.tot_qty')) ?></td><?php foreach ($m['stalls'] as $s): ?><td class="num"><?= $per[$s['id']] ?></td><?php endforeach; if (!$n): ?><td></td><?php endif; ?>
      <?php foreach ($cb as $v): ?><td class="num"><?= $v ?></td><?php endforeach; ?><td class="num"><?= $all ?></td><td></td><td></td></tr>
    <?php foreach (matrix_amount_rows($m) as [$lab, $per, $cb, $tot]): ?>
    <tr class="sum b"><td class="l"><?= e($lab) ?></td><?php foreach (array_merge(array_values($per) ?: [null], array_values($cb)) as $v): ?><td class="num"><?= $v === null ? '' : e(matrix_num($v)) ?></td><?php endforeach; ?><td></td><td></td><td class="num"><?= e(matrix_num($tot)) ?></td></tr>
    <?php endforeach; ?>
  <?php elseif (($m['mode'] ?? '') === 'range'): ?>
    <tr class="sum b"><td class="l"><?= e(t('common.total')) ?></td>
      <?php foreach ($m['stalls'] as $s): ?><td class="num"><?= e(matrix_num((float)($m['daytot'][$s['id']] ?? 0))) ?></td><?php endforeach; ?>
      <?= str_repeat('<td></td>', $x) ?><td class="num"><?= e(matrix_num((float)$m['sub'])) ?></td><td></td><td></td></tr>
  <?php endif; ?>
  <?php foreach (matrix_summary_lines($m) as [$lab, $val, $bold]): ?>
    <tr class="sum <?= $bold ? 'b' : '' ?>"><td colspan="<?= max(1, $n) + 3 + $x ?>" class="r"><?= e($lab) ?></td><td class="num"><?= e(matrix_num($val)) ?></td></tr>
  <?php endforeach; ?>
    <tr class="gap"><td colspan="<?= max(1, $n) + 4 + $x ?>"></td></tr>
    <?php if (seller_role_on() && empty($m['filtered'])): ?><tr class="sum"><td colspan="<?= max(1, $n) + 3 + $x ?>" class="r"><?= e(t('mx.unsold')) ?></td><td class="num"><?= e(matrix_num($m['unsold'])) ?></td></tr>
    <tr class="sum"><td colspan="<?= max(1, $n) + 3 + $x ?>" class="r"><?= e(t('mx.unsold_pack')) ?></td><td class="num"><?= e(matrix_num($m['unsold_pack'] ?? 0)) ?></td></tr><?php endif; ?>
  </tbody>
</table></div>
<p class="muted small"><?= e(t(seller_role_on() ? 'mx.note' : 'mx.note_off', ['time' => day_start_label()])) ?><?= !empty($m['susp']) ? ' ' . e(t('mx.note_susp')) : '' ?></p>
<?php if (!empty($m['cat'])): ?><p class="muted small">ℹ️ <?= e(t('cat.online_note')) ?></p><?php endif; ?>
<?php }

/** Excel (.xlsx) of the sales report, same layout as on the screen */
function sales_matrix_xlsx(array $m, string $filename): void {
    $col = 'matrix_xlsx_col';
    $half = !empty($m['half']);   // half report: no rate, no amount, no summary lines
    $rows = []; $merges = []; $n = max(1, count($m['stalls'])); $sp = $m['split'] ?? []; $x2 = count($sp); $n2 = $n + $x2; $last = $n2 + 3;   // 0-based index of the Amount column
    $put = function (int $r, int $c, $v, int $s) use (&$rows) { $rows[$r][$c] = [$v, $s]; };
    $r = 0; $put($r, 0, report_brand() . ' — ' . t('rep.heading'), 1); $r++;
    $put($r, 0, t('exp.period') . ': ' . matrix_period($m) . (($cl = matrix_ct_label($m)) !== '' ? ' · ' . t('ct.label') . ': ' . $cl : ''), 2); $r += 2;
    $h1 = $r; $put($r, 0, t('th.item'), 3); for ($c = 1; $c <= $n; $c++) $put($r, $c, '', 3); $gr = ($m['groups'] ?? []) ?: [['name' => $m['colhead'] ?? t('common.stall'), 'n' => $n]];
    $put($r, $n2 + 1, t(($m['src'] ?? '') === 'godown' ? 'if.godown_out' : 'mx.total_sales'), 3); if (!$half) { $put($r, $n2 + 2, t('th.rate'), 3); $put($r, $n2 + 3, t('th.amount'), 3); }
    foreach (array_values($sp) as $i => $cn) $put($r, $n + 1 + $i, $cn, 3);
    $r++; $put($r, 0, '', 3); foreach ($m['stalls'] as $i => $s) $put($r, 1 + $i, $s['name'], 3); if (!$m['stalls']) $put($r, 1, '', 3);
    $put($r, $n2 + 1, '', 3); if (!$half) { $put($r, $n2 + 2, '', 3); $put($r, $n2 + 3, '', 3); } for ($i = 1; $i <= $x2; $i++) $put($r, $n + $i, '', 3);
    $merges[] = 'A' . ($h1 + 1) . ':A' . ($h1 + 2);
    $c = 1; foreach ($gr as $g) { $put($h1, $c, $g['name'], 3); if ($g['n'] > 1) $merges[] = $col($c) . ($h1 + 1) . ':' . $col($c + $g['n'] - 1) . ($h1 + 1); $c += $g['n']; }   // one head per stall (or one over all)
    foreach (range($n + 1, $half ? $n2 + 1 : $n2 + 3) as $c) $merges[] = $col($c) . ($h1 + 1) . ':' . $col($c) . ($h1 + 2);
    $r++;
    foreach ($m['items'] as $k => $it) {
        $put($r, 0, $it['name'], 4);
        foreach ($m['stalls'] as $i => $s) { $v = (int)$it['per'][$s['id']]; if ($v || ($m['mode'] ?? '') !== 'range') $put($r, 1 + $i, $v, !empty($s['tot']) ? 10 : 5); else $put($r, 1 + $i, '', 4); }
        if (!$m['stalls']) $put($r, 1, '', 4);
        $put($r, $n2 + 1, (int)$it['qty'], 5); if (!$half) { $put($r, $n2 + 2, (float)$it['rate'], 6); $put($r, $n2 + 3, (float)$it['amt'], 6); } foreach (array_keys($sp) as $i => $ck) $put($r, $n + 1 + $i, (int)($it['cb'][$ck] ?? 0), 5); $r++;
    }
    if ($half || !empty($m['cnt'])) {   // Book: the total count of every column
        [$hp, $hAll, $hc] = matrix_half_totals($m); $put($r, 0, t($half ? 'common.total' : 'mx.tot_qty'), 8); if (!$m['stalls']) $put($r, 1, '', 4);
        foreach ($m['stalls'] as $i => $s) $put($r, 1 + $i, (int)$hp[$s['id']], 10);
        foreach (array_values($hc) as $i => $v) $put($r, $n + 1 + $i, (int)$v, 10); $put($r, $n2 + 1, (int)$hAll, 10); if (!$half) { $put($r, $n2 + 2, '', 4); $put($r, $n2 + 3, '', 4); } $r++;
        if (!$half) foreach (matrix_amount_rows($m) as [$lab, $per, $cb, $tot]) {
            $put($r, 0, $lab, 8); foreach (array_merge(array_values($per) ?: [''], array_values($cb), ['', '', $tot]) as $i => $v) $put($r, 1 + $i, $v, $v === '' ? 4 : 7); $r++;
        }
    } elseif (($m['mode'] ?? '') === 'range') {   // total amount per date
        $put($r, 0, t('common.total'), 8);
        foreach ($m['stalls'] as $i => $s) $put($r, 1 + $i, (float)($m['daytot'][$s['id']] ?? 0), 7);
        $put($r, $n2 + 1, (float)$m['sub'], 7); $put($r, $n2 + 2, '', 4); $put($r, $n2 + 3, '', 4); $r++;
    }
    $sum = function (string $lab, float $v, bool $bold) use (&$r, $put, $n2, &$merges, $col) {
        for ($c = 0; $c <= $n2 + 2; $c++) $put($r, $c, $c === $n2 + 2 ? $lab : '', $bold ? 8 : 9);
        $put($r, $n2 + 3, $v, $bold ? 7 : 6); $merges[] = 'A' . ($r + 1) . ':' . $col($n2 + 2) . ($r + 1); $r++;
    };
    if (!$half) foreach (matrix_summary_lines($m) as [$lab, $val, $bold]) $sum($lab, (float)$val, (bool)$bold);
    if (!$half && seller_role_on() && empty($m['filtered'])) { $r++; $sum(t('mx.unsold'), (float)$m['unsold'], true); $r++; $sum(t('mx.unsold_pack'), (float)($m['unsold_pack'] ?? 0), false); }   // Serving OFF: no unsold row
    matrix_xlsx_out($rows, $merges, $n2 + 4, $filename);
}
/** 0-based column number -> Excel letters */
function matrix_xlsx_col(int $i): string { $s = ''; for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s; return $s; }
/** writes the sheet and sends it. $rows[row][column] = [value, style], $merges = ['A1:B1', ...], $lastCol = number of the last column (1-based).
 *  styles: 0 normal, 1 title, 2 italic, 3 header (bold, centre, border), 4 text bordered, 5 integer bordered, 6 money bordered, 7 money bold bordered, 8 label bold right bordered, 9 label right bordered, 10 integer bold bordered */
function matrix_xlsx_out(array $rows, array $merges, int $lastCol, string $filename): void {
    if (!class_exists('ZipArchive')) { http_response_code(500); exit(t('exp.err_zip')); }
    $x = fn($v) => htmlspecialchars(preg_replace('/[^\P{C}\n]/u', '', (string)$v), ENT_XML1 | ENT_QUOTES, 'UTF-8'); $col = 'matrix_xlsx_col';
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
    $cols = '<col min="1" max="1" width="44" customWidth="1"/><col min="2" max="' . $lastCol . '" width="14" customWidth="1"/>';
    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0" showGridLines="0"/></sheetViews><cols>' . $cols . '</cols><sheetData>' . $data . '</sheetData>' . $mg . '</worksheet>';
    $bd = '<border><left style="thin"/><right style="thin"/><top style="thin"/><bottom style="thin"/><diagonal/></border>';
    $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts>'
        . '<fonts count="4"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="14"/><name val="Calibri"/></font><font><i/><sz val="10"/><color rgb="FF555555"/><name val="Calibri"/></font></fonts>'
        . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFEEF3F6"/><bgColor indexed="64"/></patternFill></fill></fills>'
        . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border>' . $bd . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="11"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1"/>'
        . '<xf numFmtId="1" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'
        . '<xf numFmtId="164" fontId="1" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1"/>'
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right"/></xf>'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="right"/></xf><xf numFmtId="1" fontId="1" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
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
