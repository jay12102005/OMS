<?php
// Super Admin: Recipe. Pick a normal item (Garam, Namkeen, Ice ...), its ONE main item + quantity and any number of sub items + quantity (all from the BOM categories). One recipe per item.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/bom.php';
require_login(['super_admin']);
$pdo = db();
$ready = bom_ready(); $hasEst = $ready && schema_has("SHOW COLUMNS FROM recipes LIKE 'est_qty'"); $multi = bom_multi();   // estimated production (SQL 88), optional, only for information
if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $id = (int)($_POST['id'] ?? 0); $cur = null;
    if ($id > 0) { $q = $pdo->prepare('SELECT * FROM recipes WHERE id = ? AND event_id = ?'); $q->execute([$id, ev()]); $cur = $q->fetch() ?: null; }
    if ($id > 0 && !$cur) { flash(t('err.access_denied'), 'error'); redirect('super/recipe.php'); }
    if (($_POST['action'] ?? '') === 'delete') {
        $in = null; if ($cur && $multi) { $q = $pdo->prepare('SELECT i.name FROM recipe_items x JOIN recipes r ON r.id = x.recipe_id JOIN items i ON i.id = r.item_id WHERE x.sub_recipe_id = ? LIMIT 1'); $q->execute([$id]); $in = $q->fetchColumn() ?: null; }
        if ($in !== null) flash(t('rcp.err_used', ['name' => $in]), 'error');   // another recipe is made with it
        elseif ($cur) { $pdo->prepare('DELETE FROM recipes WHERE id = ? AND event_id = ?')->execute([$id, ev()]); flash(t('rcp.deleted')); }
        redirect('super/recipe.php');
    }
    $itemId = (int)($_POST['item_id'] ?? 0); if ($cur) $itemId = (int)$cur['item_id'];   // the item of a saved recipe stays
    $ids = array_values((array)($_POST['bom_id'] ?? [])); $qtys = array_values((array)($_POST['qty'] ?? []));   // the first pair is the main item, the others are the sub items
    $lines = []; $err = '';
    foreach ($ids as $k => $b) { $s = $multi && is_string($b) && preg_match('/^r(\d{1,9})$/', $b, $mm) ? (int)$mm[1] : 0; $b = !$s && is_scalar($b) ? (int)$b : 0; $raw = is_scalar($qtys[$k] ?? '') ? trim((string)($qtys[$k] ?? '')) : ''; if ($k > 0 && $b < 1 && !$s && $raw === '') continue; $lines[] = ['b' => $b, 's' => $s, 'q' => $raw, 'n' => bom_pos($raw)]; }   // an empty sub row is ignored
    $noMain = $multi && count($lines) > 1 && !$lines[0]['b'] && !$lines[0]['s'] && $lines[0]['q'] === '' && array_filter(array_column($lines, 's')); $typed = $lines;   // made with other recipes: their main items count, an own main item is not needed
    if ($noMain) array_shift($lines);
    $keep = [];
    if ($cur) { $q = $pdo->prepare('SELECT bom_item_id FROM recipe_items WHERE recipe_id = ?'); $q->execute([$id]); $keep = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)); }
    $want = array_values(array_unique(array_filter(array_column($lines, 'b')))); $ok = [];
    if ($want) { $q = $pdo->prepare('SELECT id, is_active FROM bom_items WHERE event_id = ? AND id IN (' . implode(',', $want) . ')'); $q->execute([ev()]); foreach ($q->fetchAll() as $r) if ((int)$r['is_active'] === 1 || in_array((int)$r['id'], $keep, true)) $ok[(int)$r['id']] = true; }
    $all = $multi ? bom_recipes($pdo) : []; $loop = false; $good = function (array $l) use ($ok, $all, $id, &$loop): bool { if (!$l['s']) return isset($ok[$l['b']]); if (!isset($all[$l['s']])) return false; if ($id && bom_inside($all, $l['s'], $id)) $loop = true; return true; };   // a recipe can not contain itself
    $iq = $pdo->prepare('SELECT 1 FROM items WHERE id = ? AND event_id = ? AND stock_only = 0' . ($cur ? '' : ' AND is_active = 1')); $iq->execute([$itemId, ev()]);
    $rq = $pdo->prepare('SELECT 1 FROM recipes WHERE item_id = ? AND id <> ?'); $rq->execute([$itemId, $id]);
    if (!$iq->fetchColumn()) $err = t('rcp.err_item');
    elseif ($rq->fetchColumn()) $err = t('rcp.err_exists');
    elseif (!$noMain && (!$lines || !$good($lines[0]))) $err = t('rcp.err_main');
    elseif (!$noMain && $lines[0]['n'] === null) $err = t('rcp.err_main_qty');
    elseif (count($lines) > 101) $err = t('rcp.err_sub');
    else {
        foreach (array_slice($lines, $noMain ? 0 : 1) as $l) { if (!$good($l)) { $err = t('rcp.err_sub'); break; } if ($l['n'] === null) { $err = t('rcp.err_sub_qty'); break; } }
        if ($err === '' && $loop) $err = t('rcp.err_loop');
        if ($err === '' && $noMain) { $un = []; foreach ($lines as $l) if ($l['s']) $un[bom_flat($all, $l['s'])['unit'] ?? '?'] = 1; if (count($un) > 1) $err = t('rcp.err_units'); }
        if ($err === '' && !$multi && count($want) !== count($lines)) $err = t('rcp.err_twice');
    }
    $estRaw = is_string($_POST['est_qty'] ?? null) ? trim($_POST['est_qty']) : ''; $est = bom_pos($estRaw);
    if ($err === '' && $hasEst && $estRaw !== '' && $est === null) $err = t('rcp.err_est');
    if ($err === '') {
        $pdo->beginTransaction();
        try {
            if ($cur) { $pdo->prepare('UPDATE recipes SET updated_at = NOW() WHERE id = ?')->execute([$id]); $pdo->prepare('DELETE FROM recipe_items WHERE recipe_id = ?')->execute([$id]); $rid = $id; }
            else { $pdo->prepare('INSERT INTO recipes (event_id, item_id) VALUES (?,?)')->execute([ev(), $itemId]); $rid = (int)$pdo->lastInsertId(); }
            if ($hasEst) $pdo->prepare('UPDATE recipes SET est_qty = ? WHERE id = ?')->execute([$est, $rid]);
            $ins = $pdo->prepare('INSERT INTO recipe_items (recipe_id, bom_item_id, is_main, qty, sort_order' . ($multi ? ', sub_recipe_id' : '') . ') VALUES (?,?,?,?,?' . ($multi ? ',?' : '') . ')');
            foreach ($lines as $k => $l) $ins->execute(array_merge([$rid, $l['s'] ? null : $l['b'], $k === 0 && !$noMain ? 1 : 0, $l['n'], $k], $multi ? [$l['s'] ?: null] : []));
            $pdo->commit(); flash(t($cur ? 'rcp.updated' : 'rcp.created')); redirect('super/recipe.php');
        } catch (PDOException $e) { if ($pdo->inTransaction()) $pdo->rollBack(); if ($e->getCode() === '23000') $err = t('rcp.err_exists'); else { error_log('[OMS recipe] ' . $e->getMessage()); $err = t('api.server'); } }
    }
    flash($err, 'error'); $_SESSION['rcp_old'] = ['id' => $id, 'item' => $itemId, 'est' => mb_substr($estRaw, 0, 20), 'lines' => array_map(fn($l) => ['b' => $l['s'] ? 'r' . $l['s'] : $l['b'], 'q' => mb_substr($l['q'], 0, 20)], array_slice($typed, 0, 101))];   // what was typed stays
    redirect('super/recipe.php' . ($id > 0 ? '?edit=' . $id : ''));
}
$products = []; $bom = []; $recipes = []; $edit = null; $form = ['id' => 0, 'item' => 0, 'est' => '', 'lines' => []];
if ($ready) {
    $recipes = bom_recipes($pdo);
    $rOf = []; foreach ($recipes as $r) $rOf[(int)$r['item_id']] = (int)$r['id'];
    $edit = $recipes[(int)($_GET['edit'] ?? 0)] ?? null;
    if ($edit) $form = ['id' => (int)$edit['id'], 'item' => (int)$edit['item_id'], 'est' => $edit['est_qty'] === null ? '' : bom_num($edit['est_qty']), 'lines' => array_map(fn($l) => ['b' => (int)$l['sub'] ? 'r' . (int)$l['sub'] : (int)$l['id'], 'q' => bom_num($l['qty'])], $edit['lines'])];
    if ($edit && !(int)($edit['lines'][0]['is_main'] ?? 1)) array_unshift($form['lines'], ['b' => 0, 'q' => '']);   // made with other recipes only: the main item box stays empty
    if (isset($_SESSION['rcp_old'])) { $o = $_SESSION['rcp_old']; unset($_SESSION['rcp_old']); if ($o['id'] === $form['id']) $form = $o; }
    $used = array_column($form['lines'], 'b');
    $q = $pdo->prepare('SELECT id, name, category, price' . (barcode_ready() ? ', barcode' : ', NULL AS barcode') . ' FROM items WHERE event_id = ? AND stock_only = 0 AND (is_active = 1 OR id = ?) ORDER BY ' . code_order_sql('')); $q->execute([ev(), $form['item']]);
    foreach ($q->fetchAll() as $r) if (cat_valid((string)$r['category'])) $products[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'code' => (string)$r['barcode'], 'sub' => cat_name((string)$r['category']) . ' · ' . money($r['price']), 'rid' => $rOf[(int)$r['id']] ?? 0];
    $q = $pdo->prepare('SELECT * FROM bom_items WHERE event_id = ? ORDER BY ' . code_order_sql('')); $q->execute([ev()]);
    foreach ($q->fetchAll() as $r) if (isset(bom_cats()[$r['cat_key']]) && ((int)$r['is_active'] === 1 || in_array((int)$r['id'], $used, true))) $bom[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'code' => (string)$r['barcode'], 'sub' => cat_name((string)$r['cat_key']), 'unit' => bom_unit(bom_final_unit($r))];
    $flat = []; foreach ($recipes as $rid => $r) $flat[$rid] = bom_flat($recipes, $rid);
    if ($multi) foreach ($recipes as $rid => $r) if ($flat[$rid] && !($form['id'] && bom_inside($recipes, $rid, $form['id'])))   // the ready recipes can be used like an item; not itself and not one that is made with it
        $bom[] = ['id' => 'r' . $rid, 'name' => $r['name'], 'code' => (string)$r['barcode'], 'sub' => t('nav.recipe') . ' · ' . money($r['price']), 'unit' => bom_unit($flat[$rid]['unit']), 'mn' => $flat[$rid]['main_name'], 'mq' => $flat[$rid]['main'], 'parts' => array_map(fn($x) => [$x[0], $x[1], bom_unit($x[2])], $flat[$rid]['rows']), 'est' => $flat[$rid]['est']];
}
render_header(t('nav.recipe'), 'recipe');
$box = function (string $src, string $name, string $label) { ?>
<div class="rcp-pick" data-src="<?= $src ?>"><input type="text" class="rcp-in" role="combobox" aria-expanded="false" aria-autocomplete="list" autocomplete="off" spellcheck="false" placeholder="<?= e(t('rcp.search_ph')) ?>" aria-label="<?= e($label) ?>"><input type="hidden" name="<?= $name ?>" value=""><ul class="rcp-list" role="listbox" hidden></ul></div>
<?php };
$row = function (bool $main) use ($box) { $lb = t($main ? 'rcp.main' : 'rcp.sub'); ?>
<div class="rcp-row<?= $main ? ' is-main' : '' ?>"><?php $box('bom', 'bom_id[]', $lb); ?><div class="rcp-qty"><input type="number" name="qty[]" min="0.0001" max="9999999" step="0.0001" inputmode="decimal" placeholder="<?= e(t('th.qty')) ?>" aria-label="<?= e($lb . ' - ' . t('th.qty')) ?>"<?= $main ? ' required' : '' ?>><span class="rcp-unit"></span></div><?php if (!$main): ?><button type="button" class="btn btn-ghost btn-sm rcp-del" aria-label="<?= e(t('rcp.remove')) ?>" title="<?= e(t('rcp.remove')) ?>">✕</button><?php endif; ?><div class="rcp-open" hidden></div></div>
<?php };
/** a recipe as a sheet: name, production (= main quantity), its items, total, estimated production (assets/recipe.js draws the same one in the form) */
$sheet = 'bom_sheet';   // the sheet of includes/bom.php (also used by the manufacture orders)
?>
<h1 class="page-title"><?= e(t('nav.recipe')) ?></h1>
<?php if (!$ready): ?><div class="alert alert-error"><?= e(t('bom.err_sql')) ?></div><?php else: ?>
<?php if (!$multi): ?><div class="alert alert-info">ℹ️ <?= e(t('rcp.err_sql')) ?></div><?php endif; ?>
<?php if (!$bom): ?><div class="alert alert-info">ℹ️ <?= e(t(bom_cats() ? 'rcp.no_items' : 'rcp.no_cat')) ?></div><?php endif; ?>
<section class="card rcp-card">
  <h2><?= e(t($form['id'] ? 'rcp.edit_title' : 'rcp.title')) ?></h2>
  <form method="post" id="rcpForm" novalidate>
    <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)$form['id'] ?>">
    <div class="field rcp-item"><span><?= e(t('rcp.item')) ?></span><?php $box('items', 'item_id', t('rcp.item')); ?></div>
    <p class="alert alert-info" id="rcpHas" hidden><?= e(t('rcp.err_exists')) ?> <a href="#"><?= e(t('rcp.open')) ?></a></p>
    <div class="rcp-cols">
      <fieldset class="rcp-box"><legend><?= e(t('rcp.main')) ?></legend><?php $row(true); ?><?php if ($multi): ?><p class="muted small"><?= e(t('rcp.main_opt')) ?></p><?php endif; ?>
        <?php if ($hasEst): ?><label class="field rcp-est"><span><?= e(t('rcp.est_in')) ?></span><input type="number" name="est_qty" min="0.0001" max="9999999" step="0.0001" inputmode="decimal" value="<?= e($form['est']) ?>"></label><?php endif; ?></fieldset>
      <fieldset class="rcp-box"><legend><?= e(t('rcp.subs')) ?></legend><div id="rcpSubs"></div><button type="button" class="btn btn-outline btn-sm" id="rcpAdd">➕ <?= e(t('rcp.add_sub')) ?></button></fieldset>
    </div>
    <label class="rcp-auto"><input type="checkbox" id="rcpAuto" checked> <?= e(t('rcp.auto')) ?></label>
    <div class="rcp-total" id="rcpTotal" hidden></div>
    <p class="rcp-err" id="rcpErr" role="alert" hidden></p>
    <div class="field-actions"><button class="btn btn-primary"><?= e(t($form['id'] ? 'rcp.btn_update' : 'rcp.btn_create')) ?></button><?php if ($form['id']): ?><a class="btn btn-ghost" href="<?= e(url('super/recipe.php')) ?>"><?= e(t('common.cancel')) ?></a><?php endif; ?></div>
  </form>
  <template id="rcpTpl"><?php $row(false); ?></template>
