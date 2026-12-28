<?php
/** Item filter of the stall report (super admin / stall admin): for ONE item, per stall - stock given from the godown (first assign + dispatched stock orders) and the sale (delivered qty + amount) in the period. */
function item_options(PDO $pdo, string $cat = ''): array {
    $c = $cat !== '' ? ' AND category IN (' . implode(',', array_map([$pdo, 'quote'], explode(',', $cat))) . ')' : '';
    return $pdo->query('SELECT id, name, category FROM items WHERE event_id = ' . ev() . ' AND is_active = 1' . $c . ' ORDER BY ' . code_order_sql(''))->fetchAll();
}
function item_pick(PDO $pdo, $raw): ?array {
    $id = (int)$raw; if ($id <= 0) return null;
    $q = $pdo->prepare('SELECT id, name, price, warehouse_stock FROM items WHERE id = ? AND event_id = ?'); $q->execute([$id, ev()]);
    return $q->fetch() ?: null;
}
function item_filter_field(array $opts, int $sel, string $src = 'orders', string $ct = 'all', array $combos = []): string {
    $h = '<label class="field"><span>' . e(t('if.item')) . '</span><select name="item"><option value="">' . e(t('if.all_items')) . '</option>';
    foreach ($opts as $o) $h .= '<option value="' . (int)$o['id'] . '"' . ((int)$o['id'] === $sel ? ' selected' : '') . '>' . e($o['name']) . '</option>';
    return $h . '</select></label><label class="field"><span>' . e(t('if.show')) . '</span><select name="src"><option value="orders"' . ($src === 'godown' ? '' : ' selected') . '>' . e(t('if.show_orders')) . '</option><option value="godown"' . ($src === 'godown' ? ' selected' : '') . '>' . e(t('if.show_godown')) . '</option></select></label>' . (function_exists('is_book') && is_book() ? '<label class="field"><span>' . e(t('ct.label')) . '</span><select name="ctype"><option value="all"' . ($ct === 'all' ? ' selected' : '') . '>' . e(t('ct.all')) . '</option><option value="split"' . ($ct === 'split' ? ' selected' : '') . '>' . e(t('ct.split')) . '</option><option value="combo"' . ($ct === 'combo' ? ' selected' : '') . '>' . e(t('ct.in_combo')) . '</option>' . implode('', array_map(fn($n) => '<option value="' . e('c:' . $n) . '"' . (strncmp($ct, 'c:', 2) === 0 && matrix_ckey(substr($ct, 2)) === matrix_ckey($n) ? ' selected' : '') . '>🎁 ' . e($n) . '</option>', $combos)) . '<option value="nocombo"' . ($ct === 'nocombo' ? ' selected' : '') . '>' . e(t('ct.no_combo')) . '</option></select></label>' : '') . "\n";
}
