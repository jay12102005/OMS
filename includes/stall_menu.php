<?php
/**
 * Stall Admin makes the menu of HIS OWN stall (Settings > Menu time > Menu permission ON and his stall is ticked).
 * The form is the Super Admin's own menu form (stall/items.php) opened in "stall mode": only the menu part, only his stall, only the items the Super Admin made;
 * stock stays with the Super Admin. A stall menu is a menus row with stall_id = his stall (Super Admin's menu = stall_id 0).
 * A stall that has its OWN menu for a day uses it; every other stall uses the Super Admin's menu (today_menu_id).
 * Rule: for a day + category EITHER the Super Admin made the menu for the stall OR the stall made it - never both.
 */
require_once __DIR__ . '/items.php';

function smk_can(array $me): bool { return ($me['role'] ?? '') === 'stall_admin' && smk_stall_ok((int)($me['stall_id'] ?? 0)); }

/**
 * Is this day closed for the one who wants to make the menu? Returns [lang key, params] or null.
 * $msid > 0 = a stall admin (his stall): blocked when the Super Admin's menu of that day already covers his stall.
 * $msid = 0 = the Super Admin: blocked when a stall made its own menu that day (a category without Serving: any stall menu; otherwise a stall of the picked Serving).
 */
function smk_day_blocked(string $cat, string $date, int $msid, bool $noSell, array $sellerIds = []): ?array {
    if (!menu_stall_ready()) return null;
    $pdo = db(); $p = ['date' => date('d-m-Y', strtotime($date))];
    if ($msid > 0) {
        if (dn_on($msid)) return null;   // a stall with an Order person has no Serving, so the Super Admin's menu never picks it: its own menu is used when it makes one
        if ($noSell) { $q = $pdo->prepare('SELECT 1 FROM menus WHERE event_id = ? AND category = ? AND menu_date = ? AND stall_id = 0 LIMIT 1'); $q->execute([ev(), $cat, $date]); }
        else { $q = $pdo->prepare('SELECT 1 FROM menus m JOIN menu_item_sellers s ON s.menu_id = m.id JOIN users u ON u.id = s.seller_id AND u.stall_id = ? WHERE m.event_id = ? AND m.category = ? AND m.menu_date = ? AND m.stall_id = 0 LIMIT 1'); $q->execute([$msid, ev(), $cat, $date]); }
        return $q->fetchColumn() ? ['smk.err_super', $p] : null;
    }
    if ($noSell) {
        $q = $pdo->prepare('SELECT 1 FROM menus WHERE event_id = ? AND category = ? AND menu_date = ? AND stall_id > 0 LIMIT 1'); $q->execute([ev(), $cat, $date]);
        return $q->fetchColumn() ? ['smk.err_stall_day', $p] : null;
    }
    $ids = array_values(array_filter(array_map('intval', $sellerIds))); if (!$ids) return null;
    $q = $pdo->prepare('SELECT s.name FROM menus m JOIN stalls s ON s.id = m.stall_id WHERE m.event_id = ? AND m.category = ? AND m.menu_date = ? AND m.stall_id > 0 AND m.stall_id IN (SELECT stall_id FROM users WHERE id IN (' . implode(',', $ids) . ')) LIMIT 1');
    $q->execute([ev(), $cat, $date]); $n = $q->fetchColumn();
    return $n !== false ? ['smk.err_stall_own', $p + ['stall' => (string)$n]] : null;
}

/** card on the stall admin's Menu page: the way to the "Make menu" page */
function smk_link_card(array $me): void {
    if (!smk_can($me)) return;
    echo '<section class="card smk-link"><div><b>📝 ' . e(t('smk.title')) . '</b><p class="muted small">' . e(t('smk.link_hint')) . '</p></div><a class="btn btn-primary" href="' . e(url('stall/items.php')) . '">' . e(t('smk.open')) . '</a></section>';
}
