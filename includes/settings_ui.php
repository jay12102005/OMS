<?php
/** Small helpers for the super admin Settings pages (hub + 3 sub pages) */
const SETTINGS_PAGES = [
    'cash'     => ['super/settings_cash.php',     'set.cash',     '💰', 'set.cash_desc'],
    'cats'     => ['super/settings_cats.php',     'set.cats',     '🗂️', 'set.cats_desc'],
    'password' => ['super/settings_password.php', 'set.password', '🔒', 'set.password_desc'],
    'menu'     => ['super/settings_menu.php',     'set.menu',     '🍽️', 'set.menu_desc'],
    'multi'    => ['super/settings_multi.php',    'set.multi',    '🔁', 'set.multi_desc'],
    'gdr'      => ['super/settings_gdr.php',      'set.gdr',      '↩️', 'set.gdr_desc'],
    'country'  => ['super/settings_country.php',  'set.country',  '🌍', 'set.country_desc'],
    'excel'    => ['super/settings_excel.php',    'set.excel',    '📊', 'set.excel_desc'],
    'other'    => ['super/settings_other.php',    'set.other',    '🧩', 'set.other_desc'],
];
/** the settings pages of the current section (Book also has Free coupon) */
function settings_pages(): array {
    $p = SETTINGS_PAGES;
    if (is_book()) $p['coupon'] = ['super/settings_coupon.php', 'set.coupon', '🎟️', 'set.coupon_desc'];
    return $p;
}
/** Tab bar at the top of every settings sub page ($active = key of SETTINGS_PAGES, '' = the hub) */
function settings_tabs(string $active): void {
    echo '<nav class="set-tabs"><a href="' . e(url('super/settings.php')) . '" class="' . ($active === '' ? 'on' : '') . '">⚙️ ' . e(t('nav.settings')) . '</a>';
    foreach (settings_pages() as $k => [$file, $label, $icon]) echo '<a href="' . e(url($file)) . '" class="' . ($active === $k ? 'on' : '') . '">' . $icon . ' ' . e(t($label)) . '</a>';
    echo '</nav>';
}
/** Hour options 0..23 as "12 AM (midnight)", "1 AM", ... for the <select> (same labels in every language) */
function hour_label_en(int $h): string { $h12 = $h % 12 === 0 ? 12 : $h % 12; return $h12 . ($h < 12 ? ' AM' : ' PM') . ($h === 0 ? ' (midnight)' : ($h === 12 ? ' (noon)' : '')); }
