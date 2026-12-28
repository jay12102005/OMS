<?php
/** Countries, currencies and the sale price of every item per country (upgrade.sql section 99).
 *  countries: belong to the main event (Food + Book share them). The first one (is_default = 1) is the home country: its price is items.price, as always.
 *  stalls.country_id: the country of a stall (NULL = home country), chosen in the form of its Stall Admin. The stall admin, the Coupon Cashiers and the Servings of the stall work with its prices and currency.
 *  item_prices: price + packing charge of an item in every other country. No row / 0 = not decided: the item can not be sold there. */
function ctry_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW TABLES LIKE 'item_prices'") && schema_has("SHOW COLUMNS FROM stalls LIKE 'country_id'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** the main event of the open section: Book staff belong to the Book event itself, the countries to its main event */
function ctry_ev(): int { $e = ev(); return section_ready() ? ((int)(event_row($e)['parent_id'] ?? 0) ?: $e) : $e; }
/** id => [id, name, currency, is_default], the home country first */
function ctry_all(bool $fresh = false): array {
    static $c = [];
    if (!ctry_ready()) return [];
    $ev = ctry_ev();
    if ($fresh || !isset($c[$ev])) { $c[$ev] = []; $q = db()->prepare('SELECT id, name, currency, is_default FROM countries WHERE event_id = ? ORDER BY is_default DESC, id'); $q->execute([$ev]); foreach ($q->fetchAll() as $r) $c[$ev][(int)$r['id']] = $r; }
    return $c[$ev];
}
/** an event gets its home country (the currency used until now) the first time one of the country pages is opened */
function ctry_ensure(): array {
    if (!ctry_ready()) return [];
    foreach (ctry_all() as $r) if ((int)$r['is_default']) return ctry_all();
    try { db()->prepare("INSERT IGNORE INTO countries (event_id, name, currency, is_default) VALUES (?, 'India', ?, 1)")->execute([ctry_ev(), CURRENCY]); } catch (Throwable $e) { error_log('[OMS country] ' . $e->getMessage()); }
    return ctry_all(true);
}
function ctry_home(): ?array { foreach (ctry_all() as $r) if ((int)$r['is_default']) return $r; return null; }
/** stall id => country id (0 = home country), of every stall of the event that is open now */
function ctry_stalls(bool $fresh = false): array {
    static $m = [];
    if (!ctry_ready()) return [];
    $ev = ev();
    if ($fresh || !isset($m[$ev])) {
        $all = ctry_all(); $m[$ev] = []; $q = db()->prepare('SELECT id, country_id FROM stalls WHERE event_id = ?'); $q->execute([$ev]);
        foreach ($q->fetchAll() as $r) { $c = (int)$r['country_id']; $m[$ev][(int)$r['id']] = isset($all[$c]) && !(int)$all[$c]['is_default'] ? $c : 0; }
    }
    return $m[$ev];
}
/** the country of a stall when it is NOT the home country, else 0 */
function ctry_alt(int $sid): int { return ctry_stalls()[$sid] ?? 0; }
/** the pages of a stall in another country have their own look (assets/abroad.css): Stall admin, Coupon Cashier, Serving, Kitchen person, Order person */
function ctry_theme(?array $u): bool { return $u && in_array($u['role'] ?? '', ['stall_admin', 'user', 'seller', 'kitchen', 'waiter'], true) && ctry_alt((int)($u['stall_id'] ?? 0)) > 0; }
function ctry_in_use(): bool { return (bool)array_filter(ctry_stalls()); }

/** SQL: price ('price') or packing charge ('pack_charge') of item $i for the stall in column $stall ('si.stall_id') or a fixed stall id */
function ctry_price_sql($stall, string $i = 'i', string $col = 'price'): string {
    $col = $col === 'pack_charge' ? 'pack_charge' : 'price';
    if (!ctry_in_use()) return "$i.$col";
    if (is_int($stall)) return ($c = ctry_alt($stall)) ? ctry_country_sql($c, $i, $col) : "$i.$col";
    $sql = "CASE $stall"; foreach (ctry_stalls() as $s => $c) if ($c) $sql .= " WHEN $s THEN " . ctry_country_sql($c, $i, $col);
    return "($sql ELSE $i.$col END)";
}
function ctry_country_sql(int $c, string $i, string $col): string { return "COALESCE((SELECT cp.$col FROM item_prices cp WHERE cp.item_id = $i.id AND cp.country_id = $c), 0)"; }
/** SQL: 2 = the price is not decided (can not be sold), else the normal "stopped today" value */
function ctry_stop_sql(string $price, string $stopped): string { return ctry_ready() ? "(CASE WHEN $price <= 0 THEN 2 ELSE $stopped END)" : $stopped; }
/** message when an item can not be sold now */
function ctry_stop_msg(array $row): string { return t((int)$row['stopped'] === 2 ? 'api.no_price' : 'api.item_stopped', ['name' => $row['name']]); }

