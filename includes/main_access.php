<?php
/** Staff of the main admin: extra logins in main_admins with a list of allowed pages (perms). The owner (is_owner = 1, the original main admin) can do everything.
 *  A staff member can open every event, but inside it only the pages that were ticked for him. Without upgrade.sql section 30 every main login is an owner. */

/** page permission => label key. 'ev_manage' = create / rename / activate events (main panel), the others = pages of the super admin menu */
const MAIN_PERMS = [
    'ev_manage' => 'mp.ev_manage', 'dash' => 'nav.dashboard', 'recipe' => 'nav.recipe', 'stalls' => 'nav.stalls', 'items' => 'nav.items', 'stockitems' => 'nav.stock_items', 'dmg' => 'dmg.menu', 'dcr' => 'dcr.menu', 'bhet' => 'gs.records', 'users' => 'nav.users',
    'orders' => 'nav.stall_report', 'cashrep' => 'nav.cash_report', 'tally' => 'nav.tally', 'fundrep' => 'nav.fund_report', 'predrep' => 'prd.menu', 'plrep' => 'pl.menu', 'gdrrep' => 'gdr.menu', 'stockan' => 'msr.menu_sa', 'settings' => 'nav.settings',
    'stock' => 'mp.stock', 'usercash' => 'mp.usercash', 'stallusers' => 'mp.stallusers',
];
/** script (relative to the project folder) => permission */
const MAIN_PAGE_PERM = [
    'super/index.php' => 'dash', 'super/recipe.php' => 'recipe', 'super/stalls.php' => 'stalls', 'stall/items.php' => 'items', 'super/stock_items.php' => 'stockitems', 'super/damage.php' => 'dmg', 'super/direct_approvals.php' => 'dcr', 'super/bhet.php' => 'bhet', 'super/gbhet.php' => 'bhet', 'super/pos_records.php' => 'bhet', 'super/use_records.php' => 'bhet', 'super/material_records.php' => 'bhet', 'super/users.php' => 'users',
    'stall/orders.php' => 'orders', 'stall/export.php' => 'orders', 'stall/matrix_export.php' => 'orders', 'cash/report.php' => 'cashrep', 'super/tally.php' => 'tally', 'super/fund_report.php' => 'fundrep', 'super/prediction_report.php' => 'predrep', 'super/pl_report.php' => 'plrep', 'super/pl_export.php' => 'plrep',
    'super/settings.php' => 'settings', 'super/settings_password.php' => 'settings', 'super/settings_cats.php' => 'settings', 'super/settings_menu.php' => 'settings',
    'super/settings_multi.php' => 'settings', 'super/settings_gdr.php' => 'settings', 'super/settings_other.php' => 'settings', 'super/settings_country.php' => 'settings', 'super/settings_excel.php' => 'settings', 'super/sale_price.php' => 'settings', 'super/gdr_report.php' => 'gdrrep', 'super/stock_analysis.php' => 'stockan', 'super/settings_coupon.php' => 'settings', 'super/settings_cash.php' => 'settings',
    'stall/stock.php' => 'stock', 'stall/stock_return.php' => 'stock', 'stall/user_cash.php' => 'usercash', 'stall/direct.php' => 'usercash', 'stall/users.php' => 'stallusers',
];
/** first page of a super admin menu that a staff member may open (the page he lands on after opening an event) */
const MAIN_LANDING = ['dash' => 'super/index.php', 'recipe' => 'super/recipe.php', 'stalls' => 'super/stalls.php', 'items' => 'stall/items.php', 'stockitems' => 'super/stock_items.php', 'users' => 'super/users.php',
    'orders' => 'stall/orders.php', 'cashrep' => 'cash/report.php', 'tally' => 'super/tally.php', 'fundrep' => 'super/fund_report.php', 'predrep' => 'super/prediction_report.php', 'plrep' => 'super/pl_report.php', 'stockan' => 'super/stock_analysis.php', 'settings' => 'super/settings.php', 'stock' => 'stall/stock.php', 'usercash' => 'stall/user_cash.php', 'stallusers' => 'stall/users.php'];

function main_staff_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM main_admins LIKE 'perms'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
function main_book_perms_ready(): bool {
    static $r = null;
    if ($r === null) { try { $r = schema_has("SHOW COLUMNS FROM main_admins LIKE 'perms_book'"); } catch (Throwable $e) { $r = false; } }
    return $r;
}
/** Rights of the logged-in main login, read from the DB on every request (a change by the owner works at once).
 *  perms = pages for the FOOD stall section, perms_book = pages for the BOOK stall section (not set = the same as the food pages). */
function main_ctx(): array {
    static $c = null; static $for = null;
    $id = (int)($_SESSION['main']['id'] ?? 0);
    if ($c !== null && $for === $id) return $c;
    $for = $id; $c = ['owner' => true, 'perms' => [], 'perms_book' => [], 'active' => true];
    if ($id && main_staff_ready()) {
        try {
            $q = db()->prepare('SELECT is_owner, perms, ' . (main_book_perms_ready() ? 'perms_book' : 'NULL AS perms_book') . ', is_active FROM main_admins WHERE id = ?'); $q->execute([$id]); $r = $q->fetch();
            if (!$r) $c['active'] = false;
            else { $f = array_values(array_filter(explode(',', (string)$r['perms']))); $c = ['owner' => (int)$r['is_owner'] === 1, 'perms' => $f, 'perms_book' => $r['perms_book'] === null ? $f : array_values(array_filter(explode(',', (string)$r['perms_book']))), 'active' => (int)$r['is_active'] === 1]; }
        } catch (Throwable $e) {}
    }
    return $c;
}
/** the sections ('food', 'book') a main login may work in (the owner: both) */
function main_sections_allowed(): array {
    $c = main_ctx(); if ($c['owner']) return ['food', 'book'];
    $out = [];
    if (array_diff($c['perms'], ['ev_manage'])) $out[] = 'food';
    if ($c['perms_book']) $out[] = 'book';
    return $out ?: ['food'];
}
/** the page rights that count right now: the Book list while he works in the Book section of an event, else the Food list */
function main_perm_list(): array {
    $c = main_ctx();
    if (!empty($_SESSION['main_ev']) && section_ready() && is_book()) return $c['perms_book'];
    return $c['perms'];
}
function main_is_owner(): bool { return main_ctx()['owner']; }
function main_has(string $perm): bool { $c = main_ctx(); return $c['owner'] || in_array($perm, main_perm_list(), true); }
/** For pages inside an event: true for everybody except a main staff member who was not given this page */
function page_can(string $perm): bool { return empty($_SESSION['main']) || empty($_SESSION['main_ev']) || main_has($perm); }
/** The page of the current request, relative to the project folder (super/stalls.php) */
function main_script_rel(): string {
    $p = str_replace('\\', '/', (string)parse_url((string)($_SERVER['SCRIPT_NAME'] ?? ''), PHP_URL_PATH));
    return ltrim(BASE !== '' && strpos($p, BASE . '/') === 0 ? substr($p, strlen(BASE)) : $p, '/');
}
function main_first_page(): string {
    foreach (MAIN_LANDING as $perm => $page) if (main_has($perm)) return $page;
    return 'main/index.php';
}
/** Called by require_login for a main login working inside an event: may he open this page? */
function main_page_allowed(): bool {
    if (main_is_owner()) return true;
    if (main_script_rel() === 'super/section.php') return true;   // the Food / Book switch (events.php limits it to the sections he has rights for)
    $perm = MAIN_PAGE_PERM[main_script_rel()] ?? null;   // a page that is not in the list is closed for staff
    return $perm !== null && main_has($perm);
}
