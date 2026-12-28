<?php
/** Cash collection rules: rounds, categories, notes */
const NOTES = [500, 200, 100, 50, 20, 10];   // notes counted one by one; everything below (coins) is one amount

/** Current time. For testing only: if OMS_FAKE_NOW_FILE points to a file containing a unix time, that time is used. */
function now_ts(): int {
    $f = getenv('OMS_FAKE_NOW_FILE');
    if ($f && is_readable($f) && ctype_digit(trim((string)file_get_contents($f)))) return (int)trim(file_get_contents($f));
    return time();
}

/** Business day ("YYYY-MM-DD") of a time: the day changes at DAY_ROLLOVER_HOUR, not at midnight */
/** [from, to) datetimes of a business day (it starts at DAY_ROLLOVER_HOUR) */
function day_window(string $day): array { $f = strtotime($day) + DAY_ROLLOVER_HOUR * 3600; return [date('Y-m-d H:i:s', $f), date('Y-m-d H:i:s', $f + 86400)]; }
function business_date(?int $ts = null): string { return date('Y-m-d', ($ts ?? now_ts()) - DAY_ROLLOVER_HOUR * 3600); }
/** Date filter of the history pages: ?day=YYYY-MM-DD (today by default) or ?day=all. Returns [day|'all', from, to] (from/to = the business day window; '' when all) */
function day_pick(): array {
    $raw = (string)($_GET['day'] ?? '');
    if ($raw === 'all') return ['all', '', ''];
    $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) ? $raw : business_date();
    if ($day > business_date()) $day = business_date();
    [$a, $b] = day_window($day); return [$day, $a, $b];
}
/** " AND (col in the day)" for the picked day (nothing for "all"); params are appended to $par. $always = an SQL condition whose rows stay visible on every date (e.g. "status = 'pending'") */
function day_sql(string $col, array $pick, array &$par, string $always = ''): string {
    if ($pick[0] === 'all') return '';
    $par[] = $pick[1]; $par[] = $pick[2];
    return $always !== '' ? " AND ($always OR ($col >= ? AND $col < ?))" : " AND ($col >= ? AND $col < ?)";
}
/** the date bar: a date box, Today and All dates (other query parameters such as tab / stall are kept) */
function day_bar(array $pick): string {
    $h = ''; foreach ($_GET as $k => $v) if ($k !== 'day' && is_scalar($v)) $h .= '<input type="hidden" name="' . e((string)$k) . '" value="' . e((string)$v) . '">';
    $self = strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?'); $q = $_GET; unset($q['day']);
    $link = fn($d) => e($self . '?' . http_build_query($q + ['day' => $d]));
    $isAll = $pick[0] === 'all';
    return '<form method="get" class="day-bar">' . $h . '<label>' . e(t('day.label')) . ' <input type="date" name="day" value="' . e($isAll ? '' : $pick[0]) . '" max="' . e(business_date()) . '" onchange="this.form.submit()"></label>'
        . ($pick[0] !== business_date() ? '<a class="btn btn-sm" href="' . $link(business_date()) . '">' . e(t('day.today')) . '</a>' : '')
        . (!$isAll ? '<a class="btn btn-sm" href="' . $link('all') . '">' . e(t('day.all')) . '</a>' : '<span class="badge b-blue">' . e(t('day.all')) . '</span>') . '</form>';
}

/** Date filter: a single date (?date=) or a range (?from= &to=), today when nothing is picked: [text for file names, start, end, from, to]; works with day_sql(). $free = nothing picked means no date limit (from / to are '' then) */
function range_pick(bool $free = false): array {
    $v = function (string $k): string { $d = $_GET[$k] ?? ''; return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && date('Y-m-d', (int)strtotime($d)) === $d ? min($d, business_date()) : ''; };
    $from = $v('from'); $to = $v('to'); if (($one = $v('date')) !== '') $from = $to = $one; if ($from === '' && $to === '' && $free) return ['all', '', '', '', ''];
    $to = $to ?: business_date(); $from = $from ?: $to; if ($from > $to) [$from, $to] = [$to, $from];
    return [$from === $to ? $from : $from . '_to_' . $to, day_window($from)[0], day_window($to)[1], $from, $to];
}
/** the filter bar of range_pick(): Date, or From + To (typing in one empties the other), Apply and Reset (the tab stays) */
function range_bar(array $p): string {
    $one = $p[3] === $p[4]; $in = fn($k, $v) => '<label>' . e(t($k === 'date' ? 'rep.f_date' : 'rep.' . $k)) . ' <input type="date" name="' . $k . '" value="' . e($v) . '" max="' . e(business_date()) . '"></label>'; $tab = is_string($_GET['tab'] ?? null) ? $_GET['tab'] : '';
    $self = strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?') . ($tab !== '' ? '?tab=' . rawurlencode($tab) : '');
    return '<form method="get" class="day-bar">' . ($tab !== '' ? '<input type="hidden" name="tab" value="' . e($tab) . '">' : '') . $in('date', $one ? $p[3] : '') . $in('from', $one ? '' : $p[3]) . $in('to', $one ? '' : $p[4]) . '<button class="btn btn-sm btn-primary">' . e(t('common.apply')) . '</button>'
        . (array_intersect_key($_GET, ['date' => 1, 'from' => 1, 'to' => 1]) ? '<a class="btn btn-sm" href="' . e($self) . '">' . e(t('common.reset')) . '</a>' : '') . '</form>'
        . '<script>document.querySelector("form.day-bar").addEventListener("input",function(e){var f=this.elements,n=e.target.name;if(!e.target.value)return;if(n==="date")f.from.value=f.to.value="";else f.date.value="";});</script>';
}
/** the picked dates as text */
function range_text(array $p): string { return $p[0] === 'all' ? '' : fmt_date(strtotime($p[3] ?? $p[0])) . (isset($p[4]) && $p[4] !== $p[3] ? ' - ' . fmt_date(strtotime($p[4])) : ''); }

/** A clock time in words of the current language: "2 AM" / "સવારે 2" / "सुबह 2" (the texts add વાગ્યે / बजे themselves). */
function clock_label(int $h, int $m = 0): string {
    $h12 = $h % 12 === 0 ? 12 : $h % 12; $hm = $m ? sprintf('%d:%02d', $h12, $m) : (string)$h12;
    $lang = current_lang();
    if ($lang === 'en') return $hm . ($h < 12 ? ' AM' : ' PM');
    if ($lang === 'gu') return ($h < 4 || $h >= 20 ? 'રાત્રે ' : ($h < 12 ? 'સવારે ' : ($h < 16 ? 'બપોરે ' : 'સાંજે '))) . $hm;
    return ($h < 4 || $h >= 20 ? 'रात ' : ($h < 12 ? 'सुबह ' : ($h < 16 ? 'दोपहर ' : 'शाम '))) . $hm;
}
function day_start_label(): string { return clock_label(DAY_ROLLOVER_HOUR); }
function pw_reset_label(): string { [$h, $m] = array_map('intval', explode(':', pw_reset_time())); return clock_label($h, $m); }

