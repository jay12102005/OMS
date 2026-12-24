<?php
/** The data of the Cash Tally page (also used by its Excel / PDF export and by the event backup). $cat: '' = every category, ON or OFF. */
require_once __DIR__ . '/cash.php';
require_once __DIR__ . '/user_collect.php';
require_once __DIR__ . '/direct.php';
function tally_data(PDO $pdo, string $from, string $to, string $cat = ''): array {
$on = cash_role_on();   // OFF: no cash person -> the report columns are empty and the direct collection is not mixed into the users' money
$cset = $cat !== '' ? [$cat] : cat_all(); $inc = "IN ('" . implode("','", $cset) . "')";   // the categories counted below
$stalls = $pdo->query("SELECT id, name, type FROM stalls WHERE event_id = " . ev() . " ORDER BY type, id")->fetchAll();
$rep = [];   // stall => [cash, online]  = Cash Collection Report
$q = $pdo->prepare('SELECT stall_id, SUM(total) s FROM cash_entries WHERE entry_date BETWEEN ? AND ? AND category ' . $inc . ' GROUP BY stall_id'); $q->execute([$from, $to]);
foreach ($q->fetchAll() as $r) $rep[(int)$r['stall_id']]['cash'] = (float)$r['s'];
$q = $pdo->prepare('SELECT stall_id, SUM(amount) s FROM online_collections WHERE entry_date BETWEEN ? AND ?' . ($cat === '' ? '' : (online_cat_ready() ? ' AND category = ' . $pdo->quote($cat) : ' AND 1 = 0')) . ' GROUP BY stall_id'); $q->execute([$from, $to]);
foreach ($q->fetchAll() as $r) $rep[(int)$r['stall_id']]['online'] = (float)$r['s'];
$col = [];   // stall => [cash, online, n]  = collected from users
$q = $pdo->prepare('SELECT stall_id, COUNT(*) n, SUM(cash_total) cash, SUM(online_amount) online FROM user_collections WHERE entry_date BETWEEN ? AND ? AND user_id IN (SELECT id FROM users WHERE category ' . $inc . ') GROUP BY stall_id'); $q->execute([$from, $to]);
foreach ($q->fetchAll() as $r) $col[(int)$r['stall_id']] = ['cash' => (float)$r['cash'], 'online' => (float)$r['online'], 'n' => (int)$r['n']];
$self = admin_money($pdo, $from, $to, [], ' AND o.category ' . $inc);   // self orders of the stall admins: collected by themselves; suspected coupons they refunded: paid out by themselves
foreach ($self as $r) { $i = (int)$r['stall_id']; $col[$i] ??= ['cash' => 0.0, 'online' => 0.0, 'n' => 0]; $col[$i][$r['pm']] += (float)$r['s']; }
$dir = direct_totals($pdo, $from, $to);   // direct collection (categories without users): its cash joins "from users", its online joins the online line (only when all categories are shown)
if ($on) foreach ($dir as $i => $byc) { $dc = 0.0; $do = 0.0; foreach ($byc as $c => $a) { if (!in_array($c, $cset, true)) continue; $dc += $a['cash']; $do += $a['online']; }    if ($dc > 0 || $do > 0) $col[$i] = ['cash' => ($col[$i]['cash'] ?? 0) + $dc, 'online' => ($col[$i]['online'] ?? 0) + $do, 'n' => $col[$i]['n'] ?? 0]; }
$ord = [];   // stall => [cash, online]  = orders taken
$q = $pdo->prepare('SELECT o.stall_id, o.payment_method pm, SUM(o.total_amount) s FROM orders o WHERE ' . uc_order_range_sql() . ' AND o.category ' . $inc . ' AND o.stall_id IN (SELECT id FROM stalls WHERE event_id = ' . (int)ev() . ') GROUP BY o.stall_id, o.payment_method'); $q->execute([$from, $to]);
foreach ($q->fetchAll() as $r) $ord[(int)$r['stall_id']][$r['pm'] === 'online' ? 'online' : 'cash'] = (float)$r['s'];

// online money by category per stall: [stall][cat|''] => [r = cash person, c = users + direct, o = orders]
$onc = []; $rdy = online_cat_ready(); $evq = ' AND stall_id IN (SELECT id FROM stalls WHERE event_id = ' . (int)ev() . ')';
$q = $pdo->prepare('SELECT stall_id, ' . ($rdy ? "COALESCE(category, '')" : "''") . ' c, SUM(amount) s FROM online_collections WHERE entry_date BETWEEN ? AND ?' . ($cat === '' ? '' : ($rdy ? ' AND category = ' . $pdo->quote($cat) : ' AND 1 = 0')) . $evq . ' GROUP BY stall_id, c'); $q->execute([$from, $to]);
foreach ($q->fetchAll() as $r) $onc[(int)$r['stall_id']][(string)$r['c']]['r'] = (float)$r['s'];
$q = $pdo->prepare('SELECT uc.stall_id, u.category c, SUM(uc.online_amount) s FROM user_collections uc JOIN users u ON u.id = uc.user_id WHERE uc.entry_date BETWEEN ? AND ? AND u.category ' . $inc . ' GROUP BY uc.stall_id, u.category'); $q->execute([$from, $to]);
foreach ($q->fetchAll() as $r) $onc[(int)$r['stall_id']][(string)$r['c']]['c'] = (float)$r['s'];
foreach ($self as $r) if ($r['pm'] === 'online') $onc[(int)$r['stall_id']][(string)$r['category']]['c'] = ($onc[(int)$r['stall_id']][(string)$r['category']]['c'] ?? 0) + (float)$r['s'];
if ($on) foreach ($dir as $i => $byc) foreach ($byc as $c => $a) if (in_array($c, $cset, true) && $a['online'] > 0) $onc[$i][$c]['c'] = ($onc[$i][$c]['c'] ?? 0) + $a['online'];
$q = $pdo->prepare('SELECT o.stall_id, o.category c, SUM(o.total_amount) s FROM orders o WHERE ' . uc_order_range_sql() . ' AND o.category ' . $inc . ' AND o.stall_id IN (SELECT id FROM stalls WHERE event_id = ' . (int)ev() . ") AND o.payment_method = 'online' GROUP BY o.stall_id, o.category"); $q->execute([$from, $to]);
foreach ($q->fetchAll() as $r) $onc[(int)$r['stall_id']][(string)$r['c']]['o'] = (float)$r['s'];
foreach ($onc as $si => $byc) foreach ($byc as $ck => $a) {   // a stall's Scan & Delivery categories are ONE online line too (cash person's entry is stored under the group key, users / orders under their own category)
    $k = $ck === '' ? '' : cgrp_key((int)$si, (string)$ck);
    if ($k !== $ck) { foreach ($a as $f => $v) $onc[$si][$k][$f] = ($onc[$si][$k][$f] ?? 0) + $v; unset($onc[$si][$ck]); }
}
if (!$on) { $rep = []; foreach ($onc as $si => $byc) foreach ($byc as $ck => $v) { unset($onc[$si][$ck]['r']); if (!$onc[$si][$ck]) unset($onc[$si][$ck]); } }
$T = ['rc' => 0, 'ro' => 0, 'cc' => 0, 'co' => 0, 'oc' => 0, 'oo' => 0]; $lines = [];
foreach ($stalls as $s) {
    $i = (int)$s['id'];
    $l = ['s' => $s, 'rc' => $rep[$i]['cash'] ?? 0, 'ro' => $rep[$i]['online'] ?? 0, 'cc' => $col[$i]['cash'] ?? 0, 'co' => $col[$i]['online'] ?? 0, 'oc' => $ord[$i]['cash'] ?? 0, 'oo' => $ord[$i]['online'] ?? 0, 'n' => $col[$i]['n'] ?? 0, 'onc' => $onc[$i] ?? []];
    if (!array_filter([$l['rc'], $l['ro'], $l['cc'], $l['co'], $l['oc'], $l['oo']])) continue;
    foreach (['rc', 'ro', 'cc', 'co', 'oc', 'oo'] as $k) $T[$k] += $l[$k];
    $lines[] = $l;
}
// users: collected vs orders (all stalls)
$uc = uc_collected($pdo, 0, $from, $to, $cat); $uo = uc_orders($pdo, 0, $from, $to, $cat);
$uids = array_unique(array_merge(array_keys($uc), array_keys($uo)));
$urows = [];
if ($uids) {
    $q = $pdo->prepare('SELECT u.id, u.username, u.name, u.stall_id, s.name stall_name FROM users u LEFT JOIN stalls s ON s.id = u.stall_id WHERE u.id IN (' . implode(',', array_fill(0, count($uids), '?')) . ') ORDER BY u.stall_id, u.id');
    $q->execute(array_values($uids)); $urows = $q->fetchAll();
}

// ---- category-wise tally (cash): every category, ON or OFF. Cash person's report vs the money from users + direct collection of the same category ----
$cc_ = [];   // category => stall => [rc, uc, dc, oc]
$q = $pdo->prepare("SELECT stall_id, category, SUM(total) s FROM cash_entries WHERE entry_date BETWEEN ? AND ? AND category $inc AND stall_id IN (SELECT id FROM stalls WHERE event_id = " . (int)ev() . ") GROUP BY stall_id, category"); $q->execute([$from, $to]);
foreach ($q->fetchAll() as $r) $cc_[$r['category']][(int)$r['stall_id']]['rc'] = (float)$r['s'];
$q = $pdo->prepare("SELECT uc.stall_id, u.category, SUM(uc.cash_total) s FROM user_collections uc JOIN users u ON u.id = uc.user_id WHERE uc.entry_date BETWEEN ? AND ? AND u.category $inc AND uc.stall_id IN (SELECT id FROM stalls WHERE event_id = " . (int)ev() . ") GROUP BY uc.stall_id, u.category"); $q->execute([$from, $to]);
foreach ($q->fetchAll() as $r) $cc_[$r['category']][(int)$r['stall_id']]['uc'] = (float)$r['s'];
foreach ($dir as $i => $byc) foreach ($byc as $c => $a) if (in_array($c, $cset, true)) { $cc_[$c][$i]['dc'] = $a['cash']; $cc_[$c][$i]['do'] = $a['online']; }
if (online_cat_ready()) {   // online money by category: cash person vs users + direct
    $q = $pdo->prepare("SELECT stall_id, category, SUM(amount) s FROM online_collections WHERE entry_date BETWEEN ? AND ? AND category $inc AND stall_id IN (SELECT id FROM stalls WHERE event_id = " . (int)ev() . ") GROUP BY stall_id, category"); $q->execute([$from, $to]);
    foreach ($q->fetchAll() as $r) $cc_[$r['category']][(int)$r['stall_id']]['ro'] = (float)$r['s'];
}
$q = $pdo->prepare("SELECT uc.stall_id, u.category, SUM(uc.online_amount) s FROM user_collections uc JOIN users u ON u.id = uc.user_id WHERE uc.entry_date BETWEEN ? AND ? AND u.category $inc AND uc.stall_id IN (SELECT id FROM stalls WHERE event_id = " . (int)ev() . ") GROUP BY uc.stall_id, u.category"); $q->execute([$from, $to]);
foreach ($q->fetchAll() as $r) $cc_[$r['category']][(int)$r['stall_id']]['uo'] = (float)$r['s'];
foreach ($self as $r) { $k = $r['pm'] === 'online' ? 'uo' : 'uc'; $cc_[$r['category']][(int)$r['stall_id']][$k] = ($cc_[$r['category']][(int)$r['stall_id']][$k] ?? 0) + (float)$r['s']; }
$q = $pdo->prepare('SELECT o.category, o.stall_id, SUM(o.total_amount) s FROM orders o WHERE ' . uc_order_range_sql() . ' AND o.category ' . $inc . ' AND o.stall_id IN (SELECT id FROM stalls WHERE event_id = ' . (int)ev() . ') AND o.payment_method <> \'online\' GROUP BY o.category, o.stall_id'); $q->execute([$from, $to]);
foreach ($q->fetchAll() as $r) $cc_[$r['category']][(int)$r['stall_id']]['oc'] = (float)$r['s'];
if (!$on) {   // online orders by category (only the OFF layout needs them: collected vs orders)
$q = $pdo->prepare('SELECT o.category, o.stall_id, SUM(o.total_amount) s FROM orders o WHERE ' . uc_order_range_sql() . ' AND o.category ' . $inc . ' AND o.stall_id IN (SELECT id FROM stalls WHERE event_id = ' . (int)ev() . ') AND o.payment_method = \'online\' GROUP BY o.category, o.stall_id'); $q->execute([$from, $to]);
foreach ($q->fetchAll() as $r) $cc_[$r['category']][(int)$r['stall_id']]['oo'] = (float)$r['s'];
}
foreach ($cc_ as $ck => $bs) foreach ($bs as $si => $a) {   // a stall's Scan & Delivery categories are ONE line (cash entry + users + orders of all of them added together)
    $k = cgrp_key((int)$si, (string)$ck);
    if ($k !== $ck) { foreach ($a as $f => $v) $cc_[$k][$si][$f] = ($cc_[$k][$si][$f] ?? 0) + $v; unset($cc_[$ck][$si]); if (!$cc_[$ck]) unset($cc_[$ck]); }
}
if (!$on) foreach ($cc_ as $ck => $bs) { foreach ($bs as $si => $a) { unset($cc_[$ck][$si]['rc'], $cc_[$ck][$si]['ro']); if (!$cc_[$ck][$si]) unset($cc_[$ck][$si]); } if (!$cc_[$ck]) unset($cc_[$ck]); }
$sn = array_column($stalls, 'name', 'id');
    return compact('on', 'cat', 'cset', 'inc', 'stalls', 'rep', 'col', 'dir', 'ord', 'onc', 'T', 'lines', 'uc', 'uo', 'urows', 'cc_', 'sn');
}

/** Can the OFF of a category of this stall be closed? Today's cash of the stall must be collected from the Coupon Cashiers and tally: the cash person's report = the money collected,
 *  and the money collected = the orders. Returns the list of differences (empty = tally is OK). */
function cat_close_diffs(PDO $pdo, int $sid): array {
    $d = business_date(); $out = [];
    foreach (tally_data($pdo, $d, $d)['lines'] ?? [] as $l) {
        if ((int)$l['s']['id'] !== $sid) continue;
        if (cash_role_on()) {
            if (abs($l['rc'] - $l['cc']) > 0.5) $out[] = [t('dcs.rep_cash'), $l['rc'], $l['cc']];
            if (abs($l['ro'] - $l['co']) > 0.5) $out[] = [t('dcs.rep_online'), $l['ro'], $l['co']];
        }
        if (abs(($l['cc'] + $l['co']) - ($l['oc'] + $l['oo'])) > 0.5) $out[] = [t('common.total'), $l['cc'] + $l['co'], $l['oc'] + $l['oo']];
    }
    return $out;
}
