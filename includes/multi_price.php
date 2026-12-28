<?php
/** MULTI PRICE (upgrade.sql section 106): an item with the tick "Multi price" can have more than one sale price. The first price stays where it always was (items.price / item_prices);
 *  item_multi_prices holds the other prices, country_id 0 = home country. The seller picks the price; the order line keeps it, and the name of the line carries it: "Khichu (₹50)". Stock is one and the same for all prices. */
function mp_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = ctry_ready() && schema_has("SHOW TABLES LIKE 'item_multi_prices'") && schema_has("SHOW COLUMNS FROM items LIKE 'multi_price'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** the ticked items of this event: [item id => true] */
function mp_ids(): array {
    static $c = []; $ev = ev();
    return $c[$ev] ??= mp_ready() ? array_fill_keys(array_map('intval', db()->query('SELECT id FROM items WHERE multi_price = 1 AND event_id = ' . $ev)->fetchAll(PDO::FETCH_COLUMN)), true) : [];
}
/** the other prices: [country id (0 = home) => [item id => [price, ...]]] */
function mp_extra(): array {
    static $c = []; $ev = ev();
    if (!isset($c[$ev])) { $c[$ev] = []; if (mp_ready()) foreach (db()->query('SELECT p.item_id, p.country_id, p.price FROM item_multi_prices p JOIN items i ON i.id = p.item_id WHERE i.multi_price = 1 AND i.event_id = ' . $ev . ' ORDER BY p.item_id, p.sort_order, p.price')->fetchAll() as $r) $c[$ev][(int)$r['country_id']][(int)$r['item_id']][] = (float)$r['price']; }
    return $c[$ev];
}
/** all prices of an item in the country of a stall, the first price in front */
function mp_list(int $iid, float $first, int $sid): array { return $first > 0 ? array_values(array_unique(array_merge([round($first, 2)], mp_extra()[ctry_alt($sid)][$iid] ?? []))) : []; }
/** adds 'prices' to the sale items that have more than one price */
function mp_rows(array $rows, int $sid): array {
    if (!$rows || !mp_extra()) return $rows;
    foreach ($rows as &$r) if (count($l = mp_list((int)$r['id'], (float)$r['price'], $sid)) > 1) $r['prices'] = $l;
    return $rows;
}
function mp_num(float $p): string { return number_format($p, floor($p) == $p ? 0 : 2, '.', ''); }
/** the name on the order line: with the price, when the item has more than one */
function mp_label(string $name, float $price, int $sid = 0): string { $s = ' (' . cur_pre(cur_sym($sid)) . mp_num($price) . ')'; return mb_substr($name, 0, 150 - mb_strlen($s)) . $s; }
function mp_name(array $row, float $price, int $sid): string { return empty($row['prices']) ? (string)$row['name'] : mp_label((string)$row['name'], $price, $sid); }
/** the other prices for a list: " / ₹60 / ₹70" */
function mp_more(int $iid, float $first, int $country = 0, ?string $cur = null): string { if ($first <= 0) return ''; $o = ''; foreach (mp_extra()[$country][$iid] ?? [] as $p) $o .= ' / ' . cur_pre($cur ?? cur_sym()) . mp_num($p); return $o; }

/** the cart sent by a page -> [item id => pieces, item id => [price => pieces at a picked price]] */
function mp_want(array $lines): array {
    $want = []; $vars = [];
    foreach ($lines as $l) {
        $id = (int)($l['id'] ?? 0); $q = (int)($l['qty'] ?? 0); if ($id < 1 || $q < 1 || $q > 999) continue;
        $was = $want[$id] ?? 0; $want[$id] = min(999, $was + $q); $p = $l['price'] ?? null;
        if (is_numeric($p) && $want[$id] > $was) { $k = number_format((float)$p, 2, '.', ''); $vars[$id][$k] = ($vars[$id][$k] ?? 0) + $want[$id] - $was; }
    }
    return [$want, $vars];
}
/** the pieces of an item by price, [[price, pieces], ...], the first price in front. A price that is not (any more) a price of the item is refused. */
function mp_parts(array $row, int $q, array $vars): array {
    $first = round((float)$row['price'], 2); $ok = $row['prices'] ?? [$first]; $by = [];
    foreach ($vars as $p => $n) { $p = (float)$p; $x = null; foreach ($ok as $o) if (abs($o - $p) < 0.005) $x = $o; if ($x === null) throw new RuntimeException(t('api.price_gone', ['name' => $row['name']])); $by[(string)$x] = ($by[(string)$x] ?? 0) + $n; $q -= $n; }
    if ($q > 0) $by[(string)$first] = ($by[(string)$first] ?? 0) + $q;
    $out = []; foreach ($ok as $o) if (!empty($by[(string)$o])) $out[] = [(float)$o, $by[(string)$o]];
    return $out;
}
/** which prices go inside the combos: $need = [combo id => pieces] in the order of the menu. The leftover rule of the combos decides: 'high' = the dear pieces stay outside, else the cheap ones.
 *  Returns [[combo id => [[price, pieces], ...]], the rest [[price, pieces], ...]]. (OMS.multiPrice in assets/app.js does the same) */
function mp_fit(array $parts, array $need, string $mode): array {
    $s = $parts; usort($s, fn($a, $b) => $mode === 'high' ? $a[0] <=> $b[0] : $b[0] <=> $a[0]); $in = [];
    foreach ($need as $g => $n) foreach ($s as $k => $x) { $t = min($n, $x[1]); if ($t < 1) continue; $in[$g][] = [$x[0], $t]; $s[$k][1] -= $t; $n -= $t; }
    return [$in, array_values(array_filter($s, fn($x) => $x[1] > 0))];
}
/** SQL: the item of a report row; an item with the tick has one row per price ("12@50.00") */
function mp_key_sql(string $a = 'oi'): string {
    if (!mp_ids()) return "$a.item_id";
    $net = "($a.price - $a.pack_charge)"; $p = is_book() && disc_ready() ? "(CASE WHEN COALESCE($a.list_price, 0) > 0 THEN $a.list_price ELSE $net END)" : $net;
    return "(CASE WHEN $a.item_id IN (" . implode(',', array_keys(mp_ids())) . ") THEN CONCAT($a.item_id, '@', ROUND($p, 2)) ELSE $a.item_id END)";
}
/** Define sale price: saves all prices of one item in one country (the first one is the normal price). Returns the first price. */
function mp_save(PDO $pdo, int $iid, int $country, array $prices): float {
    $l = []; foreach ($prices as $p) { $p = round((float)$p, 2); if ($p > 0 && !in_array($p, $l, true)) $l[] = $p; }
    $pdo->prepare('DELETE FROM item_multi_prices WHERE item_id = ? AND country_id = ?')->execute([$iid, $country]);
    $ins = $pdo->prepare('INSERT INTO item_multi_prices (item_id, country_id, price, sort_order) VALUES (?,?,?,?)');
    foreach (array_slice($l, 1, 30) as $n => $p) $ins->execute([$iid, $country, $p, $n]);
    return $l[0] ?? 0.0;
}