/* ---------- currency ---------- */
/** the home currency (godown, raw material, petty cash, cost prices) */
function cur_home(): string { static $c = []; $ev = ev(); return $c[$ev] ??= (string)(ctry_home()['currency'] ?? CURRENCY); }
/** pages of the super admin / cash / auditor that show the money of stalls (every other page of them works with the home currency) */
const CUR_STALL_PAGES = ['super/index.php', 'super/tally.php', 'super/bhet.php', 'super/damage.php', 'super/direct_approvals.php', 'super/pl_report.php', 'super/pl_export.php', 'cash/', 'auditor/', 'stall/'];
/** the stalls whose money the open page shows; null = home currency */
function cur_stalls(): ?array {
    $u = current_user(); $p = main_script_rel();
    if (bk_capturing()) return array_keys(ctry_stalls());
    if (!$u || $p === 'stall/funds.php' || ($p === 'super/damage.php' && ($_GET['tab'] ?? '') === 'raw')) return null;   // raw material: always the home currency
    if (in_array($u['role'], ['stall_admin', 'user', 'seller', 'waiter'], true)) return [(int)($u['stall_id'] ?? 0)];
    if ($p === 'stall/items.php') return null;
    foreach (CUR_STALL_PAGES as $x) if (strpos($p, $x) === 0) {
        $all = array_keys(ctry_stalls()); $g = $_GET['stall'] ?? ($_POST['stall'] ?? '');
        $ids = array_values(array_intersect($all, array_map('intval', is_array($g) ? $g : explode(',', (string)$g))));
        if (!$ids && $p === 'stall/orders.php' && !empty($_SESSION['rep_all'])) $ids = array_values(array_intersect($all, array_map('intval', (array)($_SESSION['rep_stalls'] ?? []))));
        elseif (!$ids && !empty($GLOBALS['CUR_SID'])) $ids = [(int)$GLOBALS['CUR_SID']];
        return $ids ?: $all;
    }
    return null;
}
/** the one country (0 = home) of the money on this page; null = stalls with different currencies together */
function cur_page_country(): ?int {
    static $c = [];
    if (!ctry_in_use() || ($ids = cur_stalls()) === null) return 0;
    $k = ev() . '|' . implode(',', $ids); if (array_key_exists($k, $c)) return $c[$k];
    $all = ctry_all(); $m = ctry_stalls(); $seen = []; $first = 0;
    foreach ($ids as $s) { $x = $m[$s] ?? 0; $seen[$x ? (string)$all[$x]['currency'] : cur_home()] = 1; $first = $x; }
    return $c[$k] = count($seen) > 1 ? null : (count(array_unique(array_map(fn($s) => $m[$s] ?? 0, $ids))) > 1 ? 0 : $first);
}
function cur_mixed(): bool { return cur_page_country() === null; }
/** currency text of a stall ($sid > 0) or of the open page; '' = different currencies together */
function cur_sym(int $sid = 0): string {
    if (!ctry_in_use()) return cur_home();
    if ($sid > 0) return ($c = ctry_alt($sid)) ? (string)ctry_all()[$c]['currency'] : cur_home();
    if (($ids = cur_stalls()) === null) return cur_home();
    if (cur_mixed()) return '';
    return (int)($ids[0] ?? 0) > 0 ? cur_sym((int)$ids[0]) : cur_home();
}
/** "₹" -> "₹", "AED" -> "AED " (a currency that ends with a letter gets a space before the number) */
function cur_pre(string $c): string { return preg_match('/\p{L}$/u', $c) ? $c . ' ' : $c; }
/** column of table items for a report: the price in the country of the page (home price when several countries are shown together) */
function ctry_report_price(string $i = 'items'): string { $c = ctry_in_use() ? (int)cur_page_country() : 0; return $c ? ctry_country_sql($c, $i, 'price') . ' AS price' : ($i . '.price'); }

/** the country chosen in the Stall Admin form is kept on his stall. Returns true when it changed. */
function ctry_set_stall(int $sid, int $cid): bool {
    $all = ctry_all(); $new = isset($all[$cid]) && !(int)$all[$cid]['is_default'] ? $cid : 0;
    if ($new === ctry_alt($sid)) return false;
    db()->prepare('UPDATE stalls SET country_id = ? WHERE id = ? AND event_id = ?')->execute([$new ?: null, $sid, ev()]); ctry_stalls(true);
    return true;
}
/** "🌍 USA ($)" */
function ctry_label(int $sid): string { $c = ctry_alt($sid); $r = $c ? ctry_all()[$c] : ctry_home(); return $r ? $r['name'] . ' (' . $r['currency'] . ')' : ''; }

/** suggestions of the Add country form */
const CTRY_LIST = ['India' => '₹', 'USA' => '$', 'Canada' => 'C$', 'United Kingdom' => '£', 'Australia' => 'A$', 'New Zealand' => 'NZ$', 'United Arab Emirates' => 'AED', 'Germany' => '€', 'France' => '€', 'Portugal' => '€', 'Singapore' => 'S$', 'Malaysia' => 'RM',
    'Kenya' => 'KSh', 'Uganda' => 'USh', 'Tanzania' => 'TSh', 'South Africa' => 'R', 'Zambia' => 'ZK', 'Nepal' => 'NPR', 'Sri Lanka' => 'LKR', 'Bahrain' => 'BHD', 'Kuwait' => 'KWD', 'Oman' => 'OMR', 'Qatar' => 'QAR', 'Saudi Arabia' => 'SAR', 'Japan' => '¥', 'Hong Kong' => 'HK$'];
