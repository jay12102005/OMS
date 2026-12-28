<?php
/** Settings > Excel operations (super/settings_excel.php): all items as a table that looks and works like Excel, one sheet per section (Food, Book).
 *  Columns = the item card without stock prediction and godown stock + the sale price of every country (a new country is a new column by itself).
 *  The page sends only the cells that were changed, each with the value it had before: when somebody else changed the same cell in the meantime nothing is overwritten without asking. */
require_once __DIR__ . '/pl_report.php';
require_once __DIR__ . '/mfg.php';

/** the sheets this person may open: [event id => name] */
function xg_events(): array {
    $b = ev_base(); $sec = sa_sections(); $out = [];
    if ($sec !== 'book') $out[$b] = t('app.name');
    if ($sec !== 'food' && ($t = book_twin_of($b)) > 0) $out[$t] = t('sec.book');
    foreach (array_keys($out) as $e) if (!xg_in($e, fn() => page_can('items'))) unset($out[$e]);
    return $out;
}
/** runs $f as if event $eid was open */
function xg_in(int $eid, callable $f) {
    $old = $GLOBALS['__ev_override'] ?? null; $GLOBALS['__ev_override'] = $eid;
    try { return $f(); } finally { if ($old === null) unset($GLOBALS['__ev_override']); else $GLOBALS['__ev_override'] = $old; }
}
/** columns of the open section: key => [title, width in px, kind]. p<id> / k<id> = price / packing charge in country <id> */
function xg_cols(): array {
    $h = cur_home(); $c = [];
    if (barcode_ready()) $c['barcode'] = [t('items.f_barcode'), 120, 'text'];
    if (is_book() && isbn_ready()) $c['isbn'] = [t('items.f_isbn'), 130, 'text'];
    $c['name'] = [t('items.f_name'), 240, 'text']; $c['category'] = [t('cat.category'), 130, 'cat'];
    if (pl_ready()) $c['cost_price'] = [t('pl.f_cost', ['cur' => $h]), 100, 'opt'];
    if (pl_ready() && pl_actual_ready()) $c['actual_price'] = [t('pl.f_actual', ['cur' => $h]), 100, 'opt'];
    if (wt_on()) $c['weight'] = [t('items.f_weight'), 85, 'num'];
    if (is_book() && disc_ready()) $c['discount_pct'] = [t('items.f_disc'), 85, 'num'];
    $c['pack_charge'] = [t('items.f_pack_charge', ['cur' => $h]), 120, 'num'];
    if (carry_ready()) $c['carry_forward'] = [t('items.f_carry'), 130, 'yn'];
    if (mp_ready()) $c['multi_price'] = [t('mp.tick'), 80, 'yn'];
    if (!ctry_ready()) $c['p0'] = [t('xg.price', ['c' => '', 'cur' => $h]), 110, 'price'];
    elseif (page_can('settings')) foreach (ctry_ensure() as $id => $x) {
        $c['p' . $id] = [t('xg.price', ['c' => $x['name'], 'cur' => $x['currency']]), 120, 'price'];
        if (!(int)$x['is_default']) $c['k' . $id] = [t('xg.pack', ['c' => $x['name'], 'cur' => $x['currency']]), 120, 'num'];
    }
    return $c;
}
function xg_text(string $s): string { return trim(preg_replace('/\s+/u', ' ', str_replace(["\u{a0}", '_x000D_'], ' ', $s)) ?? ''); }
function xg_n($v): string { return rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.'); }
/** the items of the open section as plain texts: [id => [column key => value]] in category and barcode order. Yes / No = 1 / 0, category = its key, several prices = "50; 60" */
function xg_current(array $cols, bool $lock = false): array {
    $pdo = db(); $ev = ev(); $home = 0; foreach (ctry_all() as $id => $x) if ((int)$x['is_default']) $home = $id;
    $rows = $pdo->query("SELECT * FROM items WHERE event_id = $ev AND stock_only = 0 ORDER BY " . code_order_sql('') . ($lock ? ' FOR UPDATE' : ''))->fetchAll();
    $ord = array_flip(cat_all()); $n = 0; foreach ($rows as &$r) $r['_o'] = ($ord[$r['category']] ?? 999) * 100000 + $n++; unset($r); usort($rows, fn($a, $b) => $a['_o'] <=> $b['_o']);
    $ex = []; if (ctry_ready()) foreach ($pdo->query("SELECT p.* FROM item_prices p JOIN items i ON i.id = p.item_id WHERE i.event_id = $ev")->fetchAll() as $r) $ex[(int)$r['item_id']][(int)$r['country_id']] = $r;
    $mp = mp_extra(); $out = [];
    foreach ($rows as $r) {
        $id = (int)$r['id']; $o = ['_active' => (int)$r['is_active']];
        foreach ($cols as $k => $c) {
            if (isset($r[$k]) || array_key_exists($k, $r)) $v = $r[$k]; else $v = null;
            if ($k === 'id') $o[$k] = (string)$id;
            elseif ($k === 'category') $o[$k] = (string)$v;
            elseif ($c[2] === 'text') $o[$k] = xg_text((string)$v);
            elseif ($c[2] === 'opt') $o[$k] = $v === null ? '' : xg_n($v);
            elseif ($c[2] === 'yn') $o[$k] = (int)$v ? '1' : '0';
            elseif ($c[2] === 'price') { $cid = (int)substr($k, 1); $p = $cid === $home || !$cid ? $r['price'] : ($ex[$id][$cid]['price'] ?? 0); $l = array_merge([(float)$p], empty($r['multi_price']) ? [] : ($mp[$cid === $home ? 0 : $cid][$id] ?? [])); $o[$k] = (float)$p > 0 ? implode('; ', array_map('xg_n', array_values(array_unique($l)))) : ''; }
            else { if ($k[0] === 'k') $v = $ex[$id][(int)substr($k, 1)]['pack_charge'] ?? 0; $o[$k] = (float)$v > 0 ? xg_n($v) : ''; }
        }
        $out[$id] = $o;
    }
    return $out;
}
/** one typed value -> [plain text like xg_current(), error text or ""] */
function xg_value(string $v, string $kind, array $cats): array {
    $v = xg_text($v); if ($v === '') return [$kind === 'yn' ? '0' : '', ''];
    if ($kind === 'text') return [$v, ''];
    if ($kind === 'cat') { if (isset($cats[$v])) return [$v, '']; foreach ($cats as $key => $nm) if (mb_strtolower($nm) === mb_strtolower($v)) return [(string)$key, '']; return ['', t('xg.e_cat', ['v' => $v])]; }
    if ($kind === 'yn') return $v === '1' || $v === '0' ? [$v, ''] : ['', t('xg.e_yn')];
    $num = fn(string $x): ?float => preg_match('/^\d{1,8}(\.\d+)?$/', trim($x)) ? round((float)$x, 2) : null;
    if ($kind === 'price') { $l = []; foreach (explode(';', $v) as $x) { if (trim($x) === '') continue; $f = $num($x); if ($f === null) return ['', t('xg.e_num')]; if ($f > 0 && !in_array(xg_n($f), $l, true)) $l[] = xg_n($f); } return count($l) > 31 ? ['', t('xg.e_num')] : [implode('; ', $l), '']; }
    $f = $num($v); if ($f === null) return ['', t('xg.e_num')];
    return [$kind === 'opt' || $f > 0 ? xg_n($f) : '', ''];
}
/** what the page needs to draw one sheet; sig = fingerprint, the page asks again and gets nothing when it is the same */
function xg_sheet(int $eid, string $title): array {
    return xg_in($eid, function () use ($eid, $title): array {
        $cols = xg_cols(); $rows = []; foreach (xg_current($cols) as $id => $r) { if (!$r['_active']) continue; $l = [$id]; foreach ($cols as $k => $c) $l[] = $r[$k]; $rows[] = $l; }
        $cats = []; foreach (cat_all() as $c) $cats[] = [(string)$c, cat_name($c)]; foreach (array_unique(array_column($rows, 1 + (int)array_search('category', array_keys($cols), true))) as $c) if (!cat_valid((string)$c)) $cats[] = [(string)$c, cat_name((string)$c), 1];   // (a category that was deleted: only its name is shown)
        $cl = []; foreach ($cols as $k => $c) $cl[] = [$k, $c[0], $c[1], $c[2]];
        $s = ['eid' => $eid, 'title' => $title, 'cols' => $cl, 'cats' => $cats, 'rows' => $rows]; return $s + ['sig' => md5((string)json_encode($s))];
    });
}
/** checks what the page sent for one section: change = [item id => [column => [value before, new value]]], new = [row key => [column => value]].
 *  Returns new / change for xg_save(), err = [[row key, column or '', text]], moved = [[item id, column, value on the web now]] */
function xg_plan(array $in): array {
    $cols = xg_cols(); $cur = xg_current($cols, true); $cats = []; foreach (cat_all() as $c) $cats[$c] = cat_name($c); $P = ['cols' => $cols, 'new' => [], 'change' => [], 'err' => [], 'moved' => []];
    $err = function ($r, string $c, string $t) use (&$P) { $P['err'][] = [(string)$r, $c, $t]; };
    $rule = function ($r, array $set, array $w, bool $new) use ($cols, $err) {   // the same rules as the item card
        if (isset($cols['barcode']) && $new && $w['barcode'] === '') $err($r, 'barcode', t('items.err_barcode'));
        if (isset($set['barcode']) && str_len($w['barcode']) > 60) $err($r, 'barcode', t('items.err_barcode_len')); if (isset($set['isbn']) && str_len($w['isbn']) > 60) $err($r, 'isbn', t('items.err_isbn_len'));
        if (isset($set['name']) && ($w['name'] === '' || str_len($w['name']) > 150)) $err($r, 'name', t('items.err_name')); if ($new && $w['category'] === '') $err($r, 'category', t('xg.e_cat_empty'));
        if (isset($set['weight']) && $w['weight'] === '') $err($r, 'weight', t('items.err_weight')); if (isset($set['discount_pct']) && (float)$w['discount_pct'] > 100) $err($r, 'discount_pct', t('items.err_disc')); if (isset($set['p0']) && $w['p0'] === '') $err($r, 'p0', t('items.err_price'));
        foreach ($cols as $k => $c) { if ($c[2] === 'price' && (isset($set[$k]) || isset($set['multi_price'])) && strpos($w[$k], ';') !== false && ($w['multi_price'] ?? '0') !== '1') $err($r, $k, t('xg.e_multi')); if ($k[0] === 'k' && isset($set[$k]) && $w[$k] !== '' && $w['pack_charge'] === '') $err($r, $k, t('xg.e_pack')); }
    };
    foreach ((array)($in['change'] ?? []) as $id => $cs) {
        $id = (int)$id; if (!is_array($cs) || !$cs) continue; if (!isset($cur[$id])) { $err($id, '', t('xg.e_gone')); continue; }
        $d = $cur[$id]; $set = []; $w = $d; $bad = false;
        foreach ($cs as $k => $x) {
            if (!isset($cols[$k])) { $err($id, '', t('xg.e_cols')); $bad = true; break; } if (!is_array($x) || !is_string($x[0] ?? null) || !is_string($x[1] ?? null)) continue;
            [$v, $e] = xg_value($x[1], $cols[$k][2], $cats); if ($e !== '') { $err($id, $k, $e); $bad = true; continue; }
            if ($v === $d[$k]) continue; if ($k === 'category') { $err($id, $k, t('xg.e_cat_fix')); continue; }
            if ($x[0] !== $d[$k]) $P['moved'][] = [$id, $k, $d[$k]];
            $set[$k] = true; $w[$k] = $v;
        }
        if ($bad || !$set) continue; $rule($id, $set, $w, false); $P['change'][$id] = ['set' => $set, 'w' => $w];
    }
    foreach ((array)($in['new'] ?? []) as $key => $cs) {
        if (!is_array($cs)) continue; $w = []; $bad = false;
        foreach ($cs as $k => $x) if (!isset($cols[$k])) { $err($key, '', t('xg.e_cols')); $bad = true; }
        foreach ($cols as $k => $c) { [$w[$k], $e] = xg_value(is_string($cs[$k] ?? null) ? $cs[$k] : '', $c[2], $cats); if ($e !== '') { $err($key, $k, $e); $bad = true; } }
        if ($bad) continue; $rule($key, array_fill_keys(array_keys($cols), true), $w, true); $P['new'][(string)$key] = ['w' => $w];
    }
    // barcode and ISBN: every number only once in the section, counted after all changes
    $use = []; $dup = function (string $code, string $k, $who, bool $mine) use (&$use, $err) { if ($code === '') return; $l = mb_strtolower($code); if (isset($use[$l])) { [$k0, $w0, $m0] = $use[$l]; $tx = t($w0 === $who ? 'items.err_isbn_same' : 'items.err_barcode_dup', ['code' => $code]); if ($mine) $err($who, $k, $tx); elseif ($m0) $err($w0, $k0, $tx); } else $use[$l] = [$k, $who, $mine]; };
    foreach (db()->query('SELECT id, ' . (barcode_ready() ? 'barcode' : 'NULL AS barcode') . ', ' . (isbn_ready() ? 'isbn' : 'NULL AS isbn') . ' FROM items WHERE event_id = ' . ev())->fetchAll() as $r) { $id = (int)$r['id']; $x = $P['change'][$id] ?? null; foreach (['barcode', 'isbn'] as $k) $dup(isset($x['set'][$k]) ? $x['w'][$k] : xg_text((string)$r[$k]), $k, $id, isset($x['set'][$k])); }
    foreach ($P['new'] as $key => $r) foreach (['barcode', 'isbn'] as $k) $dup($r['w'][$k] ?? '', $k, (string)$key, true);
    return $P;
}
/** saves the plan (the same tables as the Items page and Define sale price); the caller has the transaction */
function xg_save(PDO $pdo, array $plan): void {
    foreach ($plan as $eid => $P) xg_in($eid, function () use ($pdo, $P) {
        $nul = fn($v) => $v === '' ? null : $v; $cs = ctry_all(); $free = $pdo->prepare('UPDATE items SET barcode = NULL WHERE id = ? AND event_id = ?');
        $price = function (int $id, array $w, array $keys) use ($pdo, $cs) {   // the same tables as "Define sale price"
            foreach ($keys as $k) {
                $cid = (int)substr($k, 1); $home = !$cid || (int)($cs[$cid]['is_default'] ?? 0) === 1;
                if ($k[0] === 'p') { $l = $w[$k] === '' ? [] : array_map('floatval', explode('; ', $w[$k])); $p = $l[0] ?? 0.0; if (mp_ready() && ($w['multi_price'] ?? '0') === '1') $p = mp_save($pdo, $id, $home ? 0 : $cid, $l); }
                else $p = (float)$w[$k];
                if ($home) $pdo->prepare('UPDATE items SET price = ? WHERE id = ? AND event_id = ?')->execute([$p, $id, ev()]);
                else { $col = $k[0] === 'p' ? 'price' : 'pack_charge'; $pdo->prepare("INSERT INTO item_prices (item_id, country_id, $col) VALUES (?,?,?) ON DUPLICATE KEY UPDATE $col = VALUES($col)")->execute([$id, $cid, $p]); }
            }
        };
        $pk = array_values(array_filter(array_keys($P['cols']), fn($k) => preg_match('/^[pk]\d+$/', $k)));
        foreach ($P['change'] as $id => $x) if (isset($x['set']['barcode'])) $free->execute([$id, ev()]);   // two items may swap their numbers
        foreach ($P['change'] as $id => $x) {
            $s = $x['set']; $w = $x['w']; if (isset($s['weight'])) mfg_pack_weight($pdo, $id, (float)$w['weight']);
            $f = []; foreach ($s as $k => $_) if (!in_array($k, $pk, true)) $f[$k] = in_array($k, ['barcode', 'isbn', 'cost_price', 'actual_price'], true) ? $nul($w[$k]) : ($k === 'name' ? $w[$k] : (float)$w[$k]);
            if ($f) $pdo->prepare('UPDATE items SET ' . implode(', ', array_map(fn($k) => "$k = ?", array_keys($f))) . ' WHERE id = ? AND event_id = ? AND stock_only = 0')->execute(array_merge(array_values($f), [$id, ev()]));
            $price($id, $w, isset($s['multi_price']) && $w['multi_price'] === '1' ? array_values(array_filter($pk, fn($k) => $k[0] === 'p' || isset($s[$k]))) : array_values(array_intersect($pk, array_keys($s))));
        }
        $stalls = []; $all = $pdo->query('SELECT id FROM stalls WHERE event_id = ' . ev() . " AND type = 'food' AND is_active = 1")->fetchAll(PDO::FETCH_COLUMN); $si = $pdo->prepare('INSERT IGNORE INTO stall_items (item_id, stall_id, stock) VALUES (?,?,0)');
        foreach ($P['new'] as $r) {   // the same as "Add item" on the Items page; its stock starts at 0
            $w = $r['w']; $f = ['event_id' => ev(), 'category' => $w['category'], 'name' => $w['name'], 'price' => 0, 'weight' => (float)($w['weight'] ?? 0), 'pack_charge' => (float)$w['pack_charge']];
            foreach (['barcode', 'isbn', 'cost_price', 'actual_price'] as $k) if (isset($w[$k])) $f[$k] = $nul($w[$k]); foreach (['discount_pct', 'carry_forward', 'multi_price'] as $k) if (isset($w[$k])) $f[$k] = (float)$w[$k];
            $pdo->prepare('INSERT INTO items (' . implode(',', array_keys($f)) . ') VALUES (' . implode(',', array_fill(0, count($f), '?')) . ')')->execute(array_values($f)); $id = (int)$pdo->lastInsertId();
            $price($id, $w, array_values(array_filter($pk, fn($k) => $w[$k] !== '')));
            $c = $w['category']; $stalls[$c] ??= array_values(array_filter($all, fn($s) => stall_cat_ok((int)$s, $c))); foreach ($stalls[$c] as $s) $si->execute([$id, (int)$s]);
        }
    });
}
