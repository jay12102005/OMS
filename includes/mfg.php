<?php
/** Manufacture orders (Food and Book section, each with its own data). Godown Admin (role stock) requests items: the qty is the MAIN item of the recipe (recipe 10 kg besan, order 20 = double of every recipe item).
 *  Manufacturer (role maker) changes the qty, accepts or rejects; he can also order BOM items himself (separate order). Every accepted order keeps its raw items in mfg_needs (a later recipe change does not touch it).
 *  Raw Material Godown Admin (role mgodown) sees the sum of all orders that are not dispatched yet; Dispatch closes them and a new sum starts. Needs upgrade.sql section 88. */
require_once __DIR__ . '/bom.php';
function mfg_ready(): bool {
    static $r = null;
    if ($r === null) {
        try {
            $r = bom_ready() && schema_has("SHOW COLUMNS FROM recipes LIKE 'est_qty'") && schema_has("SHOW TABLES LIKE 'mfg_orders'") && schema_has("SHOW TABLES LIKE 'mfg_order_items'") && schema_has("SHOW TABLES LIKE 'mfg_needs'") && schema_has("SHOW TABLES LIKE 'mfg_dispatches'")
                && schema_has("SHOW COLUMNS FROM users WHERE Field = 'role' AND Type LIKE '%mgodown%'");
        } catch (Throwable $e) { $r = false; }
    }
    return $r;
}
/** upgrade.sql section 90: raw material stock + reminder quantity, changed dispatch quantities, reject by the Raw Material Godown Admin */
function mfg_stock_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = mfg_ready() && schema_has("SHOW COLUMNS FROM bom_items LIKE 'remind_qty'") && schema_has("SHOW COLUMNS FROM mfg_orders LIKE 'reject_by'") && schema_has("SHOW TABLES LIKE 'mfg_dispatch_items'") && schema_has("SHOW TABLES LIKE 'mfg_stock_log'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** Settings > Other setting: the "Manufacture order" page of the Godown Admin */
function mfg_on(): bool { return mfg_ready() && setting_get('mfg_on', '0') === '1'; }
/** the items the Godown Admin can order: every active item of every category except BOM */
function mfg_order_items(PDO $pdo): array {
    $q = $pdo->prepare('SELECT id, name, category' . (barcode_ready() ? ', barcode' : ', NULL AS barcode') . ' FROM items WHERE event_id = ? AND stock_only = 0 AND is_active = 1 ORDER BY ' . code_order_sql('')); $q->execute([ev()]);
    $out = []; foreach ($q->fetchAll() as $r) if (cat_valid((string)$r['category'])) $out[(int)$r['id']] = $r; return $out;
}
/** items.id of every item that has a recipe (also one that cannot be used now): they belong to Manufacture order, all others to Direct packaging */
function mfg_recipe_items(PDO $pdo): array { $q = $pdo->prepare('SELECT item_id, 1 FROM recipes WHERE event_id = ?'); $q->execute([ev()]); return $q->fetchAll(PDO::FETCH_KEY_PAIR); }
function mfg_q($n): string { return bom_num($n, 3); }
/** items.id => recipe with every recipe inside it opened (bom_flat): 'main' qty, 'unit', 'main_name', 'est', 'lines' */
function mfg_recipes(PDO $pdo): array {
    $all = bom_recipes($pdo); $out = [];
    foreach ($all as $id => $r) if ($f = bom_flat($all, $id)) $out[(int)$r['item_id']] = $f;
    return $out;
}
/** the item rows of its sheet [name, qty, unit, bom id]: as typed (one item can be there twice); a recipe made with other recipes = one row per item */
function mfg_sheet_rows(array $rec): array { return $rec['multi'] ? array_map(fn($l) => [$l['name'], $l['qty'], $l['unit'], $l['id']], $rec['lines']) : $rec['rows']; }
/** upgrade.sql section 92: the estimated production is kept in the order */
function mfg_est_ready(): bool { static $r = null; if ($r === null) { try { $r = mfg_ready() && schema_has("SHOW COLUMNS FROM mfg_order_items LIKE 'est_qty'"); } catch (Throwable $e) { $r = false; } } return $r; }
/** one raw item row of a sheet: as soon as the item is finished it shows what was really sent, with the ordered quantity crossed out when it was another one. The internal godown counts too: what it gave belongs to the order, extra that went into it does not */
function mfg_need_row(array $n, bool $done): array {
    $fin = isset($n['sent_qty']) && ($done || !empty($n['is_closed'])); return [$n['name'], $fin ? (float)$n['sent_qty'] + (float)($n['int_qty'] ?? 0) : (float)$n['qty'], $n['unit'], 'was' => $fin ? (float)$n['qty'] : null];
}
/** upgrade.sql section 103: mfg_order_items.note (what the Godown Admin typed for this item) and want_packets (Direct packaging: the count he typed = the loose quantity in the unit of the line, kg or pieces; null = not typed) */
function mfg_note_ready(): bool { static $r = null; if ($r === null) { try { $r = mfg_ready() && schema_has("SHOW COLUMNS FROM mfg_order_items LIKE 'want_packets'") && schema_has("SHOW COLUMNS FROM mfg_order_items LIKE 'note'"); } catch (Throwable $e) { $r = false; } } return $r; }
/** upgrade.sql section 105: mfg_order_items.out_qty = packets (pieces) of this item the Godown Admin took out of the godown stock to pack them again, out_weight = grams of one packet at that moment (Book: null) */
function mfg_out_ready(): bool { static $r = null; if ($r === null) { try { $r = mfg_note_ready() && mfg_pack_item_ready() && schema_has("SHOW COLUMNS FROM mfg_order_items LIKE 'out_qty'") && schema_has("SHOW COLUMNS FROM mfg_order_items LIKE 'out_weight'"); } catch (Throwable $e) { $r = false; } } return $r; }
/** the loose quantity a direct order starts with, in the unit of the line: pieces x weight in kg (Book: the pieces); 0 = nothing typed. want_packets = an order from before section 105 */
function mfg_out_loose(array $l): float { $n = (int)($l['out_qty'] ?? 0); return $n > 0 ? ($l['unit'] === 'kg' ? max(0.001, round($n * (float)$l['out_weight'] / 1000, 3)) : (float)$n) : (float)($l['want_packets'] ?? 0); }
/** a direct order was cancelled or rejected: its packets go back into the godown stock. Call it ONCE, in the transaction that changed the status. Gives back how many. */
function mfg_out_back(PDO $pdo, int $order): int {
    if (!mfg_out_ready()) return 0;
    $q = $pdo->prepare('SELECT item_id, out_qty FROM mfg_order_items WHERE order_id = ? AND out_qty > 0 AND item_id IS NOT NULL'); $q->execute([$order]); $up = $pdo->prepare('UPDATE items SET warehouse_stock = warehouse_stock + ? WHERE id = ? AND event_id = ?'); $n = 0;
    foreach ($q->fetchAll() as $l) { $up->execute([(int)$l['out_qty'], (int)$l['item_id'], ev()]); if ($up->rowCount()) { $n += (int)$l['out_qty']; wh_log($pdo, (int)$l['item_id'], -(int)$l['out_qty'], 'out'); } }
    return $n;
}
/** a posted note: one line, at most 300 letters; null = empty */
function mfg_note_clean($v): ?string { $v = is_string($v) ? trim((string)preg_replace('/[\s\p{Cc}]+/u', ' ', mb_scrub($v, 'UTF-8'))) : ''; return $v === '' ? null : mb_substr($v, 0, 300); }
/** count and note of an order line, as shown to everybody who sees the order; '' = none */
function mfg_note_html(array $l): string {
    $c = (float)($l['want_packets'] ?? 0); $n = trim((string)($l['note'] ?? '')); $x = (int)($l['out_qty'] ?? 0); if ($c <= 0 && !$x && $n === '') return '';
    return '<div class="mf-nt">' . ($x ? '<span class="badge b-blue">' . e(t('dpk.qty')) . ': <b>' . number_format($x) . ($l['unit'] === 'kg' ? ' × ' . e(weight_fmt($l['out_weight'])) . ' = ' . e(weight_fmt($x * (float)$l['out_weight'])) : '') . '</b></span> ' : '') . ($c > 0 ? '<span class="badge b-blue">' . e(t('dpk.count')) . ': <b>' . e(mfg_q($c) . ' ' . bom_unit($l['unit'])) . '</b></span> ' : '') . ($n !== '' ? '<span class="mf-ntx">📝 <b>' . e(t('mfg.note')) . ':</b> ' . e($n) . '</span>' : '') . '</div>';
}
/** the sheet of ONE item of a manufacture order; gives back its Total in the unit of the item (no raw items = the ordered quantity) */
function mfg_line_sheet(array $o, array $l): float {
    static $rec = null; if ($rec === null) $rec = mfg_recipes(db());
    $q = (float)$l['qty']; $est = isset($l['est_qty']) ? (float)$l['est_qty'] : null; $rows = $sum = []; $old = true; $r = $rec[(int)$l['item_id']] ?? null;
    foreach ($o['needs'][(int)$l['id']] ?? [] as $n) { $rows[] = mfg_need_row($n, $o['dispatch_id'] !== null); $old = $old && !isset($n['sent_qty']); $sum[(int)$n['bom_item_id']] = ($sum[(int)$n['bom_item_id']] ?? 0) + (float)$n['qty']; }
    if ($rows && $old && $r && $est === null && $q > 0) {   // an order from before section 92: its details come from the recipe, but only while the recipe still gives exactly the saved quantities
        $f = $q / $r['main']; $same = count($sum) === count($r['lines']); foreach ($r['lines'] as $x) if (abs(($sum[$x['id']] ?? -1) - $x['qty'] * $f) > 0.001) $same = false;
        if ($same) { $rows = array_map(fn($w) => [$w[0], $w[1] * $f, $w[2]], mfg_sheet_rows($r)); $est = $r['est'] === null ? null : $r['est'] * $f; }
    }
    bom_sheet($l['item_name'], $o['kind'] === 'direct' && $q <= 0 ? null : $q, $l['unit'], $rows, $est, '', abs((float)$l['req_qty'] - $q) > 0.0001 ? (float)$l['req_qty'] : null, null, $o['kind'] === 'direct' ? 'dpk.loose' : 'rcp.production');
    echo mfg_note_html($l);
    $sum = 0.0; foreach ($rows as $w) if ($w[2] === $l['unit']) $sum += $w[1];
    return $sum > 0 ? round($sum, 4) : $q;
}
/** one order as sheets: a manufacture order has one sheet per item, a separate order is one sheet with its raw items */
function mfg_sheets(array $o): void {
    echo '<div class="rcp-sheets">';
    if ($o['kind'] === 'separate') bom_sheet(t('mfg.separate'), null, 'kg', array_merge(...array_map(fn($l) => !empty($o['needs'][(int)$l['id']]) ? array_map(fn($n) => mfg_need_row($n, $o['dispatch_id'] !== null), $o['needs'][(int)$l['id']]) : [[$l['item_name'], (float)$l['qty'], $l['unit']]], $o['lines'])), null);
    else foreach ($o['lines'] as $l) { echo '<div>'; mfg_line_sheet($o, $l); echo '</div>'; }
    echo '</div>';
}
/** posted quantities id => number: empty and 0 are left out; null = something that is not a number */
function mfg_post_qty($in, bool $keepZero = false): ?array {
    $out = [];
    foreach ((array)$in as $id => $v) {
        $v = is_string($v) ? trim($v) : 'x'; if ($v === '') continue;
        if (!is_numeric($v) || $v < 0 || $v > 999999) return null;
        $f = round((float)$v, 3); if ($f > 0 || $keepZero) $out[(int)$id] = $f;
    }
    return $out;
}
/** one-time key of a form: a double click or a refresh does not send the same order twice */
function mfg_nonce(): string { $n = bin2hex(random_bytes(8)); $_SESSION['mfg_nonce'] = array_slice(array_merge($_SESSION['mfg_nonce'] ?? [], [$n]), -20); return $n; }
function mfg_nonce_ok(): bool { $n = (string)($_POST['nonce'] ?? ''); $a = $_SESSION['mfg_nonce'] ?? []; $ok = in_array($n, $a, true); $_SESSION['mfg_nonce'] = array_values(array_diff($a, [$n])); return $ok; }
/** Manufacturers of the event: id => name */
function mfg_makers(PDO $pdo): array { $q = $pdo->prepare("SELECT id, name FROM users WHERE event_id = ? AND role = 'maker' ORDER BY name, id"); $q->execute([ev()]); return $q->fetchAll(PDO::FETCH_KEY_PAIR); }
/** the Manufacturers a Raw Material Godown Admin is connected with (Users page); empty = all of them */
function mfg_links(int $uid): array { $v = array_filter(array_map('intval', explode(',', (string)setting_get('mgd_makers_' . $uid, '')))); return $v ? array_values(array_intersect($v, array_map('intval', array_keys(mfg_makers(db()))))) : []; }
function mfg_set_links(int $uid, $ids): void { setting_set('mgd_makers_' . $uid, implode(',', array_intersect(array_map('intval', array_keys(mfg_makers(db()))), array_map('intval', (array)$ids)))); }
/** SQL condition: only the orders accepted / placed by his Manufacturers */
function mfg_link_sql(int $uid): string { $l = mfg_links($uid); return $l ? ' AND o.decided_by IN (' . implode(',', $l) . ')' : ''; }
/** names of his Manufacturers */
function mfg_link_names(int $uid): string { $m = mfg_makers(db()); $l = mfg_links($uid); return $l ? implode(', ', array_map(fn($i) => $m[$i], $l)) : t('mfg.all_makers'); }
/** orders waiting: 'maker' = to accept, 'mgodown' = accepted and not dispatched */
function mfg_count(string $role, int $uid = 0): int {
    $q = db()->prepare('SELECT COUNT(*) FROM mfg_orders o WHERE event_id = ? AND ' . ($role === 'maker' ? "status = 'pending'" : "status = 'accepted' AND dispatch_id IS NULL" . mfg_link_sql($uid))); $q->execute([ev()]);
    return (int)$q->fetchColumn();
}
/** order rows + their lines (+ raw items) */
function mfg_orders(PDO $pdo, string $where, array $par, string $order = 'o.id DESC', int $limit = 50): array {
    $sr = mfg_stock_ready();
    $q = $pdo->prepare('SELECT o.*, u.name AS by_name, d.name AS dec_name, g.created_at AS sent_at, ' . ($sr ? 'x.name' : 'NULL') . ' AS rej_name FROM mfg_orders o LEFT JOIN users u ON u.id = o.created_by LEFT JOIN users d ON d.id = o.decided_by LEFT JOIN mfg_dispatches g ON g.id = o.dispatch_id' . ($sr ? ' LEFT JOIN users x ON x.id = o.reject_by' : '') . ' WHERE o.event_id = ? AND ' . $where . ' ORDER BY ' . $order . ' LIMIT ' . $limit);
    $q->execute(array_merge([ev()], $par)); $out = [];
    foreach ($q->fetchAll() as $r) $out[(int)$r['id']] = $r + ['lines' => [], 'needs' => [], 'chg' => [], 'rest' => []];
    if ($out) {
        $in = implode(',', array_keys($out));
        foreach (by_code(by_code($pdo->query("SELECT * FROM mfg_order_items WHERE order_id IN ($in) ORDER BY id")->fetchAll(), 'bom_item_id', '', 'bom_items')) as $r) $out[(int)$r['order_id']]['lines'][] = $r;
        foreach ($pdo->query("SELECT * FROM mfg_needs WHERE order_id IN ($in) ORDER BY id")->fetchAll() as $r) $out[(int)$r['order_id']]['needs'][(int)$r['line_id']][] = $r;
        $dd = array_filter(array_map('intval', array_column($out, 'dispatch_id')));
        if ($sr && $dd) { $chg = []; foreach (by_code($pdo->query('SELECT * FROM mfg_dispatch_items WHERE dispatch_id IN (' . implode(',', $dd) . ') ORDER BY name')->fetchAll(), 'bom_item_id', '', 'bom_items') as $r) if (mfg_q($r['need_qty']) !== mfg_q($r['qty'])) $chg[(int)$r['dispatch_id']][] = $r; foreach ($out as &$o) if (!mfg_need_sums($o)) $o['chg'] = $chg[(int)$o['dispatch_id']] ?? []; unset($o); }   // what was sent with another quantity than ordered
        if (mfg_part_ready()) foreach ($out as &$o) if ($o['dispatch_id'] === null) foreach (mfg_need_sums($o) as $s) if ($s['open'] > 0.0004) $o['rest'][] = $s;   // still to come; what was sent with another quantity stands in the sheet itself (mfg_need_row)
        unset($o);
    }
    return $out;
}
/** ordered, accepted and still open quantity of every raw item of ONE order; empty = nothing accepted yet (or an order from before section 93) */
function mfg_need_sums(array $o): array {
    $sum = []; $any = false;
    foreach ($o['needs'] as $ns) foreach ($ns as $n) {
        $k = $n['bom_item_id'] . '-' . $n['unit']; $got = (float)($n['sent_qty'] ?? 0); $shut = !empty($n['is_closed']); $any = $any || $got > 0 || (isset($n['sent_qty']) && ($shut || $o['dispatch_id'] !== null));
        $sum[$k] = $sum[$k] ?? ['name' => $n['name'], 'unit' => $n['unit'], 'qty' => 0.0, 'sent' => 0.0, 'open' => 0.0]; $sum[$k]['qty'] += (float)$n['qty']; $sum[$k]['sent'] += $got; if (!$shut) $sum[$k]['open'] += max(0, (float)$n['qty'] - $got);
    }
    return $any ? array_values($sum) : [];
}
/** order ids => sum of every raw item: [['name','unit','o' (from orders),'s' (separate),'q' (both)], ...] */
function mfg_combined(PDO $pdo, array $orderIds, bool $open = false): array {   // $open: only what still has to be sent, 'ids' = its orders
    if (!$orderIds) return [];
    $got = mfg_part_ready() ? 'SUM(LEAST(COALESCE(n.sent_qty, 0), n.qty))' : '0'; $left = mfg_part_ready() ? 'SUM(GREATEST(n.qty - COALESCE(n.sent_qty, 0), 0))' : 'SUM(n.qty)';   // got = already accepted, left = still to send
    return by_code($pdo->query("SELECT n.bom_item_id, $got AS got, $left AS `left`, GROUP_CONCAT(DISTINCT o.id ORDER BY o.id) AS ids, MAX(n.name) AS name, n.unit, SUM(CASE WHEN o.kind = 'order' THEN n.qty ELSE 0 END) AS o, SUM(CASE WHEN o.kind = 'separate' THEN n.qty ELSE 0 END) AS s, SUM(n.qty) AS q
        FROM mfg_needs n JOIN mfg_orders o ON o.id = n.order_id WHERE o.id IN (" . implode(',', array_map('intval', $orderIds)) . ')' . ($open && mfg_part_ready() ? ' AND ' . MFG_OPEN_NEED : '') . ' GROUP BY n.bom_item_id, n.unit ORDER BY name')->fetchAll(), 'bom_item_id', '', 'bom_items');
}
function mfg_status(array $o): string {
    [$c, $k] = $o['status'] === 'pending' ? ['b-amber', 'mfg.st_pending'] : ($o['status'] === 'rejected' ? ['b-red', !empty($o['reject_by']) ? 'mfg.st_rejected_gd' : 'mfg.st_rejected'] : (!empty($o['packing_at']) ? ['b-blue', 'pack.st'] : ($o['dispatch_id'] !== null ? ['b-green', 'mfg.st_sent'] : (!empty($o['rest']) ? ['b-amber', 'mfg.st_part'] : ['b-blue', 'mfg.st_accepted']))));
    return '<span class="badge ' . $c . '">' . e(t($k)) . '</span>';
}
/** the event has no main numbering: the order number is its id */
function mfg_no(array $o): string { return '#' . (int)$o['id'] . ($o['kind'] === 'separate' ? ' · ' . t('mfg.separate') : ''); }
/** finished / earlier orders as cards (Godown Admin and Manufacturer) */
function mfg_history(array $orders, bool $pack = false): void {   // $pack: with the button Proceed to packing (Manufacturer)
    if (!$orders) { echo '<p class="empty">' . e(t('mfg.none')) . '</p>'; return; }
    foreach ($orders as $o) { ?>
<div class="mf-card"><div class="mf-head"><b><?= e(mfg_no($o)) ?></b> <?= mfg_status($o) ?> <span class="muted small"><?= e($o['by_name'] ?? '—') ?> · <?= e(fmt_dt(strtotime($o['created_at']))) ?><?php if ($o['decided_at'] !== null && $o['kind'] === 'order'): ?> → <?= e($o['dec_name'] ?? '—') ?> · <?= e(fmt_dt(strtotime($o['decided_at']))) ?><?php endif; ?><?php if ($o['sent_at'] !== null): ?> · <?= e(t('mfg.st_sent')) ?>: <?= e(fmt_dt(strtotime($o['sent_at']))) ?><?php endif; ?><?php if (!empty($o['reject_by'])): ?> · <?= e($o['rej_name'] ?? '—') ?> · <?= e(fmt_dt(strtotime($o['reject_at']))) ?><?php endif; ?></span></div>
  <?php mfg_sheets($o); ?>

  <?php if ($o['rest']): ?><p class="mf-chg small"><b><?= e(t('mfg.rest')) ?>:</b> <?php foreach ($o['rest'] as $c): ?><span class="rcp-chip mf-rest"><?= e($c['name']) ?> <b><?= e(mfg_q($c['open'])) ?></b> <?= e(bom_unit($c['unit'])) ?> <span class="muted">(<?= e(t('mfg.got_of', ['a' => mfg_q($c['sent']), 'b' => mfg_q($c['qty'])])) ?>)</span></span> <?php endforeach; ?></p><?php endif; ?>
  <?php foreach (['mfg.int_got' => 1, 'mfg.int_extra' => -1] as $ik => $sg): $il = []; foreach ($o['needs'] as $ns) foreach ($ns as $n) if ((float)($n['int_qty'] ?? 0) * $sg > 0.0004) { $ix = $n['bom_item_id'] . '-' . $n['unit']; $il[$ix] = [$n['name'], ($il[$ix][1] ?? 0) + (float)$n['int_qty'] * $sg, $n['unit']]; } if ($il): ?><p class="mf-chg small"><b><?= e(t($ik)) ?>:</b> <?php foreach ($il as $c): ?><span class="rcp-chip"><?= e($c[0]) ?> <b><?= e(mfg_q($c[1])) ?></b> <?= e(bom_unit($c[2])) ?></span> <?php endforeach; ?></p><?php endif; endforeach; ?>
  <?php if ($o['chg']): ?><p class="mf-chg small"><?= e(t('mfg.sent_other')) ?>: <?php foreach ($o['chg'] as $c): ?><span class="rcp-chip"><?= e($c['name']) ?> <s class="muted"><?= e(mfg_q($c['need_qty'])) ?></s> <b><?= e(mfg_q($c['qty'])) ?></b> <?= e(bom_unit($c['unit'])) ?></span> <?php endforeach; ?></p><?php endif; ?>
  <?php if ($pack && $o['status'] === 'accepted' && empty($o['packing_at'])): if ($o['dispatch_id'] === null): ?><p class="muted small mf-chg"><?= e(t('pack.wait_raw')) ?></p><?php else: ?><form method="post" class="field-actions mf-chg"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$o['id'] ?>"><button class="btn btn-primary" name="do" value="pack" onclick="return confirm(<?= e(json_encode(t('pack.confirm', ['id' => (int)$o['id']]), JSON_UNESCAPED_UNICODE)) ?>)"><?= e(t('pack.proceed')) ?></button></form><?php endif; endif; ?></div>
<?php }
}

/* ---------- raw material stock (Raw Material Godown Admin) ---------- */
/** upgrade.sql sections 93 + 94: Partial / Full accept of every raw item - mfg_needs.sent_qty (null = nothing accepted yet, or an order from before), mfg_needs.is_closed (Full accept with less: the rest is not sent any more), mfg_dispatch_orders (one order can be in several dispatches) */
function mfg_part_ready(): bool { static $r = null; if ($r === null) { try { $r = mfg_stock_ready() && schema_has("SHOW COLUMNS FROM mfg_needs LIKE 'sent_qty'") && schema_has("SHOW COLUMNS FROM mfg_dispatches LIKE 'is_partial'") && schema_has("SHOW TABLES LIKE 'mfg_dispatch_orders'") && schema_has("SHOW COLUMNS FROM mfg_needs LIKE 'is_closed'"); } catch (Throwable $e) { $r = false; } } return $r; }
/** upgrade.sql section 95: internal godown of every Manufacturer. What the Raw Material Godown Admin sends more than needed goes in; what is missing after a Full accept is taken out. mfg_needs.int_qty: + = taken from it for this order, - = extra put into it */
function mfg_int_ready(): bool { static $r = null; if ($r === null) { try { $r = mfg_part_ready() && schema_has("SHOW COLUMNS FROM mfg_needs LIKE 'int_qty'") && schema_has("SHOW TABLES LIKE 'mfg_internal'") && schema_has("SHOW TABLES LIKE 'mfg_internal_log'"); } catch (Throwable $e) { $r = false; } } return $r; }
/** moves $q (+ in, - out) for one order line; out = at most the stock. Returns what was really moved. Call it inside a transaction. */
function mfg_int_move(PDO $pdo, int $maker, int $bom, float $q, int $need, int $order, int $dispatch): float {
    if ($q < 0) {
        $s = $pdo->prepare('SELECT stock FROM mfg_internal WHERE maker_id = ? AND bom_item_id = ? FOR UPDATE'); $s->execute([$maker, $bom]); $q = -min(-$q, max(0, (float)$s->fetchColumn())); $q = round($q, 4); if ($q > -0.0004) return 0.0;
        $pdo->prepare('UPDATE mfg_internal SET stock = stock + ? WHERE maker_id = ? AND bom_item_id = ?')->execute([$q, $maker, $bom]);
    } else { $q = round($q, 4); $pdo->prepare('INSERT INTO mfg_internal (event_id, maker_id, bom_item_id, stock) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE stock = stock + VALUES(stock)')->execute([ev(), $maker, $bom, $q]); }
    $pdo->prepare('INSERT INTO mfg_internal_log (event_id, maker_id, bom_item_id, qty, order_id, dispatch_id) VALUES (?,?,?,?,?,?)')->execute([ev(), $maker, $bom, $q, $order, $dispatch]);
    $pdo->prepare('UPDATE mfg_needs SET int_qty = int_qty - ? WHERE id = ?')->execute([$q, $need]); return $q;
}
/** bom id => stock in the internal godowns of these Manufacturers */
function mfg_int_stock(PDO $pdo, array $makers): array { return $makers && mfg_int_ready() ? array_map('floatval', $pdo->query('SELECT bom_item_id, SUM(stock) FROM mfg_internal WHERE maker_id IN (' . implode(',', array_map('intval', $makers)) . ') GROUP BY bom_item_id')->fetchAll(PDO::FETCH_KEY_PAIR)) : []; }
/** upgrade.sql section 96: role packer (Packaging Admin), mfg_orders.packing_at (the Manufacturer pressed Proceed to packing), mfg_packs = the packing of every order line: packet size (gram, ml or pieces) x packets */
function mfg_pack_ready(): bool { static $r = null; if ($r === null) { try { $r = mfg_part_ready() && schema_has("SHOW COLUMNS FROM mfg_orders LIKE 'packing_at'") && schema_has("SHOW TABLES LIKE 'mfg_packs'") && schema_has("SHOW COLUMNS FROM users WHERE Field = 'role' AND Type LIKE '%packer%'"); } catch (Throwable $e) { $r = false; } } return $r; }
/** unit of a packet size [name, how many are 1 order unit]: kg -> gram, litre -> ml, pieces stay pieces */
function mfg_pack_unit(string $u): array { return $u === 'kg' ? [t('pack.gram'), 1000] : ($u === 'ltr' ? [t('pack.ml'), 1000] : [bom_unit($u), 1]); }
/** order line id => its packing rows */
function mfg_packs(PDO $pdo, array $orderIds, bool $lock = false): array { $out = []; if ($orderIds) foreach ($pdo->query('SELECT * FROM mfg_packs WHERE order_id IN (' . implode(',', array_map('intval', $orderIds)) . ') ORDER BY id' . ($lock ? ' FOR UPDATE' : ''))->fetchAll() as $r) $out[(int)$r['line_id']][] = $r; return $out; }
/** upgrade.sql section 97: mfg_packs.item_id = the item (barcode) that was packed; its packets go into the godown stock */
function mfg_pack_item_ready(): bool { static $r = null; if ($r === null) { try { $r = mfg_pack_ready() && barcode_ready() && schema_has("SHOW COLUMNS FROM mfg_packs LIKE 'item_id'"); } catch (Throwable $e) { $r = false; } } return $r; }
/** item id => the items it can be packed as: itself first, then every active item with the same name, or with the same item number before the last "-" (SSN006-2, SSN006-4) */
function mfg_pack_items(PDO $pdo, array $ids): array {
    $q = $pdo->prepare('SELECT id, name, barcode, weight, is_active FROM items WHERE event_id = ? AND stock_only = 0 ORDER BY ' . code_order_sql('')); $q->execute([ev()]); $all = []; foreach ($q->fetchAll() as $r) $all[(int)$r['id']] = $r;
    $nm = fn($r) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string)$r['name']))); $no = fn($r) => preg_match('/^(.*\d.*)-[^-]+$/u', trim((string)$r['barcode']), $m) ? mb_strtolower(trim($m[1])) : ''; $out = [];
    foreach (array_unique(array_map('intval', $ids)) as $id) { if (!isset($all[$id])) { $out[$id] = []; continue; } $me = $all[$id]; $l = [$id => $me]; foreach ($all as $k => $r) if ($r['is_active'] && trim((string)$r['barcode']) !== '' && ($nm($r) === $nm($me) || ($no($me) !== '' && $no($r) === $no($me)))) $l[$k] = $l[$k] ?? $r; $out[$id] = $l; }
    return $out;
}
/** the Super Admin changes the weight of an item: saved packing rows that used the old weight show the new one (grams typed by hand stay). Packets and godown stock are not touched. Call it before the item itself is updated. */
function mfg_pack_weight(PDO $pdo, int $item, float $new): void {
    if (!mfg_pack_item_ready()) return;
    $q = $pdo->prepare('SELECT weight FROM items WHERE id = ? AND event_id = ? AND stock_only = 0 FOR UPDATE'); $q->execute([$item, ev()]); $old = (float)$q->fetchColumn(); $new = round($new, 2);
    if ($old > 0 && $new > 0 && abs($old - $new) > 0.001) $pdo->prepare("UPDATE mfg_packs p JOIN mfg_order_items l ON l.id = p.line_id AND l.unit = 'kg' SET p.size = ? WHERE p.item_id = ? AND ABS(p.size - ?) < 0.001")->execute([$new, $item, $old]);
}
/** upgrade.sql section 98: mfg_packs.adj = how much of the packets came from stock updates of the Super Admin (packets = packed by the Packaging Admin + adj) */
function mfg_pack_adj_ready(): bool { static $r = null; if ($r === null) { try { $r = mfg_pack_item_ready() && schema_has("SHOW COLUMNS FROM mfg_packs LIKE 'adj'"); } catch (Throwable $e) { $r = false; } } return $r; }
/** the Super Admin changed the godown stock of an item by $d packets (Items page): the newest packing of this item shows it. The stock itself is changed by the caller, never here. Less stock: the newest row first, then the older ones, never below 0. */
function mfg_pack_stock(PDO $pdo, int $item, int $d): void {
    if ($d === 0 || !mfg_pack_adj_ready()) return;
    $q = $pdo->prepare('SELECT p.id, p.packets FROM mfg_packs p JOIN mfg_orders o ON o.id = p.order_id WHERE p.item_id = ? AND o.event_id = ? ORDER BY o.packing_at DESC, p.id DESC FOR UPDATE'); $q->execute([$item, ev()]);
    $up = $pdo->prepare('UPDATE mfg_packs SET packets = ?, adj = adj + ? WHERE id = ?');
    foreach ($q->fetchAll() as $r) { $x = max($d, -(int)$r['packets']); if ($x !== 0) $up->execute([(int)$r['packets'] + $x, $x, (int)$r['id']]); $d -= $x; if ($d === 0) break; }
}
/** SQL: orders at the Packaging Admin where nothing is packed yet */
const MFG_TO_PACK = "o.status = 'accepted' AND o.packing_at IS NOT NULL AND NOT EXISTS (SELECT 1 FROM mfg_packs p WHERE p.order_id = o.id)";
/** the same for Direct packaging: orders of the Godown Admin for items without a recipe. waiting = the Packaging Admin has not accepted it yet, packing = accepted */
const MFG_TO_PACK_D = "o.kind = 'direct' AND o.status IN ('waiting', 'packing') AND NOT EXISTS (SELECT 1 FROM mfg_packs p WHERE p.order_id = o.id)";
/** items.id => [id, status] of the Direct packaging order that is not packed yet */
function mfg_direct_open(PDO $pdo): array { $q = $pdo->prepare('SELECT l.item_id, o.id, o.status' . (mfg_note_ready() ? ', l.want_packets, l.note' : '') . (mfg_out_ready() ? ', l.out_qty, l.out_weight, l.unit' : '') . ' FROM mfg_orders o JOIN mfg_order_items l ON l.order_id = o.id WHERE o.event_id = ? AND ' . MFG_TO_PACK_D); $q->execute([ev()]); return $q->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC); }
function mfg_pack_count(bool $direct = false): int { $q = db()->prepare('SELECT COUNT(*) FROM mfg_orders o WHERE o.event_id = ? AND ' . ($direct ? MFG_TO_PACK_D : MFG_TO_PACK)); $q->execute([ev()]); return (int)$q->fetchColumn(); }
/** SQL: a raw item line (n) that still has something to send */
const MFG_OPEN_NEED = 'n.is_closed = 0 AND n.qty - COALESCE(n.sent_qty, 0) > 0.0004';
/** upgrade.sql section 91: purchase price of every stock entry (for first in first out) */
function mfg_cost_ready(): bool { static $r = null; if ($r === null) { try { $r = mfg_stock_ready() && schema_has("SHOW COLUMNS FROM mfg_stock_log LIKE 'cost_price'"); } catch (Throwable $e) { $r = false; } } return $r; }
/** cost price of 1 final unit from the BOM item (4 decimals), null = none typed */
function mfg_unit_cost(array $b): ?float { if ($b['cost_price'] === null) return null; $f = (string)($b['alt_unit'] ?? '') !== '' ? (float)$b['alt_factor'] : 1.0; return $f > 0 ? round((float)$b['cost_price'] / $f, 4) : null; }
/** price text: 2 decimals, 4 only when it is smaller than a paisa step (for example the price of 1 gram) */
function mfg_price(float $p): string { return abs($p - round($p, 2)) < 0.00005 ? money($p) : cur_home() . rtrim(number_format($p, 4), '0'); }
/** BOM items with their stock and reminder quantity; $low = only those whose stock is equal to or below the reminder (Arrival purchase) */
function mfg_stock_rows(PDO $pdo, bool $low = false): array {
    $q = $pdo->prepare('SELECT * FROM bom_items WHERE event_id = ?' . ($low ? ' AND is_active = 1 AND remind_qty IS NOT NULL AND stock <= remind_qty' : ' AND (is_active = 1 OR stock <> 0)') . ' ORDER BY ' . code_order_sql('')); $q->execute([ev()]);
    $out = []; foreach ($q->fetchAll() as $r) $out[(int)$r['id']] = $r; return $out;
}
function mfg_low_count(): int { $q = db()->prepare('SELECT COUNT(*) FROM bom_items WHERE event_id = ? AND is_active = 1 AND remind_qty IS NOT NULL AND stock <= remind_qty'); $q->execute([ev()]); return (int)$q->fetchColumn(); }
/** saves the form of the stock page / Arrival purchase page: add[id] = stock that came in (-5 corrects a mistake), remind[id] = reminder quantity (empty = no reminder) */
function mfg_stock_post(PDO $pdo, array $me, string $self): void {
    csrf_verify(); $fresh = mfg_nonce_ok(); $rows = mfg_stock_rows($pdo); $add = $rem = []; $bad = false; $cr = mfg_cost_ready(); $cost = [];
    foreach (['add', 'remind'] as $k) foreach ((array)($_POST[$k] ?? []) as $id => $v) {
        $id = (int)$id; $v = is_string($v) ? trim($v) : 'x'; if (!isset($rows[$id])) continue;
        if ($v !== '' && (!is_numeric($v) || abs((float)$v) > 999999 || ($k === 'remind' && $v < 0))) { $bad = true; continue; }
        if ($k === 'add') { if ($v !== '' && round((float)$v, 3) != 0) $add[$id] = round((float)$v, 3); }
        else { $n = $v === '' ? null : round((float)$v, 3); $o = $rows[$id]['remind_qty']; if (($n === null) !== ($o === null) || ($n !== null && abs($n - (float)$o) > 0.0004)) $rem[$id] = $n; }
    }
    if ($cr) foreach ($add as $id => $q) if ($q > 0) {   // the purchase price of 1 final unit; empty = the cost price of the BOM item
        $c = $_POST['cost'][$id] ?? ''; $c = is_string($c) ? trim($c) : 'x';
        if ($c !== '' && (!is_numeric($c) || $c < 0 || $c > 9999999)) $bad = true; else $cost[$id] = $c === '' ? mfg_unit_cost($rows[$id]) : round((float)$c, 4);
    }
    if (!$fresh) flash(t('mfg.err_dup_stock'), 'error');
    elseif ($bad) flash(t('mfg.err_qty'), 'error');
    elseif (!$add && !$rem) flash(t('rms.err_empty'), 'error');
    else {
        ksort($add); $pdo->beginTransaction();
        try {
            $up = $pdo->prepare('UPDATE bom_items SET stock = stock + ? WHERE id = ? AND event_id = ? AND stock + ? >= 0'); $lg = $pdo->prepare('INSERT INTO mfg_stock_log (event_id, bom_item_id, qty, user_id' . ($cr ? ', cost_price' : '') . ') VALUES (?,?,?,?' . ($cr ? ',?' : '') . ')');
            foreach ($add as $id => $v) { $up->execute([$v, $id, ev(), $v]); if ($up->rowCount() !== 1) throw new RuntimeException(t('rms.err_minus', ['name' => $rows[$id]['name']])); $lg->execute(array_merge([ev(), $id, $v, (int)$me['id']], $cr ? [$cost[$id] ?? null] : [])); }
            $ur = $pdo->prepare('UPDATE bom_items SET remind_qty = ? WHERE id = ? AND event_id = ?'); foreach ($rem as $id => $v) $ur->execute([$v, $id, ev()]);
            $pdo->commit(); flash(t('rms.saved', ['a' => count($add), 'r' => count($rem)]));
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); $own = $e instanceof RuntimeException && !($e instanceof PDOException); if (!$own) error_log('[OMS raw stock] ' . $e->getMessage()); flash($own ? $e->getMessage() : t('api.server'), 'error'); }
    }
    redirect($self);
}
/** the table of both pages (one form); $need = bom id => quantity waiting in the combined order */
function mfg_stock_form(array $rows, array $need, bool $remind): void { $cr = mfg_cost_ready(); ?>
<div class="form-row mf-filter"><label class="field grow"><span><?= e(t('mfg.search')) ?></span><input type="search" id="mfS" placeholder="<?= e(t('rcp.search_ph')) ?>" autocomplete="off"></label></div>
<form method="post" id="mfForm"><?= csrf_field() ?><input type="hidden" name="nonce" value="<?= e(mfg_nonce()) ?>">
<table class="rtable" id="mfT"><thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('rms.stock')) ?></th><th class="num"><?= e(t('rms.waiting')) ?></th><th class="num"><?= e(t('rms.remind')) ?></th><th class="num"><?= e(t($remind ? 'rms.add' : 'rms.arrived')) ?></th><?php if ($cr): ?><th class="num"><?= e(t('msr.price')) ?></th><?php endif; ?></tr></thead><tbody>
<?php foreach ($rows as $id => $r): $u = bom_unit(bom_final_unit($r)); $low = $r['remind_qty'] !== null && (float)$r['stock'] <= (float)$r['remind_qty']; $nd = (float)($need[$id] ?? 0); ?>
  <tr data-c="" data-n="<?= e($r['name']) ?>" data-b="<?= e($r['barcode']) ?>"><td data-label="<?= e(t('th.item')) ?>"><span><span class="badge b-blue mono"><?= e($r['barcode']) ?></span> <b><?= e($r['name']) ?></b></span></td>
    <td data-label="<?= e(t('rms.stock')) ?>" class="num"><span><b class="<?= $low ? 'mf-low' : '' ?>"><?= e(mfg_q($r['stock'])) ?></b> <?= e($u) ?><?php if ($low && $remind): ?> <span class="badge b-red"><?= e(t('rms.low')) ?></span><?php endif; ?></span></td>
    <td data-label="<?= e(t('rms.waiting')) ?>" class="num"><?= $nd > 0 ? '<span class="' . ($nd > (float)$r['stock'] + 0.0006 ? 'mf-low' : '') . '">' . e(mfg_q($nd) . ' ' . $u) . '</span>' : '<span class="muted">—</span>' ?></td>
    <td data-label="<?= e(t('rms.remind')) ?>" class="num"><?php if ($remind): ?><span class="mf-in"><input type="number" name="remind[<?= $id ?>]" data-nosum min="0" max="999999" step="0.001" inputmode="decimal" value="<?= $r['remind_qty'] === null ? '' : e(mfg_q($r['remind_qty'])) ?>" placeholder="—" aria-label="<?= e($r['name'] . ' - ' . t('rms.remind')) ?>"> <?= e($u) ?></span><?php else: ?><?= e(mfg_q($r['remind_qty']) . ' ' . $u) ?><?php endif; ?></td>
    <td data-label="<?= e(t($remind ? 'rms.add' : 'rms.arrived')) ?>" class="num"><span class="mf-in"><input type="number" name="add[<?= $id ?>]" min="-999999" max="999999" step="0.001" inputmode="<?= $remind ? 'text' : 'decimal' ?>" placeholder="0" aria-label="<?= e($r['name'] . ' - ' . t($remind ? 'rms.add' : 'rms.arrived')) ?>"> <?= e($u) ?></span></td>
    <?php if ($cr): $uc = mfg_unit_cost($r); ?><td data-label="<?= e(t('msr.price')) ?>" class="num"><span class="mf-in"><?= e(cur_home()) ?> <input type="number" name="cost[<?= $id ?>]" data-nosum min="0" max="9999999" step="0.0001" inputmode="decimal" value="<?= $uc === null ? '' : e(bom_num($uc, 4)) ?>" placeholder="—" aria-label="<?= e($r['name'] . ' - ' . t('msr.price')) ?>"> / <?= e($u) ?></span></td><?php endif; ?></tr>
<?php endforeach; ?></tbody></table>
<p class="empty" id="mfN" hidden><?= e(t('rcp.none')) ?></p>
<div class="mf-bar"><span id="mfSum" class="muted" aria-live="polite"></span><button class="btn btn-primary"><?= e(t('common.save')) ?></button></div></form>
<script>window.MF=<?= json_encode(['n' => t('mfg.picked')], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;</script>
<?php }
/** bom id => quantity in the orders that wait for his Dispatch */
function mfg_waiting(PDO $pdo, string $mine): array {
    $q = $pdo->prepare("SELECT n.bom_item_id, SUM(" . (mfg_part_ready() ? 'GREATEST(n.qty - COALESCE(n.sent_qty, 0), 0)' : 'n.qty') . ") FROM mfg_needs n JOIN mfg_orders o ON o.id = n.order_id WHERE o.event_id = ? AND o.status = 'accepted' AND o.dispatch_id IS NULL" . (mfg_part_ready() ? ' AND ' . MFG_OPEN_NEED : '') . $mine . ' GROUP BY n.bom_item_id'); $q->execute([ev()]);
    return $q->fetchAll(PDO::FETCH_KEY_PAIR);
}
