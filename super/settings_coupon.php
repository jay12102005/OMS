<?php
// Super admin (Book stall): Settings > Free coupon - the named free coupons a Coupon Cashier can give, one per combo. No stock limit.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/settings_ui.php';
require_login(['super_admin']);
$ready = fcoupon_ready();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $a = $_POST['action'] ?? ''; $id = (int)($_POST['id'] ?? 0); $pdo = db();
    $name = trim(preg_replace('/\s+/u', ' ', (string)($_POST['name'] ?? '')));
    $own = function (int $id) use ($pdo): bool { $q = $pdo->prepare('SELECT COUNT(*) FROM free_coupons WHERE id = ? AND event_id = ?'); $q->execute([$id, ev()]); return (bool)$q->fetchColumn(); };
    $dup = function (string $n, int $except) use ($pdo): bool { $q = $pdo->prepare('SELECT COUNT(*) FROM free_coupons WHERE event_id = ? AND id <> ? AND LOWER(name) = LOWER(?)'); $q->execute([ev(), $except, $n]); return (bool)$q->fetchColumn(); };
    $hasPrice = fcoupon_price_col(); $hasLinks = fcoupon_links_ready();
    $pickItems = [];   // the items ticked for the coupon (only Book items of this event)
    if ($hasLinks && !empty($_POST['items']) && is_array($_POST['items'])) {
        $want = array_values(array_unique(array_filter(array_map('intval', $_POST['items']), fn($v) => $v > 0)));
        if ($want) { $iq = $pdo->prepare('SELECT id FROM items WHERE event_id = ? AND stock_only = 0 AND id IN (' . implode(',', array_fill(0, count($want), '?')) . ')'); $iq->execute(array_merge([ev()], $want)); $pickItems = array_map('intval', $iq->fetchAll(PDO::FETCH_COLUMN)); }
    }
    $saveLinks = function (int $cid) use ($pdo, $hasLinks, $pickItems) { if (!$hasLinks || $cid < 1) return; $pdo->prepare('DELETE FROM free_coupon_items WHERE coupon_id = ?')->execute([$cid]); $ins = $pdo->prepare('INSERT INTO free_coupon_items (coupon_id, item_id) VALUES (?,?)'); foreach ($pickItems as $iid) $ins->execute([$cid, $iid]); };
    $pr = trim(str_replace(',', '.', (string)($_POST['price'] ?? ''))); $badPrice = $pr !== '' && (!is_numeric($pr) || (float)$pr < 0 || (float)$pr > 9999999);
    $priceVal = ($pr === '' || $badPrice) ? null : round((float)$pr, 2);
    try {
        if (!$ready || !is_book()) flash(t('fc.err_sql'), 'error');
        elseif ($a === 'left') { $m = (string)($_POST['mode'] ?? ''); if (in_array($m, ['high', 'medium', 'low'], true)) { setting_set('combo_left', $m); flash(t('fc.saved')); } }
        elseif ($a === 'add' || $a === 'rename') {
            if ($name === '' || str_len($name) > 60) flash(t('fc.err_name'), 'error');
            elseif ($badPrice) flash(t('fc.err_price'), 'error');
            elseif ($dup($name, $a === 'rename' ? $id : 0)) flash(t('fc.err_dup'), 'error');
            elseif ($a === 'add') { $so = (int)$pdo->query('SELECT COALESCE(MAX(sort_order),0)+1 FROM free_coupons WHERE event_id = ' . (int)ev())->fetchColumn(); $pdo->prepare('INSERT INTO free_coupons (event_id, name, sort_order' . ($hasPrice ? ', price' : '') . ') VALUES (?,?,?' . ($hasPrice ? ',?' : '') . ')')->execute(array_merge([ev(), $name, $so], $hasPrice ? [$priceVal] : [])); $saveLinks((int)$pdo->lastInsertId()); flash(t('fc.added', ['name' => $name])); }
            elseif ($own($id)) { $pdo->prepare('UPDATE free_coupons SET name = ?' . ($hasPrice ? ', price = ?' : '') . ' WHERE id = ?')->execute(array_merge([$name], $hasPrice ? [$priceVal] : [], [$id])); $saveLinks($id); flash(t('fc.renamed')); }
        } elseif ($a === 'toggle' && $own($id)) { $pdo->prepare('UPDATE free_coupons SET is_active = 1 - is_active WHERE id = ?')->execute([$id]); flash(t('fc.saved')); }
        elseif ($a === 'delete' && $own($id)) { $pdo->prepare('DELETE FROM free_coupons WHERE id = ?')->execute([$id]); flash(t('fc.deleted')); }   // coupons already given stay on the orders (their name is stored there)
    } catch (PDOException $e) { flash(t('fc.err_sql'), 'error'); }
    redirect('super/settings_coupon.php');
}
$rows = []; $hasPrice = fcoupon_price_col(); $hasLinks = fcoupon_links_ready(); $bookItems = []; $linkOf = [];
if ($hasLinks) {
    $bq = db()->prepare('SELECT id, name FROM items WHERE event_id = ? AND stock_only = 0 ORDER BY is_active DESC, ' . code_order_sql('')); $bq->execute([ev()]); $bookItems = $bq->fetchAll();
    $lq = db()->prepare('SELECT l.coupon_id, l.item_id FROM free_coupon_items l JOIN free_coupons f ON f.id = l.coupon_id WHERE f.event_id = ?'); $lq->execute([ev()]); foreach ($lq->fetchAll() as $l) $linkOf[(int)$l['coupon_id']][] = (int)$l['item_id'];
}
/** the items checklist of a coupon (a dropdown with tick boxes) */
$itemPick = function (array $cur) use ($bookItems): string {
    $names = []; foreach ($bookItems as $b) if (in_array((int)$b['id'], $cur, true)) $names[] = $b['name'];
    $h = '<details class="fc-items"><summary data-none="' . e(t('fc.item_none')) . '">' . e($names ? implode(', ', $names) : t('fc.item_none')) . '</summary><div class="fc-pop">';
    foreach ($bookItems as $b) $h .= '<label class="fc-chk"><input type="checkbox" name="items[]" value="' . (int)$b['id'] . '"' . (in_array((int)$b['id'], $cur, true) ? ' checked' : '') . ' data-n="' . e($b['name']) . '"><span>' . e($b['name']) . '</span></label>';
    if (!$bookItems) $h .= '<p class="muted small">' . e(t('pl.no_items')) . '</p>';
    return $h . '</div></details>';
};
if ($ready) { $q = db()->prepare('SELECT f.*, (SELECT COUNT(*) FROM order_coupons c WHERE c.coupon_id = f.id) AS given FROM free_coupons f WHERE f.event_id = ? ORDER BY f.sort_order, f.id'); $q->execute([ev()]); $rows = $q->fetchAll(); }
render_header(t('set.coupon'), 'settings');
settings_tabs('coupon');
?>
<h1 class="page-title">🎟️ <?= e(t('set.coupon')) ?></h1>
<?php if (!$ready): ?><div class="alert alert-error"><?= e(t('fc.err_sql')) ?></div><?php endif; ?>
<section class="card">
  <h2><?= e(t('fc.left_title')) ?></h2>
  <p class="muted small"><?= e(t('fc.left_note')) ?></p>
  <form method="post" class="pri-row">
    <?= csrf_field() ?><input type="hidden" name="action" value="left">
    <?php foreach (['high', 'medium', 'low'] as $m): ?>
      <button class="btn <?= combo_left_mode() === $m ? 'btn-primary' : 'btn-outline' ?>" name="mode" value="<?= $m ?>" <?= is_book() ? '' : 'disabled' ?>><?= e(t('fc.left_' . $m)) ?></button>
    <?php endforeach; ?>
  </form>
  <p class="muted small">ℹ️ <?= e(t('fc.left_' . combo_left_mode() . '_d')) ?></p>