</section>
<section class="card">
  <h2><?= e(t('rcp.all')) ?> <span class="muted">(<?= count($recipes) ?>)</span></h2>
  <?php if (!$recipes): ?><p class="empty"><?= e(t('rcp.empty')) ?></p><?php else: ?>
  <div class="rcp-grid">
  <?php $n = 0; foreach ($recipes as $r): $n++; $fl = $flat[(int)$r['id']]; $inner = array_filter($r['lines'], fn($l) => (int)$l['sub'] > 0);
    $show = fn($l) => (int)$l['sub'] ? '📖 ' . e($recipes[(int)$l['sub']]['name'] ?? '—') . ' <b>' . e(bom_num($l['qty'])) . '</b>' : e((string)$l['name']) . ' <b>' . e(bom_num($l['qty']) . ' ' . bom_unit(bom_final_unit($l))) . '</b>'; ?>
    <article class="rcp-one<?= $inner ? ' is-multi' : '' ?>">
      <header><span class="muted"><?= $n ?></span> <?php if ((string)$r['barcode'] !== ''): ?><span class="badge b-blue mono"><?= e($r['barcode']) ?></span><?php endif; ?> <span class="muted small"><?= e(money($r['price'])) ?></span> <span class="badge b-grey"><?= e(cat_name((string)$r['category'])) ?></span>
        <span class="rcp-act"><a class="btn btn-ghost btn-sm" href="<?= e(url('super/recipe.php?edit=' . (int)$r['id'])) ?>"><?= e(t('common.edit')) ?></a>
          <form method="post" class="inline" onsubmit="return confirm(<?= e(json_encode(t('rcp.confirm_del', ['name' => trim($r['name'] . ' ' . $r['barcode'])]), JSON_UNESCAPED_UNICODE)) ?>)"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-ghost btn-sm"><?= e(t('menu.delete')) ?></button></form></span></header>
      <?php if (!$fl): ?><b><?= e($r['name']) ?></b><p><?php foreach ($r['lines'] as $l) echo '<span class="rcp-chip">' . $show($l) . '</span> '; ?></p>
      <?php elseif (!$inner): $sheet($r['name'], $fl['main'], $fl['unit'], $fl['rows'], $fl['est']); else: ?>
      <h3><?= e($r['name']) ?></h3>
      <div class="rcp-sheets"><?php foreach ($inner as $l) { $x = $flat[(int)$l['sub']]; $k = (float)$l['qty'] / $x['main']; $sheet('📖 ' . $recipes[(int)$l['sub']]['name'], (float)$l['qty'], $x['unit'], array_map(fn($w) => [$w[0], $w[1] * $k, $w[2]], $x['rows']), $x['est'] === null ? null : $x['est'] * $k); }
        $sheet(t('rcp.total') . ' · ' . $r['name'], $fl['main'], $fl['unit'], array_map(fn($w) => [$w['name'], $w['qty'], $w['unit']], $fl['lines']), $fl['est'], 'is-sum'); ?></div>
      <?php $own = array_filter($r['lines'], fn($l) => !(int)$l['sub']); if ($own): ?><p class="small"><?= e(t('rcp.also')) ?>: <?php foreach ($own as $l) echo '<span class="rcp-chip">' . $show($l) . '</span> '; ?></p><?php endif; ?>
      <?php endif; ?>
    </article>
  <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>
<script>window.RCP=<?= json_encode(['items' => $products, 'bom' => $bom, 'multi' => $multi, 'form' => $form, 'edit' => url('super/recipe.php?edit='),
    't' => ['qtyof' => t('rcp.qty_of'), 'prod' => t('rcp.production'), 'total' => t('common.total'), 'est' => t('rcp.est'), 'all' => t('rcp.total'), 'only' => t('rcp.only_here'), 'none' => t('rcp.none'), 'has' => t('rcp.has'), 'item' => t('rcp.err_item'), 'main' => t('rcp.err_main'), 'mainq' => t('rcp.err_main_qty'), 'sub' => t('rcp.err_sub'), 'subq' => t('rcp.err_sub_qty'), 'twice' => t('rcp.err_twice')]], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;</script>
<script src="<?= e(url('assets/recipe.js')) ?>?v=<?= (int)@filemtime(__DIR__ . '/../assets/recipe.js') ?>"></script>
<?php endif; ?>
<?php render_footer(); ?>