/* ---------- app settings (key/value; table app_settings) ---------- */
function setting_get(string $k, ?string $def = null): ?string {
    static $all = [];
    $eid = ev();
    if (!isset($all[$eid])) {
        $all[$eid] = [];
        try { $q = db()->prepare('SELECT k, v FROM event_settings WHERE event_id = ?'); $q->execute([$eid]); foreach ($q->fetchAll() as $r) $all[$eid][$r['k']] = $r['v']; } catch (Throwable $e) { /* table not created yet: defaults */ }
    }
    return array_key_exists($k, $all[$eid]) ? $all[$eid][$k] : $def;
}
function setting_set(string $k, string $v): void {
    db()->prepare('INSERT INTO event_settings (event_id, k, v) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)')->execute([ev(), $k, $v]);
}
/** a list of ids in the settings. One value holds 255 letters only, so a long list is kept in parts: k, k_2, k_3 ... null = never saved */
function setting_ids_get(string $k): ?array {
    if (($v = setting_get($k)) === null) return null;
    for ($i = 2; (string)($p = setting_get($k . '_' . $i, '')) !== ''; $i++) $v .= ',' . $p;
    return array_values(array_filter(array_map('intval', explode(',', $v))));
}
function setting_ids_set(string $k, array $ids): void {
    $parts = array_chunk(array_values(array_unique(array_map('intval', $ids))), 22) ?: [[]];
    foreach ($parts as $i => $p) setting_set($k . ($i ? '_' . ($i + 1) : ''), implode(',', $p));
    for ($i = count($parts) + 1; (string)setting_get($k . '_' . $i, '') !== ''; $i++) setting_set($k . '_' . $i, '');   // the old list was longer
}
function app_settings_ready(): bool {
    static $ok = null;
    if ($ok === null) { try { $ok = schema_has("SHOW TABLES LIKE 'event_settings'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

/* ---------- cash categories ON / OFF ----------
 * The Cash Collection Report always shows all three. Everything that COMPARES the cash collection with something else
 * (tally, stall report difference, dashboard) counts only the categories that are ON. */
/** per stall and category switches (stall_categories.cash_on / serving_on, upgrade.sql section 59) */
function scs_ready(): bool {
    static $ok = null;
    if ($ok === null) { try { $ok = catdyn_ready() && schema_has("SHOW COLUMNS FROM stall_categories LIKE 'serving_on'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}
/** stall_categories.off_pending (upgrade.sql section 61): the super admin switched the category OFF, but the cash of it (and of its Scan & Delivery group) is not collected and tallied yet.
 *  While it is pending the category is still ON for the cash side (group, entries, reports) but nobody can order it any more. */
function scs_pending_ready(): bool {
    static $ok = null;
    if ($ok === null) { try { $ok = scs_ready() && schema_has("SHOW COLUMNS FROM stall_categories LIKE 'off_pending'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}
function stall_cat_pending(int $sid, string $c): bool { return scs_pending_ready() && !empty(scs_flags()[$sid][$c]['pending']); }
/** [stall_id][cat_key] => ['cash' => bool, 'serving' => bool, 'pending' => bool] for every stall of this event */
function scs_flags(bool $fresh = false): array {
    static $by = [];
    $eid = ev();
    if ($fresh) unset($by[$eid]);
    if (isset($by[$eid])) return $by[$eid];
    $out = [];
    if (scs_ready()) {
        try {
            $q = db()->prepare('SELECT sc.stall_id, sc.cat_key, sc.cash_on, sc.serving_on, ' . (scs_pending_ready() ? 'sc.off_pending' : '0') . ' AS off_pending FROM stall_categories sc JOIN stalls s ON s.id = sc.stall_id WHERE s.event_id = ?'); $q->execute([$eid]);
            foreach ($q->fetchAll() as $r) $out[(int)$r['stall_id']][$r['cat_key']] = ['cash' => (bool)$r['cash_on'], 'serving' => (bool)$r['cash_on'] && (bool)$r['serving_on'], 'pending' => (bool)$r['off_pending']];
        } catch (Throwable $e) { error_log('[OMS scs_flags] ' . $e->getMessage()); return []; }   // a failed read is NOT remembered for the rest of the request
    }
    return $by[$eid] = $out;
}
/** category ON for this stall (Stalls page). Not ticked for the stall = off for it. */
function stall_cat_cash_on(int $sid, string $c): bool {
    if (!scs_ready()) return !in_array($c, cash_cats_off(), true);
    return scs_flags()[$sid][$c]['cash'] ?? false;
}
/** categories that are OFF in every stall that has them (the old event-wide meaning, used by pages that are not about one stall) */
function cash_cats_off(): array {
    if (scs_ready()) {
        $fl = scs_flags(); $has = []; $on = [];
        foreach ($fl as $cs) foreach ($cs as $k => $f) { $has[$k] = true; if ($f['cash']) $on[$k] = true; }
        return array_values(array_filter(cat_all(), fn($k) => isset($has[$k]) && !isset($on[$k])));
    }
    $v = trim((string)setting_get('cash_cats_off', ''));
    return $v === '' ? [] : array_values(array_intersect(cat_all(), explode(',', $v)));
}
/* ---------- Cash Collection role ON / OFF (Settings > Cash collection) ----------
 * ON (default, nothing stored) = everything as it always was. OFF = the cash person's rounds, report, login and every comparison with his report
 * are out: the tally is only between the orders taken by the Coupon Cashiers and the money the stall admin collected from them. */
function cash_role_on(): bool { return setting_get('cash_role_off', '0') !== '1'; }
/** Serving (seller) switched ON (default) / OFF (Settings > Menu time). OFF: items, menu, sellers and counters are made as usual, but an order never reaches a seller and the seller cannot log in:
 *  the order counts as delivered the moment the Coupon Cashier places it and the reports show only the Coupon Cashier orders (no pending / unsold). */
function seller_role_on(int $sid = 0, string $cat = ''): bool {
    if (!scs_ready()) return setting_get('seller_role_off', '0') !== '1';
    $fl = scs_flags();
    if ($sid > 0 && $cat !== '') return $fl[$sid][$cat]['serving'] ?? false;
    if ($sid > 0) { foreach ($fl[$sid] ?? [] as $f) if ($f['serving']) return true; return empty($fl[$sid]); }
    if (!$fl) return true;
    foreach ($fl as $cs) foreach ($cs as $f) if ($f['serving']) return true;   // somewhere Serving is ON
    return false;
}
/** Strict check used when an order is placed: true ONLY when the database clearly says Serving is OFF (or the category OFF) for this stall + category.
 *  A missing row or a failed read means "not sure" -> false, so the order stays pending for the Serving and is never closed as delivered by mistake. */
function serving_clearly_off(PDO $pdo, int $sid, string $cat): bool {
    if (!scs_ready()) return !seller_role_on($sid, $cat);
    try {
        $q = $pdo->prepare('SELECT cash_on, serving_on FROM stall_categories WHERE stall_id = ? AND cat_key = ? LIMIT 1'); $q->execute([$sid, $cat]); $r = $q->fetch();
        if (!$r) { error_log('[OMS serving] no flag row for stall ' . $sid . ' cat ' . $cat . ' - order kept pending'); return false; }
        return !((int)$r['cash_on'] === 1 && (int)$r['serving_on'] === 1);
    } catch (Throwable $e) { error_log('[OMS serving_clearly_off] ' . $e->getMessage()); return false; }
}
/** A working serving counter can open the coupon of this item today: an active seller who can log in (Serving is ON for his own stall + category) is chosen for it.
 *  With Order interference ON that can be a counter of ANOTHER stall. Such an item is given at the counter, so it must never be closed as delivered when the coupon is made. */
function serving_counter_has(PDO $pdo, int $sid, int $itemId): bool {
    $q = $pdo->prepare("SELECT u.id, u.stall_id FROM users u JOIN stalls s ON s.id = u.stall_id AND s.is_active = 1 WHERE s.event_id = ? AND u.role = 'seller' AND u.is_active = 1"
        . (order_cross_on() ? '' : ' AND u.stall_id = ' . $sid) . ' AND ' . eff_seller_sql((string)$itemId, $pdo->quote(business_date()), 'u.id'));
    $q->execute([ev()]);
    foreach ($q->fetchAll() as $u) if (seller_role_on((int)$u['stall_id'], user_category((int)$u['id']))) return true;
    return false;
}
/** Serving switched OFF for one stall + category ($sid 0 = every stall of the event; $cat '' = every category): every line still waiting for a seller is closed as delivered on the day of its order (stock of the stall goes down). Returns the number of lines closed.
 *  Call it AFTER the switch is saved: a coupon of today that another working counter can still give stays waiting (the same rule as when a coupon is made). */
function seller_off_finalize(PDO $pdo, int $sid = 0, string $cat = ''): int {
    $sql = 'SELECT oi.id, oi.item_id, oi.qty - oi.delivered_qty AS rest, o.stall_id, o.user_id, o.created_at FROM order_items oi JOIN orders o ON o.id = oi.order_id JOIN stalls s ON s.id = o.stall_id WHERE s.event_id = ? AND oi.delivered_qty < oi.qty' . suspect_not_sql('o');
    $par = [ev()];
    if ($sid > 0) { $sql .= ' AND o.stall_id = ?'; $par[] = $sid; }
    if ($cat !== '') { $sql .= ' AND oi.item_id IN (SELECT id FROM items WHERE category = ?)'; $par[] = $cat; }   // the category of the ITEM (one order of a multi-category Coupon Cashier holds items of several categories)
    $rows = $pdo->prepare($sql); $rows->execute($par);
    $n = 0; scs_flags(true); $open = [];   // the switches as they are now
    $up = $pdo->prepare('UPDATE order_items SET delivered_qty = qty WHERE id = ?');
    $de = $pdo->prepare('INSERT INTO deliveries (order_item_id, qty, delivered_by, delivered_at) VALUES (?,?,?,?)');
    $st = $pdo->prepare('UPDATE stall_items SET stock = GREATEST(stock - ?, 0) WHERE item_id = ? AND stall_id = ?');
    foreach ($rows->fetchAll() as $r) {
        if ($r['created_at'] >= today_start() && ($open[$r['stall_id'] . ':' . $r['item_id']] ??= serving_counter_has($pdo, (int)$r['stall_id'], (int)$r['item_id']))) continue;
        $up->execute([$r['id']]); $de->execute([$r['id'], $r['rest'], $r['user_id'], $r['created_at']]); if ($r['created_at'] >= today_start()) $st->execute([$r['rest'], $r['item_id'], $r['stall_id']]); $n++; }   // a coupon of an older day never takes from today's stock
    return $n;
}
function cash_cats_on(): array { return array_values(array_diff(cat_all(), cash_cats_off())); }
/** the categories of the cash collection, in the cash screens' order (Ice, Namkeen, Garam first as always, then the ones the super admin created) */
function cash_cats_all(): array {
    $all = cat_all(); $out = [];
    foreach (['ice', 'namkeen', 'nasta'] as $k) if (in_array($k, $all, true)) $out[] = $k;
    foreach ($all as $k) if (!in_array($k, $out, true)) $out[] = $k;
    return $out;
}
/** The categories of ONE order system ('scan' = Scan & Delivery, 'barcode' = Barcode) that are ON in one stall, in the cash order. When there are TWO OR MORE they are one group: their cash entries, user cash, tally and reports are combined ([] = no group). */
function cat_group_mode(int $stallId, string $mode): array {
    static $c = [];
    $k = $mode . ':' . ev() . ':' . $stallId . ':' . (scs_ready() ? count(scs_flags()[$stallId] ?? []) : 0) . ':' . implode(',', array_map(fn($x) => $x . (int)cat_is_on($x, $stallId), stall_cats($stallId)));
    if (isset($c[$k])) return $c[$k];
    $g = array_values(array_filter(cash_cats_all(), fn($x) => in_array($x, stall_cats($stallId), true) && cat_mode($x) === $mode && cat_is_on($x, $stallId)));
    return $c[$k] = count($g) >= 2 ? $g : [];
}
function scan_group(int $stallId): array { return cat_group_mode($stallId, 'scan'); }
/** every group of one stall: the Scan & Delivery group and the Barcode group (each only when it has 2+ categories; they are never mixed with each other) */
function cat_groups(int $stallId): array { return array_values(array_filter(array_merge([cat_group_mode($stallId, 'scan'), cat_group_mode($stallId, 'barcode')], dmix_groups($stallId)))); }
/* ---------- Direct collection MIX (Stalls page switch, upgrade.sql section 80) ----------
 * Categories that are OFF (collected directly) and managed by ONE stall admin only (nobody else is admin of them). When that admin has 2+ such categories a switch
 * appears on the Stalls page; ON = his direct collection and the cash person's Cash Collection use ONE mixed field for them (a group, like Scan & Delivery categories). */
function dmix_ready(): bool {
    static $ok = null;
    if ($ok === null) { try { $ok = scs_ready() && schema_has("SHOW COLUMNS FROM users LIKE 'direct_mix'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}
/** [adminId => ['name' =>, 'on' => bool, 'cats' => [...]]] of one stall: every active stall admin who is the only admin of 2 or more OFF categories (the switch is offered for him) */
function dmix_admins(int $stallId): array {
    static $c = [];
    $key = ev() . ':' . $stallId;
    if (isset($c[$key])) return $c[$key];
    $out = [];
    if (!dmix_ready()) return $c[$key] = $out;
    try {
        $q = db()->prepare('SELECT cat_key FROM stall_categories WHERE stall_id = ?'); $q->execute([$stallId]); $have = $q->fetchAll(PDO::FETCH_COLUMN);
        $raw = array_values(array_filter(cash_cats_all(), fn($x) => in_array($x, $have, true)));
        $dir = array_values(array_filter($raw, fn($x) => !stall_cat_cash_on($stallId, $x)));
        if (count($dir) >= 2) {
            $q = db()->prepare("SELECT id, name, username, direct_mix, admin_cats FROM users WHERE stall_id = ? AND role = 'stall_admin' AND is_active = 1 ORDER BY id"); $q->execute([$stallId]);
            $adm = $q->fetchAll(); $mine = []; $cover = [];
            foreach ($adm as $a) {   // the OFF categories each admin manages (no limit = all of them)
                $m = $a['admin_cats'] === null ? $dir : array_values(array_intersect($dir, array_filter(explode(',', (string)$a['admin_cats']), 'strlen')));
                $mine[(int)$a['id']] = $m; foreach ($m as $x) $cover[$x] = ($cover[$x] ?? 0) + 1;
            }
            foreach ($adm as $a) {
                $only = array_values(array_filter($mine[(int)$a['id']], fn($x) => ($cover[$x] ?? 0) === 1));   // categories of nobody else
                if (count($only) >= 2) $out[(int)$a['id']] = ['name' => (string)($a['name'] !== '' && $a['name'] !== null ? $a['name'] : $a['username']), 'on' => (bool)$a['direct_mix'], 'cats' => $only];
            }
        }
    } catch (Throwable $e) { $out = []; }
    return $c[$key] = $out;
}
/** the mixed groups of one stall (switch ON): each is a list of categories in the cash order; its first category is the key */
function dmix_groups(int $stallId): array {
    $g = []; foreach (dmix_admins($stallId) as $a) if ($a['on']) $g[] = $a['cats'];
    return $g;
}
/** the key that stands for a category in the cash side of one stall: the first category of its group, or the category itself */
function cgrp_key(int $stallId, string $cat): string { foreach (cat_groups($stallId) as $g) if (in_array($cat, $g, true)) return $g[0]; return $cat; }
/** the categories behind a (group) key in one stall */
function cgrp_cats(int $stallId, string $key): array { foreach (cat_groups($stallId) as $g) if ($key === $g[0]) return $g; return [$key]; }
/** "Ice + Namkeen" for a group key, the plain name otherwise */
function cgrp_name(int $stallId, string $key, bool $icons = false): string {
    $m = cgrp_cats($stallId, $key);
    return implode(' + ', array_map(fn($c) => ($icons ? cat_icon($c) . ' ' : '') . cat_name($c), $m));
}
/** the name of a category key over SEVERAL stalls (a heading of a report that adds the stalls up): the same names a stall page shows, e.g. "Ice + Namkeen" where they are one group */
function cgrp_name_any(string $key, array $sids, bool $icons = false): string {
    $n = []; foreach ($sids as $s) $n[cgrp_name((int)$s, $key, $icons)] = 1;
    return $n ? implode(' / ', array_keys($n)) : (($icons ? cat_icon($key) . ' ' : '') . cat_name($key));
}
/** a category picked on a stall page expanded to all its group members: for stall pages / SQL ($sid > 0), or every stall of $sids (reports over several stalls) */
function cat_expand(string $sel, int $sid = 0, array $sids = []): array {
    if ($sel === '') return [];
    $out = [$sel];
    foreach ($sid > 0 ? [$sid] : $sids as $x) foreach (cgrp_cats((int)$x, $sel) as $m) $out[] = $m;
    return array_values(array_unique($out));
}
/** the cash categories one stall works with (the ones the super admin ticked for it); a group of Scan & Delivery categories is ONE entry (its key) */
function cash_stall_cats(int $stallId): array {
    $st = stall_cats($stallId); $gs = cat_groups($stallId);
    return array_values(array_filter(cash_cats_all(), fn($c) => in_array($c, $st, true) && !array_filter($gs, fn($g) => in_array($c, $g, true) && $c !== $g[0])));
}
/** SQL part for cash_entries: " AND category IN (...)" (always valid, never empty) */
function cash_cat_sql(string $col = 'category', string $stallCol = ''): string {
    if ($stallCol !== '' && scs_ready())   // counted per stall: a category that is OFF for that stall is left out
        return " AND NOT EXISTS (SELECT 1 FROM stall_categories scx WHERE scx.stall_id = $stallCol AND scx.cat_key = $col AND scx.cash_on = 0)";
    $on = cash_cats_on();
    return $on ? " AND $col IN ('" . implode("','", $on) . "')" : ' AND 1 = 0';
}
/** "Ice, Namkeen" - names of the categories that are counted */
function cash_cats_on_names(): string { return implode(', ', array_map('cat_name', cash_cats_on())); }

/* ---------- rounds (table cash_rounds; falls back to ROUND_STARTS until the table exists) ----------
 * A round: no (the number stored in cash_entries.round_no), time 'HH:MM', lock (1 = opens at its time and closes when the next one starts,
 * 0 = can be filled at any time of the business day), active (0 = archived: not shown for entry, still in the reports of the dates it has data). */
function round_offset(string $hhmm): int {   // minutes since the business day started (rollover hour)
    [$h, $m] = array_map('intval', explode(':', $hhmm . ':0'));
    return (($h * 60 + $m) - DAY_ROLLOVER_HOUR * 60 + 1440) % 1440;
}
function cash_rounds_all(): array {
    static $byEvent = [];
    $eid = ev();
    if (isset($byEvent[$eid])) return $byEvent[$eid];
    $list = [];
    try { $q = db()->prepare('SELECT round_no, start_time, time_lock, is_active FROM event_rounds WHERE event_id = ?'); $q->execute([$eid]); foreach ($q->fetchAll() as $r)
              $list[(int)$r['round_no']] = ['no' => (int)$r['round_no'], 'time' => substr((string)$r['start_time'], 0, 5), 'lock' => (bool)$r['time_lock'], 'active' => (bool)$r['is_active']]; }
    catch (Throwable $e) { $list = []; }
    if (!$list) foreach (ROUND_STARTS as $i => $h) $list[$i + 1] = ['no' => $i + 1, 'time' => sprintf('%02d:00', $h), 'lock' => true, 'active' => true];
    uasort($list, fn($a, $b) => [round_offset($a['time']), $a['no']] <=> [round_offset($b['time']), $b['no']]);
    return $byEvent[$eid] = $list;
}
/** Active rounds, in time order (keys = round no) */
function cash_rounds(): array { return array_filter(cash_rounds_all(), fn($r) => $r['active']); }
function cash_round(int $no): ?array { return cash_rounds_all()[$no] ?? null; }
/** Rounds to show in a report of [from, to]: the active ones + archived ones that have entries in the period (in time order) */
function cash_rounds_for_report(PDO $pdo, string $from, string $to, int $stallId = 0): array {
    $out = cash_rounds();
    $arch = array_filter(cash_rounds_all(), fn($r) => !$r['active']);
    if ($arch) {
        $q = $pdo->prepare('SELECT DISTINCT round_no FROM cash_entries WHERE entry_date BETWEEN ? AND ?' . ($stallId ? ' AND stall_id = ?' : ' AND stall_id IN (SELECT id FROM stalls WHERE event_id = ' . ev() . ')')); $q->execute($stallId ? [$from, $to, $stallId] : [$from, $to]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $no) if (isset($arch[(int)$no])) $out[(int)$no] = $arch[(int)$no];
        uasort($out, fn($a, $b) => [round_offset($a['time']), $a['no']] <=> [round_offset($b['time']), $b['no']]);
    }
    return $out;
}

/** [start, end) timestamps of round $no on business day $date. The window ends when the next active round starts (or when the day ends). */
function round_window(string $date, int $no): array {
    $r = cash_round($no); $base = strtotime($date . sprintf(' %02d:00:00', DAY_ROLLOVER_HOUR));
    if (!$r) return [$base, $base];
    $start = $base + round_offset($r['time']) * 60; $end = $base + 86400;
    foreach (cash_rounds() as $o) { $os = $base + round_offset($o['time']) * 60; if ($o['no'] !== $no && $os > $start && $os < $end) $end = $os; }
    return [$start, $end];
}

/** 'upcoming' | 'open' | 'closed'. A round whose time lock is OFF is always 'open'. */
function round_state(string $date, int $no, ?int $ts = null): string {
    $r = cash_round($no);
    if (!$r || !$r['active']) return 'closed';
    if (!$r['lock']) return 'open';
    $ts = $ts ?? now_ts(); [$s, $e] = round_window($date, $no);
    return $ts < $s ? 'upcoming' : ($ts < $e ? 'open' : 'closed');
}

/** "5 PM" / "5:30 PM" */
function round_time_label(string $hhmm): string {
    $t = strtotime($hhmm); return (int)date('i', $t) === 0 ? date('g A', $t) : date('g:i A', $t);
}
function round_label(int $no): string { $r = cash_round($no); return $r ? round_time_label($r['time']) : (string)$no; }

function notes_total(array $counts): int {
    $t = 0; foreach (NOTES as $n) $t += $n * max(0, (int)($counts[$n] ?? 0)); return $t;
}

/** Entries of a stall for a day, keyed [round_no][category] */
function cash_entries_for(PDO $pdo, int $stallId, string $date): array {
    $st = $pdo->prepare('SELECT * FROM cash_entries WHERE stall_id = ? AND entry_date = ?'); $st->execute([$stallId, $date]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $k = cgrp_key($stallId, (string)$r['category']); $rn = (int)$r['round_no'];
        if (!isset($out[$rn][$k])) { $out[$rn][$k] = $r; continue; }
        foreach ($r as $f => $v) if ((preg_match('/^n\d+$/', (string)$f) || $f === 'total' || $f === 'coin') && is_numeric($v)) $out[$rn][$k][$f] = (float)$out[$rn][$k][$f] + (float)$v;   // entries made before the categories were grouped are added together
    }
    return $out;
}
function cash_day_row(PDO $pdo, int $stallId, string $date) {
    $st = $pdo->prepare('SELECT * FROM cash_days WHERE stall_id = ? AND entry_date = ?'); $st->execute([$stallId, $date]);
    return $st->fetch() ?: null;
}

function cash_rounds_ready(): bool {
    static $ok = null;
    if ($ok === null) { try { $ok = schema_has("SHOW TABLES LIKE 'event_rounds'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}


/* ---------- categories (the super admin creates them in Settings > Categories; every food stall works with the ones he ticks for it) ----------
 * Items, menus, users, sellers and orders belong to ONE category. Keys: nasta / namkeen / ice (built in, translated names) and c<id> (created).
 * Switched ON / OFF in Settings > Categories (setting cash_cats_off, per event).
 * OFF: items can still be added, but no user / seller / menu can be created, and the category is left out of reports, tally and user cash.
 * Stall access (table stall_categories): a stall can get users, sellers, orders, stock orders and cash entries only for the categories ticked for it. */
const CAT_DEFAULTS = ['nasta' => '🔥', 'namkeen' => '🥨', 'ice' => '🍦'];   // built-in keys and their icons
function catdyn_ready(): bool {
    static $ok = null;
    if ($ok === null) { try { $ok = schema_has("SHOW TABLES LIKE 'categories'") && schema_has("SHOW TABLES LIKE 'stall_categories'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}
/** the event's categories in display order: key => ['key','name' (null = built-in),'icon' (null = default)] */
/** The BOM categories (order system 'bom': raw materials for recipes) of the event, same form as cat_rows(). They are NOT in cat_rows() / cat_all(), so no stall, user, menu, cash page or report ever sees them. */
function bom_cats(): array { cat_rows(); return $GLOBALS['__bom_cats'][ev()] ?? []; }
/** upgrade.sql section 87: bom_items, recipes, recipe_items */
function bom_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = catmode_ready() && schema_has("SHOW TABLES LIKE 'bom_items'") && schema_has("SHOW TABLES LIKE 'recipes'") && schema_has("SHOW TABLES LIKE 'recipe_items'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
function cat_rows(): array {
    static $by = [];
    $eid = ev();
    if (isset($by[$eid])) return $by[$eid];
    $out = [];
    if (catdyn_ready()) {
        try { $q = db()->prepare('SELECT cat_key, name, icon' . (catmode_ready() ? ', order_mode' : '') . ' FROM categories WHERE event_id = ? ORDER BY sort_order, id'); $q->execute([$eid]);
              foreach ($q->fetchAll() as $r) if (($r['order_mode'] ?? '') === 'bom') $GLOBALS['__bom_cats'][$eid][$r['cat_key']] = ['key' => $r['cat_key'], 'name' => $r['name'], 'icon' => $r['icon'], 'mode' => 'bom']; else $out[$r['cat_key']] = ['key' => $r['cat_key'], 'name' => $r['name'], 'icon' => $r['icon'], 'mode' => ($r['order_mode'] ?? 'scan') === 'barcode' ? 'barcode' : 'scan']; } catch (Throwable $e) { $out = []; }
    }
    if (!$out) foreach (CAT_DEFAULTS as $k => $i) $out[$k] = ['key' => $k, 'name' => null, 'icon' => null];
    return $by[$eid] = $out;
}
/** upgrade.sql section 26: categories.order_mode */
function catmode_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM categories LIKE 'order_mode'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** order system of a category: 'scan' = Scan & Delivery (user adds items, a seller scans the order and delivers), 'barcode' = Barcode (user scans the item barcodes, takes the money and hands the items over; no seller) */
function cat_mode(string $c): string { return (cat_rows()[$c]['mode'] ?? 'scan') === 'barcode' ? 'barcode' : 'scan'; }
/** Barcode system is used only while the category is ON; an OFF category works as it always did */
function cat_is_barcode(string $c, int $sid = 0): bool { return cat_mode($c) === 'barcode' && cat_is_on($c, $sid); }
function cat_all(): array { return array_keys(cat_rows()); }
function cat_valid(string $c): bool { return isset(cat_rows()[$c]); }
function cat_name(string $c): string {
    $r = cat_rows()[$c] ?? bom_cats()[$c] ?? null;
    if ($r && $r['name'] !== null && $r['name'] !== '') return (string)$r['name'];
    return isset(CAT_DEFAULTS[$c]) ? t('cash.cat.' . $c) : $c;
}
function cat_icon(string $c): string {
    $r = cat_rows()[$c] ?? bom_cats()[$c] ?? null;
    if ($r && $r['icon'] !== null && $r['icon'] !== '') return (string)$r['icon'];
    return CAT_DEFAULTS[$c] ?? '📦';
}
function admincats_ready(): bool {
    static $ok = null;
    if ($ok === null) { try { $ok = schema_has("SHOW COLUMNS FROM users LIKE 'admin_cats'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}
/** The categories a stall admin is limited to (set on the Users page). null = no limit: every other role, and a stall admin with all categories. */
function cat_scope(): ?array {
    static $s = false;
    if ($s !== false) return $s;
    $s = null; $u = current_user();
    if ($u && ($u['role'] ?? '') === 'stall_admin' && admincats_ready()) {
        try {
            $q = db()->prepare('SELECT admin_cats FROM users WHERE id = ?'); $q->execute([(int)$u['id']]); $v = $q->fetchColumn();
            if ($v !== false && $v !== null) $s = array_values(array_intersect(array_keys(cat_rows()), array_filter(explode(',', (string)$v), 'strlen')));
        } catch (Throwable $e) { $s = null; }
    }
    return $s;
}
function cat_in_scope(string $c): bool { $sc = cat_scope(); return $sc === null || in_array($c, $sc, true); }
function cat_is_on(string $c, int $sid = 0): bool { return cat_valid($c) && ($sid > 0 ? stall_cat_cash_on($sid, $c) : !in_array($c, cash_cats_off(), true)) && cat_in_scope($c); }
/** categories that are ON, in display order */
function cats_on(): array { return array_values(array_filter(cat_all(), 'cat_is_on')); }
/** categories a stall works with (ticked on the Stalls page), in display order. Everything until section 18 of upgrade.sql is run. */
function stall_cats(int $stallId): array {
    static $c = [];
    $key = ev() . ':' . $stallId;
    if (isset($c[$key])) return $c[$key];
    if (!catdyn_ready()) return $c[$key] = cat_all();
    $have = [];
    try { $q = db()->prepare('SELECT cat_key FROM stall_categories WHERE stall_id = ?'); $q->execute([$stallId]); $have = $q->fetchAll(PDO::FETCH_COLUMN); } catch (Throwable $e) { $have = []; }
    return $c[$key] = array_values(array_filter(cat_all(), fn($k) => in_array($k, $have, true) && cat_in_scope($k)));
}
function stall_cat_ok(int $stallId, string $cat): bool { return in_array($cat, stall_cats($stallId), true); }
/** categories to show on a stall's own pages: the ones it works with + the ones it still has users / orders in (so nothing becomes invisible). $onlyOn: leave out OFF ones */
function stall_cats_seen(int $stallId, bool $onlyOn = true): array {
    static $c = [];
    $key = ev() . ':' . $stallId . ':' . (int)$onlyOn;
    if (isset($c[$key])) return $c[$key];
    $have = $onlyOn ? stall_cats_on($stallId) : stall_cats($stallId);
    try {
        $q = db()->prepare("SELECT DISTINCT category FROM users WHERE stall_id = ? AND role IN ('user','seller') AND category IS NOT NULL UNION SELECT DISTINCT category FROM orders WHERE stall_id = ?");
        $q->execute([$stallId, $stallId]); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $k) if (!$onlyOn || cat_is_on((string)$k, $stallId)) $have[] = (string)$k;
    } catch (Throwable $e) { /* keep what we have */ }
    return $c[$key] = array_values(array_filter(cat_all(), fn($k) => in_array($k, $have, true) && cat_in_scope($k)));
}
/** ON categories the stall works with */
function stall_cats_on(int $stallId): array { return array_values(array_filter(stall_cats($stallId), fn($c) => cat_is_on($c, $stallId))); }
/** the category chosen on a page: ?cat=... (remembered in the session under $key). $allowAll: '' = all ON categories. Only ON categories (unless $anyState). */
function cat_pick(string $key, bool $allowAll = true, bool $anyState = false, int $stallId = 0): string {
    if (isset($_GET['cat'])) $_SESSION['cat_' . $key] = (string)$_GET['cat'];
    $c = (string)($_SESSION['cat_' . $key] ?? '');
    $ok = $stallId ? ($anyState ? stall_cats($stallId) : stall_cats_on($stallId)) : ($anyState ? cat_all() : cats_on());
    if ($c !== '' && in_array($c, $ok, true)) return $c;
    return $allowAll ? '' : ($ok[0] ?? '');
}
/** SQL part: " AND col IN ('nasta',...)" for the chosen category ('' = every ON category). Always valid. */
function cat_pick_sql(string $col, string $sel, int $sid = 0, array $sids = []): string {
    $in = $sel !== '' ? cat_expand($sel, $sid, $sids) : ($sid > 0 ? stall_cats_on($sid) : cats_on());
    return $in ? " AND $col IN ('" . implode("','", $in) . "')" : ' AND 1 = 0';
}
/** like cat_pick_sql, but ONE category only - a category that is part of a group is NOT widened to the whole group (the sales report shows every category on its own) */
function cat_exact_sql(string $col, string $sel): string { return $sel !== '' ? " AND $col IN ('" . str_replace(',', "','", str_replace("'", '', $sel)) . "')" : cat_pick_sql($col, ''); }   // $sel may be several categories: 'nasta,ice'
/** the names of the group a category belongs to in any of these stalls ('' when it is not grouped) - cash is collected together there */
function cat_group_label(string $cat, array $stallIds): string {
    if ($cat === '') return '';
    $sel = explode(',', $cat); $out = [];   // several categories ('nasta,ice'): a group that is picked completely needs no note, its cash is known
    foreach ($stallIds as $s) foreach (cat_groups((int)$s) as $g) if (array_intersect($g, $sel) && array_diff($g, $sel)) $out[implode(' + ', array_map('cat_name', $g))] = 1;
    return implode(', ', array_slice(array_keys($out), 0, count($sel)));
}
/** Chips: [All] [Garam] [Namkeen] [Ice]. $cats = the categories offered; $base = page URL (without ?cat) */
/** a stall's list of categories with its Scan & Delivery group shown as ONE entry */
function cgrp_collapse(int $stallId, array $cats): array { $gs = cat_groups($stallId); return $gs ? array_values(array_filter($cats, fn($c) => !array_filter($gs, fn($g) => in_array($c, $g, true) && $c !== $g[0]))) : array_values($cats); }
function cat_chips(array $cats, string $sel, bool $withAll = true, string $extra = '', int $chipSid = 0): string {
    $h = '<nav class="cat-tabs">';
    if ($withAll) $h .= '<a href="?cat=&' . $extra . '" class="' . ($sel === '' ? 'on' : '') . '">' . e(t('cat.all')) . '</a>';
    foreach ($cats as $c) $h .= '<a href="?cat=' . e($c) . ($extra !== '' ? '&' . $extra : '') . '" class="' . ($sel === $c ? 'on' : '') . (cat_is_on($c, $chipSid) || isset(bom_cats()[$c]) ? '' : ' off') . '">' . cat_icon($c) . ' ' . e($chipSid > 0 ? cgrp_name($chipSid, $c) : cat_name($c)) . '</a>';
    return $h . '</nav>';
}
function cats_ready(): bool {
    static $ok = null;
    if ($ok === null) { try { $ok = schema_has("SHOW COLUMNS FROM items LIKE 'category'") && schema_has("SHOW COLUMNS FROM orders LIKE 'category'"); } catch (Throwable $e) { $ok = false; } }
    return $ok;
}

/** has online_collections the category column (upgrade.sql section 23)? */
function online_cat_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM online_collections LIKE 'category'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}

/** "Online (Category)" stat cards from [category => amount] ('' = old entry without category). */
function online_cat_stats(array $by, array $lab = [], int $sid = 0): string {   // $lab: ready labels (category => text); $sid: one stall -> its combined group name
    $o = '';
    foreach ($by as $c => $a) {
        if ((float)$a == 0.0 && count($by) > 1) continue;
        $c = (string)$c;
        $o .= '<div class="stat"><span>' . e(t('pay.online')) . ($c !== '' && cat_valid($c) ? ' (' . e($lab[$c] ?? ($sid ? cgrp_name($sid, $c) : cat_name($c))) . ')' : '') . '</span><b>' . e(money((float)$a)) . '</b></div>';
    }
    return $o;
}

// ---- carry forward of stall stock + first assign (upgrade.sql section 24) ----
function carry_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM items LIKE 'carry_forward'") && schema_has("SHOW TABLES LIKE 'stock_first_assign'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/**
 * A new business day: the stall stock of every item that is NOT carried forward starts again from 0 (the stock manager
 * does the first assign again). Items that are carried forward keep their stock. Runs once per event and day.
 */
function stock_rollover(): void {
    static $done = false;
    if ($done) return; $done = true;
    try {
        if (!carry_ready()) return;
        $eid = ev(); if ($eid < 1) return; $day = business_date(); $pdo = db();
        $pdo->prepare("INSERT IGNORE INTO event_settings (event_id, k, v) VALUES (?, 'stock_rollover', '')")->execute([$eid]);
        $claim = $pdo->prepare("UPDATE event_settings SET v = ? WHERE event_id = ? AND k = 'stock_rollover' AND v <> ?");   // only one request does the reset
        $claim->execute([$day, $eid, $day]);
        if ($claim->rowCount() === 1) {
            if (function_exists('gdr_run')) { $__pd = date('Y-m-d', strtotime($day . ' -1 day')); gdr_run($__pd, true); if (function_exists('gdr_zero_run')) gdr_zero_run($__pd, true); }   // Godown reset: the day that ended returns its leftover stock BEFORE the daily reset makes it 0
            $pdo->prepare('UPDATE stall_items si JOIN items i ON i.id = si.item_id SET si.stock = 0 WHERE i.event_id = ? AND i.carry_forward = 0 AND i.stock_only = 0')->execute([$eid]);
        }
    } catch (Throwable $e) { error_log('[OMS rollover] ' . $e->getMessage()); }
}

/** upgrade.sql section 56: a stock-only item is the parent of items (stock_item_links), a stock order keeps the quantity per item (stock_order_for) */
function sil_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW TABLES LIKE 'stock_item_links'") && schema_has("SHOW TABLES LIKE 'stock_order_for'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** upgrade.sql section 57: the per-item split of a First assign */
function saf_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = sil_ready() && schema_has("SHOW TABLES LIKE 'stock_assign_for'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** upgrade.sql section 58: stock per item inside the stall + the log of what a sale took */
function spf_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = sil_ready() && schema_has("SHOW TABLES LIKE 'stall_stock_for'") && schema_has("SHOW TABLES LIKE 'stock_item_use'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** upgrade.sql section 63: what a Coupon Cashier gave with an order (Book stall) */
function og_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW TABLES LIKE 'order_gives'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** Book stall: the stock-only items the Coupon Cashier may give with an order: the ones NOT linked to any item (a linked one goes down by itself when its item is sold),
 *  that the stall holds. [id, name, stock]. $cats = the categories of the cashier. */
function give_items(PDO $pdo, int $stallId, array $cats, bool $lock = false, array $only = []): array {
    if (!is_book() || !og_ready() || !$cats) return [];
    $cin = implode(',', array_map([$pdo, 'quote'], $cats));
    $oin = $only ? ' AND i.id IN (' . implode(',', array_map('intval', $only)) . ')' : '';
    $q = $pdo->prepare("SELECT i.id, i.name, si.stock FROM items i JOIN stall_items si ON si.item_id = i.id AND si.stall_id = ?
        WHERE i.event_id = ? AND i.is_active = 1 AND i.stock_only = 1 AND (i.stall_id IS NULL OR i.stall_id = ?) AND i.category IN ($cin) AND si.stock > 0" . (sil_ready() ? ' AND NOT EXISTS (SELECT 1 FROM stock_item_links l WHERE l.stock_item_id = i.id)' : '') . "$oin ORDER BY " . code_order_sql() . ($lock ? ' FOR UPDATE' : ''));
    $q->execute([$stallId, ev(), $stallId]);
    $out = []; foreach ($q->fetchAll() as $r) $out[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'stock' => (int)$r['stock']];
    return $out;
}
/** the cashier gave these items [id => qty] with the order: the stall stock goes down (in the order's transaction) and the log keeps it. Nothing is shown on the order. */
function give_apply(PDO $pdo, int $stallId, int $orderId, array $cats, $raw): void {
    $want = [];
    foreach ((array)$raw as $l) { $id = (int)($l['id'] ?? 0); $n = (int)($l['qty'] ?? 0); if ($id > 0 && $n > 0 && $n <= 9999) $want[$id] = ($want[$id] ?? 0) + $n; }
    if (!$want || !og_ready()) return;
    ksort($want);
    $have = array_column(give_items($pdo, $stallId, $cats, true, array_keys($want)), null, 'id');
    $dec = $pdo->prepare('UPDATE stall_items SET stock = stock - ? WHERE item_id = ? AND stall_id = ? AND stock >= ?');
    $log = $pdo->prepare('INSERT INTO order_gives (order_id, item_id, qty) VALUES (?,?,?)');
    foreach ($want as $id => $n) {
        if (!isset($have[$id])) throw new RuntimeException(t('give.err_gone'));
        $dec->execute([$n, $id, $stallId, $n]);
        if ($dec->rowCount() !== 1) throw new RuntimeException(t('give.err_stock', ['name' => $have[$id]['name'], 'n' => $have[$id]['stock']]));
        $log->execute([$orderId, $id, $n]);
    }
}
/** a split [id => qty] made to add up to $total again (the Godown Admin changed the quantity): proportional, the rest goes to the biggest parts */
function split_scale(array $parts, int $total): array {
    $sum = array_sum($parts); if ($sum < 1 || $sum === $total) return $parts;
    $out = []; $frac = [];
    foreach ($parts as $k => $q) { $x = $q * $total / $sum; $out[$k] = (int)floor($x); $frac[$k] = $x - $out[$k]; }
    $rest = $total - array_sum($out); arsort($frac);
    foreach (array_keys($frac) as $k) { if ($rest < 1) break; $out[$k]++; $rest--; }
    return $out;
}
/** the stall received stock of a stock-only item for these items: [item_id => pieces] */
function pool_add(PDO $pdo, int $stallId, int $stockId, array $kidQty): void {
    if (!spf_ready()) return;
    $q = $pdo->prepare('INSERT INTO stall_stock_for (stall_id, stock_item_id, item_id, qty) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE qty = qty + VALUES(qty)');
    foreach ($kidQty as $kid => $n) if ((int)$n > 0) $q->execute([$stallId, $stockId, (int)$kid, (int)$n]);
}
/** an item was sold ($qty pieces on order line $orderItemId): for every stock-only item linked to it, take the pieces from the stock the stall holds FOR THIS ITEM only */
function pool_use(PDO $pdo, int $stallId, int $orderItemId, int $itemId, int $qty): void {
    if (!spf_ready() || $qty < 1) return;
    $l = $pdo->prepare('SELECT stock_item_id FROM stock_item_links WHERE item_id = ?'); $l->execute([$itemId]);
    $pool = $pdo->prepare('SELECT qty FROM stall_stock_for WHERE stall_id = ? AND stock_item_id = ? AND item_id = ? FOR UPDATE');
    $stk = $pdo->prepare('SELECT stock FROM stall_items WHERE stall_id = ? AND item_id = ? FOR UPDATE');
    $upP = $pdo->prepare('UPDATE stall_stock_for SET qty = qty - ? WHERE stall_id = ? AND stock_item_id = ? AND item_id = ?');
    $upS = $pdo->prepare('UPDATE stall_items SET stock = stock - ? WHERE stall_id = ? AND item_id = ?');
    $log = $pdo->prepare('INSERT INTO stock_item_use (order_item_id, stock_item_id, qty) VALUES (?,?,?) ON DUPLICATE KEY UPDATE qty = qty + VALUES(qty)');
    foreach ($l->fetchAll(PDO::FETCH_COLUMN) as $sid) {
        $sid = (int)$sid;
        $pool->execute([$stallId, $sid, $itemId]); $have = $pool->fetchColumn(); if ($have === false) continue;
        $stk->execute([$stallId, $sid]); $st = $stk->fetchColumn(); if ($st === false) continue;
        $c = min($qty, (int)$have, (int)$st); if ($c < 1) continue;
        $upP->execute([$c, $stallId, $sid, $itemId]); $upS->execute([$c, $stallId, $sid]); $log->execute([$orderItemId, $sid, $c]);
    }
}
/** a refund of $r pieces of an order line: the stock items it took are given back ($back = pieces that really come back) and the log shrinks with the line */
function pool_refund(PDO $pdo, int $stallId, int $orderItemId, int $itemId, int $r, int $back): void {
    if (!spf_ready() || $r < 1) return;
    $q = $pdo->prepare('SELECT stock_item_id, qty FROM stock_item_use WHERE order_item_id = ? FOR UPDATE'); $q->execute([$orderItemId]);
    foreach ($q->fetchAll() as $u) {
        $sid = (int)$u['stock_item_id']; $drop = min($r, (int)$u['qty']); $give = min($back, $drop);
        if ($give > 0) {
            $pdo->prepare('UPDATE stall_stock_for SET qty = qty + ? WHERE stall_id = ? AND stock_item_id = ? AND item_id = ?')->execute([$give, $stallId, $sid, $itemId]);
            $pdo->prepare('INSERT INTO stall_items (item_id, stall_id, stock) VALUES (?,?,?) ON DUPLICATE KEY UPDATE stock = stock + VALUES(stock)')->execute([$sid, $stallId, $give]);
        }
        if ($drop >= (int)$u['qty']) $pdo->prepare('DELETE FROM stock_item_use WHERE order_item_id = ? AND stock_item_id = ?')->execute([$orderItemId, $sid]);
        else $pdo->prepare('UPDATE stock_item_use SET qty = qty - ? WHERE order_item_id = ? AND stock_item_id = ?')->execute([$drop, $orderItemId, $sid]);
    }
}
/** the active items each stock-only item is for: stock_item_id => [ [id, name], ... ] (names A-Z) */
function stock_children(array $stockIds = []): array {
    if (!sil_ready()) return [];
    $stockIds = array_values(array_filter(array_map('intval', $stockIds)));
    $w = $stockIds ? ' AND l.stock_item_id IN (' . implode(',', $stockIds) . ')' : '';
    $q = db()->prepare('SELECT l.stock_item_id sid, i.id, i.name FROM stock_item_links l JOIN items i ON i.id = l.item_id WHERE i.event_id = ? AND i.stock_only = 0 AND i.is_active = 1' . $w . ' ORDER BY ' . code_order_sql());
    $q->execute([ev()]); $out = [];
    foreach ($q->fetchAll() as $r) $out[(int)$r['sid']][] = ['id' => (int)$r['id'], 'name' => $r['name']];
    return $out;
}
/** the split of ordered stock lines: stock_order_items.id => [ [name, qty], ... ] */
function so_for_map(array $lineIds): array {
    $lineIds = array_values(array_filter(array_map('intval', $lineIds))); if (!$lineIds || !sil_ready()) return [];
    $out = [];
    foreach (db()->query('SELECT stock_order_item_id lid, item_name, qty FROM stock_order_for WHERE stock_order_item_id IN (' . implode(',', $lineIds) . ') ORDER BY id')->fetchAll() as $r) $out[(int)$r['lid']][] = [$r['item_name'], (int)$r['qty']];
    return $out;
}
/** "For: Item 1 × 5, Item 2 × 3" under an item name ('' when there is no split) */
function so_for_html(?array $rows): string {
    if (!$rows) return '';
    return '<div class="muted small so-for">' . e(t('sf.for')) . ': ' . e(implode(', ', array_map(fn($x) => $x[0] . ' × ' . $x[1], $rows))) . '</div>';
}
/** the stock order status can be 'rejected' (upgrade.sql 82) */
function so_reject_ready(): bool {
    static $r = null;
    if ($r === null) { try { $c = db()->query("SHOW COLUMNS FROM stock_orders LIKE 'status'")->fetch(); $r = $c && stripos((string)($c['Type'] ?? ''), 'rejected') !== false; } catch (Throwable $e) { $r = false; } }
    return $r;
}
function so_req_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM stock_order_items LIKE 'req_qty'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
function sr_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW TABLES LIKE 'stock_return_items'") && schema_has("SHOW TABLES LIKE 'stock_returns'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** Damage return needs upgrade.sql section 38 (two tables + items.damage_stock) */
function dmg_price_col(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM damage_return_items LIKE 'price'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** the lines of damage requests with the unit price (the price kept with the line, else the current price of the item) and the line total: [return_id => [line rows with 'unit', 'total']] */
function dmg_lines(PDO $pdo, array $ids): array {
    $out = []; if (!$ids) return $out;
    $q = $pdo->prepare('SELECT l.*, ' . (dmg_price_col() ? 'COALESCE(l.price, i.price, 0)' : 'COALESCE(i.price, 0)') . ' AS unit FROM damage_return_items l LEFT JOIN items i ON i.id = l.item_id WHERE l.return_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY l.id');
    $q->execute(array_values($ids));
    foreach (by_code($q->fetchAll()) as $r) { $r['unit'] = (float)$r['unit']; $r['total'] = round((int)$r['qty'] * $r['unit'], 2); $out[(int)$r['return_id']][] = $r; }
    return $out;
}
function dmg_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW TABLES LIKE 'damage_returns'") && schema_has("SHOW TABLES LIKE 'damage_return_items'") && schema_has("SHOW COLUMNS FROM items LIKE 'damage_stock'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** Number of damage requests waiting for the super admin of this event */
function dmg_pending_count(): int {
    if (!dmg_ready()) return 0;
    try { return (int)db()->query("SELECT COUNT(*) FROM damage_returns d JOIN stalls s ON s.id = d.stall_id WHERE d.status = 'pending' AND s.event_id = " . ev())->fetchColumn(); } catch (Throwable $e) { return 0; }
}
/** Book combos (upgrade.sql section 47) */
function combo_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW TABLES LIKE 'menu_combos'") && schema_has("SHOW TABLES LIKE 'menu_combo_items'") && schema_has("SHOW COLUMNS FROM menu_combos LIKE 'pick_count'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** Book free coupons + discount columns on orders (upgrade.sql section 48) */
function fcoupon_price_col(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM free_coupons LIKE 'price'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
function fcoupon_links_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW TABLES LIKE 'free_coupon_items'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
function fcoupon_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW TABLES LIKE 'free_coupons'") && schema_has("SHOW TABLES LIKE 'order_coupons'") && schema_has("SHOW COLUMNS FROM order_items LIKE 'combo_name'") && schema_has("SHOW COLUMNS FROM order_items LIKE 'discount_pct'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** Book section with everything installed: the Coupon Cashier sells with discounts, combos and free coupons */
function book_sale_on(): bool { return is_book() && disc_ready() && combo_ready() && fcoupon_ready(); }
/** free coupons of the current event: [id => name]; $onlyActive = the ones a cashier may give */
function free_coupons(bool $onlyActive = false): array {
    if (!fcoupon_ready()) return [];
    $st = db()->prepare('SELECT id, name FROM free_coupons WHERE event_id = ?' . ($onlyActive ? ' AND is_active = 1' : '') . ' ORDER BY sort_order, id'); $st->execute([ev()]);
    return array_column($st->fetchAll(), 'name', 'id');
}
/** free coupons given in a period: [ ['name','n'] ] (Book stall report). Business days from..to, orders of the given stalls. */
function free_coupon_report(PDO $pdo, array $stallIds, string $from, string $to): array {
    $stallIds = array_values(array_filter(array_map('intval', $stallIds))); if (!$stallIds || !fcoupon_ready()) return [];
    $H = (int)DAY_ROLLOVER_HOUR;
    $q = $pdo->prepare('SELECT c.coupon_name AS name, COUNT(*) AS n FROM order_coupons c JOIN orders o ON o.id = c.order_id WHERE o.stall_id IN (' . implode(',', $stallIds) . ") AND o.created_at >= DATE_ADD(?, INTERVAL $H HOUR) AND o.created_at < DATE_ADD(?, INTERVAL " . (24 + $H) . ' HOUR) GROUP BY c.coupon_name ORDER BY n DESC, c.coupon_name');
    $q->execute([$from, $to]); return $q->fetchAll();
}
function render_free_coupons(array $rows): void {
    if (!$rows) { if (function_exists('is_book') && is_book() && fcoupon_ready()) echo '<section class="card"><h2>🎟️ ' . e(t('fc.report')) . '</h2><p class="empty">' . e(t('fc.none_given')) . '</p></section>'; return; }   // Book: the card is always there
    echo '<section class="card"><h2>🎟️ ' . e(t('fc.report')) . '</h2><table class="rtable"><thead><tr><th>' . e(t('fc.f_name')) . '</th><th class="r">' . e(t('fc.count')) . '</th></tr></thead><tbody>';
    $tot = 0; foreach ($rows as $r) { $tot += (int)$r['n']; echo '<tr><td>' . e($r['name']) . '</td><td class="r">' . (int)$r['n'] . '</td></tr>'; }
    echo '</tbody><tfoot><tr><td><b>' . e(t('common.total')) . '</b></td><td class="r"><b>' . $tot . '</b></td></tr></tfoot></table></section>';
}
/** price of one piece after the item discount */
/** Book: the amount of a whole cart is always full rupees: 120.50 -> 121.00 (.50 and more goes up, less goes down). $lines: the lines of the cart, each with 'unit' (price of one piece), 'q' and 'disc'.
 *  The difference is put on the price of ONE piece (a line of several pieces gives one piece to a line of its own), so the order total, the cash and every report - all made from the lines - show the same rounded amount. */
function cart_round(array $lines, int $stallId = 0): array {
    if ($stallId > 0 && ctry_alt($stallId)) return $lines;   // a stall of another country: cents are normal there, nothing is rounded
    $sum = round(array_sum(array_map(fn($L) => $L['q'] * $L['unit'], $lines)), 2); $diff = round(floor($sum + 0.5) - $sum, 2);
    if (abs($diff) < 0.005) return $lines;
    $best = null; $score = -1;   // best: a discounted piece whose own price has paise, alone in its line
    foreach ($lines as $k => $L) {
        if ($L['unit'] + $diff < 0) continue;
        $s = ($L['disc'] > 0 ? 4 : 0) + (abs($L['unit'] - round($L['unit'])) > 0.004 ? 2 : 0) + ((int)$L['q'] === 1 ? 1 : 0);
        if ($s > $score) { $score = $s; $best = $k; }
    }
    if ($best === null) return $lines;
    $one = $lines[$best]; $one['q'] = 1; $one['unit'] = round($one['unit'] + $diff, 2); $out = [];
    foreach ($lines as $k => $L) { if ($k !== $best) { $out[] = $L; continue; } if ($L['q'] > 1) { $L['q']--; $out[] = $L; } $out[] = $one; }
    return $out;
}
function disc_price(float $price, float $pct): float { return round($price * (1 - max(0, min(100, $pct)) / 100), 2); }
/** the combos a cashier can sell today: today's menu of the category, with the sale price of each item (item discount is NOT added inside a combo) */
function today_combos(string $cat): array {
    $m = today_menu_id($cat); if ($m < 1) return [];
    $cs = combos_of([$m])[$m] ?? [];
    if (!combo_limit_ready()) return $cs;
    // pieces of each limited item already sold INSIDE this combo: left = limit - sold.
    // The limit is for the WHOLE menu (a date-range menu = all its days together), not per day. Orders of all stalls / cashiers of the event count.
    $H = (int)DAY_ROLLOVER_HOUR; $d1 = $d2 = sale_day();
    if (menu_range_ready()) {
        $g = db()->prepare('SELECT range_id FROM menus WHERE id = ?'); $g->execute([$m]); $rid = (int)$g->fetchColumn();
        if ($rid > 0) { $g = db()->prepare('SELECT MIN(menu_date), MAX(menu_date) FROM menus WHERE range_id = ? AND event_id = ? AND category = ?'); $g->execute([$rid, ev(), $cat]); $row = $g->fetch(PDO::FETCH_NUM); if ($row && $row[0]) { $d1 = $row[0]; $d2 = $row[1]; } }
    }
    $q = db()->prepare("SELECT COALESCE(SUM(oi.qty), 0) FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE oi.item_id = ? AND oi.combo_name = ? AND o.event_id = ? AND o.created_at >= DATE_ADD(?, INTERVAL $H HOUR) AND o.created_at < DATE_ADD(?, INTERVAL " . (24 + $H) . ' HOUR)');
    foreach ($cs as $ci => $c) foreach ($c['items'] as $xi => $x) {
        $cs[$ci]['items'][$xi]['left'] = null;
        if ($x['limit'] === null) continue;
        $q->execute([$x['item_id'], $c['name'], ev(), $d1, $d2]); $cs[$ci]['items'][$xi]['left'] = max(0, (int)$x['limit'] - (int)$q->fetchColumn());
    }
    return $cs;
}
/** pieces of an item that may still go INSIDE a combo (the rest is sold at the item's own discount) */
function combo_cap(array $x, int $q): int { return isset($x['left']) ? min($q, (int)$x['left']) : $q; }
/** Book combo = a GROUP of menu items + "pick N": any N pieces of the group (one item N times, or different items) make one combo at the group discount %.
 *  menu_id => [ ['id','name','disc','pick','items'=>[[item_id,name,price]]], ... ] */
function combo_limit_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = combo_ready() && schema_has("SHOW COLUMNS FROM menu_combo_items LIKE 'qty_limit'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** compulsory items of a combo (upgrade.sql section 79) */
function combo_req_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = combo_ready() && schema_has("SHOW COLUMNS FROM menu_combos LIKE 'all_required'") && schema_has("SHOW COLUMNS FROM menu_combo_items LIKE 'required'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** the item sequence of a combo (the order in which the Super Admin ticked the items) needs upgrade.sql section 84 */
function combo_seq_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = combo_ready() && schema_has("SHOW COLUMNS FROM menu_combo_items LIKE 'sort_order'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** the "Select all button: Yes / No" of a combo needs upgrade.sql section 86 */
function combo_selall_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = combo_ready() && schema_has("SHOW COLUMNS FROM menu_combos LIKE 'select_all'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
function combos_of(array $menuIds): array {
    $menuIds = array_values(array_filter(array_map('intval', $menuIds))); if (!$menuIds || !combo_ready()) return [];
    $in = implode(',', $menuIds); $out = []; $by = [];
    foreach (db()->query("SELECT id, menu_id, name, discount_pct, pick_count" . (combo_req_ready() ? ', all_required' : ', 0 AS all_required') . (combo_selall_ready() ? ', select_all' : ', 0 AS select_all') . " FROM menu_combos WHERE menu_id IN ($in) ORDER BY menu_id, sort_order, id")->fetchAll() as $c) { $by[(int)$c['id']] = (int)$c['menu_id']; $out[(int)$c['menu_id']][(int)$c['id']] = ['id' => (int)$c['id'], 'name' => $c['name'], 'disc' => (float)$c['discount_pct'], 'pick' => max(2, (int)$c['pick_count']), 'allreq' => (int)$c['all_required'] === 1, 'selall' => (int)$c['select_all'] === 1, 'items' => []]; }
    if ($by) {
        $q = db()->query('SELECT x.combo_id, x.item_id, i.name, ' . ctry_price_sql(menu_ctx_stall()) . ' AS price' . (combo_limit_ready() ? ', x.qty_limit' : ', NULL AS qty_limit') . (combo_req_ready() ? ', x.required' : ', 0 AS required') . ' FROM menu_combo_items x JOIN items i ON i.id = x.item_id JOIN menu_combos c ON c.id = x.combo_id LEFT JOIN menu_items mi ON mi.menu_id = c.menu_id AND mi.item_id = x.item_id WHERE x.combo_id IN (' . implode(',', array_keys($by)) . ') ORDER BY x.combo_id' . (combo_seq_ready() ? ', x.sort_order' : '') . ', mi.sort_order, i.name');   // the ticked sequence; a combo saved before section 84 has none: the sequence of the menu
        foreach ($q->fetchAll() as $r) { $m = $by[(int)$r['combo_id']]; $out[$m][(int)$r['combo_id']]['items'][] = ['item_id' => (int)$r['item_id'], 'name' => $r['name'], 'price' => (float)$r['price'], 'limit' => $r['qty_limit'] === null ? null : (int)$r['qty_limit'], 'req' => (int)$r['required'] === 1 || $out[$m][(int)$r['combo_id']]['allreq']]; }   // req = compulsory in this combo (the combo's own tick or the item's tick)
    }
    foreach ($out as $m => $list) $out[$m] = array_values($list);
    return $out;
}
/** Which pieces of a group go OUT of the combos. $pieces = item_id => qty, $price = item_id => list price, $pick = N, $mode = high|medium|low (Settings > Free coupon).
 *  g pieces make floor(g / N) combos; the g mod N leftover pieces are chosen by price: high = the dearest, low = the cheapest, medium = the middle ones.
 *  Returns [item_id => pieces INSIDE a combo]. (assets/user.js has the same algorithm - keep both equal) */
function combo_split(array $pieces, array $price, int $pick, string $mode, array $req = []): array {
    ksort($pieces);
    $req = array_values(array_unique(array_map('intval', $req)));
    $k = null; $in = [];
    if ($req) {   // compulsory items: a combo is formed only when EVERY compulsory item is in the cart; each combo takes one piece of each of them
        $k = $pick > 0 ? intdiv(array_sum($pieces), $pick) : 0;
        if (count($req) > $pick) $k = 0;
        foreach ($req as $rid) $k = min($k, (int)($pieces[$rid] ?? 0));
        if ($k < 1) return [];
        foreach ($req as $rid) { $in[$rid] = $k; $pieces[$rid] -= $k; }
    }
    $list = []; $n = 0;
    foreach ($pieces as $id => $q) for ($c = 0; $c < $q; $c++) $list[] = ['id' => (int)$id, 'p' => (float)($price[$id] ?? 0), 'n' => $n++];
    $g = count($list);
    $take = $k === null ? $g - ($pick > 0 ? $g % $pick : 0) : $k * $pick - $k * count($req);   // pieces that go inside
    $r = $g - $take;   // leftover pieces (sold outside)
    usort($list, fn($a, $b) => $b['p'] <=> $a['p'] ?: $a['n'] <=> $b['n']);   // dearest first
    $start = $mode === 'high' ? 0 : ($mode === 'medium' ? intdiv($g - $r, 2) : $g - $r);
    foreach ($list as $c => $x) { if ($c >= $start && $c < $start + $r) continue; $in[$x['id']] = ($in[$x['id']] ?? 0) + 1; }
    return $in;
}
/** An item may be in SEVERAL combos. The combos are served one after the other (in the order of the menu): every combo takes its pieces from what is still left in the cart.
 *  $combos = today's combos, $want = item_id => qty in the cart. Returns gid => [item_id => pieces INSIDE that combo]. (assets/user.js + assets/barcode.js have the same algorithm) */
function combo_alloc(array $combos, array $want, string $mode): array {
    $rem = $want; $out = [];
    foreach ($combos as $gr) {
        $pcs = []; $pr = []; $req = [];
        foreach ($gr['items'] as $x) { $pcs[$x['item_id']] = isset($rem[$x['item_id']]) ? combo_cap($x, (int)$rem[$x['item_id']]) : 0; $pr[$x['item_id']] = $x['price']; if (!empty($x['req'])) $req[] = $x['item_id']; }
        $in = combo_split($pcs, $pr, (int)$gr['pick'], $mode, $req);
        foreach ($in as $id => $q) $rem[$id] -= $q;
        $out[$gr['id']] = $in;
    }
    return $out;
}
/** Gujarati / Hindi / Arabic-Indic / full-width digits -> 0-9 (a phone keyboard in Gujarati may type ૩૨ instead of 32) */
function digits_ascii(string $s): string {
    $map = [];
    foreach ([0x0AE6, 0x0966, 0x0660, 0xFF10] as $base) for ($i = 0; $i < 10; $i++) $map[mb_chr($base + $i, 'UTF-8')] = (string)$i;
    return strtr($s, $map);
}
function combo_left_mode(): string { $v = setting_get('combo_left', 'low'); return in_array($v, ['high', 'medium', 'low'], true) ? $v : 'low'; }
/** items.discount_pct (Book stall items, upgrade.sql section 46) */
function disc_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM items LIKE 'discount_pct'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** Direct collection edit requests need upgrade.sql section 43 */
function dcr_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW TABLES LIKE 'direct_edit_requests'") && schema_has("SHOW COLUMNS FROM direct_edit_requests LIKE 'kind'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
function dcr_pending_count(): int {
    if (!dcr_ready()) return 0;
    try { return (int)db()->query("SELECT COUNT(*) FROM direct_edit_requests d JOIN stalls s ON s.id = d.stall_id WHERE d.status = 'pending' AND s.event_id = " . ev())->fetchColumn(); } catch (Throwable $e) { return 0; }
}
/** Bhet needs upgrade.sql section 39 (two tables) */
function bhet_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW TABLES LIKE 'bhet_records'") && schema_has("SHOW TABLES LIKE 'bhet_items'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** Godown Bhet (upgrade.sql section 62): the same as the stall Bhet but given from the godown stock */
function gbhet_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW TABLES LIKE 'godown_bhet_records'") && schema_has("SHOW TABLES LIKE 'godown_bhet_items'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
function gbhet_send_photo(int $id): void {
    $q = db()->prepare('SELECT photo FROM godown_bhet_records WHERE id = ? AND event_id = ?'); $q->execute([$id, ev()]); $f = (string)$q->fetchColumn(); $path = bhet_dir() . '/' . $f;
    if (!preg_match('/^[a-f0-9]{24}\.jpg$/', $f) || !is_file($path)) { http_response_code(404); exit; }
    header('Content-Type: image/jpeg'); header('Content-Length: ' . filesize($path)); header('Cache-Control: private, max-age=86400'); header('X-Content-Type-Options: nosniff');
    readfile($path); exit;
}
function bhet_dir(): string { return __DIR__ . '/../uploads/bhet'; }
/** Checks + stores a Bhet photo (jpeg/png/webp, max 12 MB). Re-saved as a JPEG of max 1400 px when GD exists. Returns the file name or null. */
function bhet_save_photo(array $f): ?string {
    if (($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'] ?? '') || ($f['size'] ?? 0) < 1 || $f['size'] > 12 * 1048576) return null;
    $info = @getimagesize($f['tmp_name']);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) return null;
    if (!is_dir(bhet_dir()) && !@mkdir(bhet_dir(), 0755, true)) return null;
    $name = bin2hex(random_bytes(12)) . '.jpg'; $dest = bhet_dir() . '/' . $name;
    if (function_exists('imagecreatefromjpeg')) {
        $src = $info[2] === IMAGETYPE_JPEG ? @imagecreatefromjpeg($f['tmp_name']) : ($info[2] === IMAGETYPE_PNG ? @imagecreatefrompng($f['tmp_name']) : @imagecreatefromwebp($f['tmp_name']));
        if ($src) {
            if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {   // phone photos: keep the upright direction
                $ex = @exif_read_data($f['tmp_name']); $o = (int)($ex['Orientation'] ?? 1);
                $ang = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0; if ($ang) { $rot = imagerotate($src, $ang, 0); if ($rot) { imagedestroy($src); $src = $rot; } }
            }
            $w = imagesx($src); $h = imagesy($src); $k = min(1, 1400 / max($w, $h));
            $nw = max(1, (int)round($w * $k)); $nh = max(1, (int)round($h * $k));
            $dst = imagecreatetruecolor($nw, $nh); imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
            $ok = imagejpeg($dst, $dest, 82); imagedestroy($src); imagedestroy($dst);
            return $ok ? $name : null;
        }
    }
    return @move_uploaded_file($f['tmp_name'], $dest) ? $name : null;
}
/** Sends a Bhet photo to a logged-in viewer. $stallId = limit to one stall (stall admin), null = every stall of the current event (super admin). */
function bhet_send_photo(int $id, ?int $stallId): void {
    $q = db()->prepare('SELECT r.photo FROM bhet_records r JOIN stalls s ON s.id = r.stall_id WHERE r.id = ? AND s.event_id = ?' . ($stallId ? ' AND r.stall_id = ' . (int)$stallId : ''));
    $q->execute([$id, ev()]); $f = (string)$q->fetchColumn(); $path = bhet_dir() . '/' . $f;
    if (!preg_match('/^[a-f0-9]{24}\.jpg$/', $f) || !is_file($path)) { http_response_code(404); exit; }
    header('Content-Type: image/jpeg'); header('Content-Length: ' . filesize($path)); header('Cache-Control: private, max-age=86400'); header('X-Content-Type-Options: nosniff');
    readfile($path); exit;
}
/** items.stock_prediction (upgrade.sql section 40): the super admin's own prediction of the stock needed; shown only on the Items page, used by nothing else */
function pred_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM items LIKE 'stock_prediction'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** menus.range_id (upgrade.sql section 42): the days made together with a date range share one id and show as one card */
function menu_range_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM menus LIKE 'range_id'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** ids of the menu $mid and (when it belongs to a date range) of every day of that range that is still $today or later */
function menu_group_ids(int $mid, string $cat, string $today): array {
    if (!menu_range_ready()) return [$mid];
    $q = db()->prepare('SELECT range_id FROM menus WHERE id = ? AND event_id = ? AND category = ?'); $q->execute([$mid, ev(), $cat]); $g = (int)$q->fetchColumn();
    if ($g < 1) return [$mid];
    $q = db()->prepare('SELECT id FROM menus WHERE range_id = ? AND event_id = ? AND category = ? AND menu_date >= ? ORDER BY menu_date'); $q->execute([$g, ev(), $cat, $today]);
    $ids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)); return $ids ?: [$mid];
}
/** Removing an item from a menu (edit / delete) while paid packets of it are still waiting for delivery would leave them with no Serving who can deliver them.
 *  Returns [item name, waiting packets] of the first item that would be stranded, or null. $keep = the item ids that stay in the menu(s). */
function menu_removal_block(array $menuIds, array $keep): ?array {
    if (!$menuIds) return null;
    $pdo = db(); $in = implode(',', array_map('intval', $menuIds));
    $rows = $pdo->query("SELECT m.menu_date, mi.item_id, i.name FROM menu_items mi JOIN menus m ON m.id = mi.menu_id JOIN items i ON i.id = mi.item_id WHERE mi.menu_id IN ($in)")->fetchAll();
    $q = $pdo->prepare('SELECT COALESCE(SUM(oi.qty - oi.delivered_qty), 0) FROM order_items oi JOIN orders o ON o.id = oi.order_id JOIN stalls s ON s.id = o.stall_id WHERE s.event_id = ? AND oi.item_id = ? AND oi.delivered_qty < oi.qty' . suspect_not_sql('o') . ' AND ' . biz_day_sql('o.created_at') . ' = ?');
    foreach ($rows as $r) {
        if (in_array((int)$r['item_id'], array_map('intval', $keep), true)) continue;
        $q->execute([ev(), (int)$r['item_id'], $r['menu_date']]); $n = (int)$q->fetchColumn();
        if ($n > 0) return [(string)$r['name'], $n];
    }
    return null;
}
function isbn_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM items LIKE 'isbn'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
function barcode_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM items LIKE 'barcode'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