</section>
<section class="card">
  <p class="muted small"><?= e(t('fc.note')) ?></p>
  <?php if ($hasLinks): ?><p class="muted small">ℹ️ <?= e(t('fc.item_note')) ?></p><?php endif; ?>
  <div class="set-list fc-list">
  <?php foreach ($rows as $r): ?>
    <form method="post" class="set-row fc-row">
      <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
      <input name="name" value="<?= e($r['name']) ?>" maxlength="60" class="grow" aria-label="<?= e(t('fc.f_name')) ?>">
      <?php if ($hasPrice): ?><input name="price" type="number" step="0.01" min="0" inputmode="decimal" value="<?= $r['price'] !== null ? e(rtrim(rtrim(number_format((float)$r['price'], 2, '.', ''), '0'), '.')) : '' ?>" placeholder="<?= e(t('fc.f_price')) ?>" class="fc-price" aria-label="<?= e(t('fc.f_price')) ?>"><?php endif; ?>
      <?php if ($hasLinks) echo $itemPick($linkOf[(int)$r['id']] ?? []); ?>
      <span class="muted small"><?= e(t('fc.given', ['n' => (int)$r['given']])) ?></span>
      <button class="btn btn-sm" name="action" value="rename"><?= e(t('common.save')) ?></button>
      <button class="sw <?= $r['is_active'] ? 'sw-on' : 'sw-off' ?>" name="action" value="toggle"><i></i><span><?= e($r['is_active'] ? t('cset.on') : t('cset.off')) ?></span></button>
      <button class="btn btn-ghost btn-sm" name="action" value="delete" onclick="return confirm('<?= e(t('fc.confirm_del')) ?>')">🗑</button>
    </form>
  <?php endforeach; ?>
  <?php if (!$rows): ?><p class="empty"><?= e(t('fc.none')) ?></p><?php endif; ?>
  </div>
</section>
<section class="card">
  <h2><?= e(t('fc.new')) ?></h2>
  <form method="post" class="form-row">
    <?= csrf_field() ?><input type="hidden" name="action" value="add">
    <label class="field grow"><span><?= e(t('fc.f_name')) ?></span><input name="name" required maxlength="60" <?= $ready ? '' : 'disabled' ?> placeholder="<?= e(t('fc.ph')) ?>"></label>
    <?php if ($hasPrice): ?><label class="field"><span><?= e(t('fc.f_price')) ?></span><input name="price" type="number" step="0.01" min="0" inputmode="decimal" class="fc-price" <?= $ready ? '' : 'disabled' ?>></label><?php endif; ?>
    <?php if ($hasLinks): ?><div class="field"><span><?= e(t('fc.f_items')) ?></span><?= $itemPick([]) ?></div><?php endif; ?>
    <div class="field-actions"><button class="btn btn-primary" <?= $ready ? '' : 'disabled' ?>><?= e(t('fc.btn_add')) ?></button></div>
  </form>
</section>
<script>
document.querySelectorAll('.fc-items').forEach(function(d){var s=d.querySelector('summary');d.addEventListener('toggle',function(){var c=d.closest('.card');if(c)c.classList.toggle('fc-up',d.open);});d.addEventListener('change',function(){var n=[].map.call(d.querySelectorAll('input:checked'),function(i){return i.dataset.n;});s.textContent=n.length?n.join(', '):s.dataset.none;});});
document.addEventListener('click',function(e){document.querySelectorAll('.fc-items[open]').forEach(function(d){if(!d.contains(e.target))d.removeAttribute('open');});});
</script>
<?php render_footer(); ?>
