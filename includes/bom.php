<?php
/** BOM categories (order system "BOM"): raw materials used only in recipes. They live in their own table (bom_items), so they are never on a stall, menu, Coupon Cashier page, stock order or report.
 *  recipes = one recipe per normal item (items.id); recipe_items = its ONE main item (is_main = 1) and its sub items. Needs upgrade.sql section 87.
 *  Section 89: a line is a BOM item (bom_item_id, may be there more than once) OR another recipe (sub_recipe_id); the qty of a recipe line = the MAIN item of that recipe, its other items follow. */
const BOM_UNITS = ['kg', 'ltr', 'pcs'];
function bom_unit(string $u): string { return in_array($u, BOM_UNITS, true) ? t('bom.u_' . $u) : $u; }
/** a quantity without useless zeros: 1.5000 -> 1.5 */
function bom_num($n, int $dec = 4): string { return rtrim(rtrim(number_format((float)$n, $dec, '.', ''), '0'), '.'); }
/** the unit the item is used in: the alternative scale when one is set, else its scale */
function bom_final_unit(array $r): string { return (string)($r['alt_unit'] ?? '') !== '' ? (string)$r['alt_unit'] : (string)$r['unit']; }
/** cost price of 1 final unit (cost_price is for 1 unit of the scale); null = no cost price typed */
function bom_final_cost(array $r): ?float {
    if ($r['cost_price'] === null) return null;
    $f = (string)($r['alt_unit'] ?? '') !== '' ? (float)$r['alt_factor'] : 1.0;
    return $f > 0 ? round((float)$r['cost_price'] / $f, 2) : null;
}
/** a typed number > 0 (max 4 decimals are kept) or null */
function bom_pos($v): ?float { $v = trim((string)$v); if (!is_numeric($v)) return null; $f = round((float)$v, 4); return $f > 0 && $f <= 9999999 ? $f : null; }

/** upgrade.sql section 89: the same item more than once in a recipe, and a recipe made with other recipes */
function bom_multi(): bool { static $r = null; if ($r === null) { try { $r = bom_ready() && schema_has("SHOW COLUMNS FROM recipe_items LIKE 'sub_recipe_id'"); } catch (Throwable $e) { $r = false; } } return $r; }
/** every recipe of the event: id => recipe row (+ item name, category, price, barcode) + 'lines' (main item first); a line has 'sub' = recipe id (0 = a BOM item) */
function bom_recipes(PDO $pdo): array {
    $est = schema_has("SHOW COLUMNS FROM recipes LIKE 'est_qty'"); $m = bom_multi(); $out = [];
    $q = $pdo->prepare('SELECT r.id, r.item_id, ' . ($est ? 'r.est_qty' : 'NULL AS est_qty') . ', i.name, i.category, i.price' . (barcode_ready() ? ', i.barcode' : ', NULL AS barcode') . ' FROM recipes r JOIN items i ON i.id = r.item_id WHERE r.event_id = ? ORDER BY ' . code_order_sql() . ', r.id'); $q->execute([ev()]);
    foreach ($q->fetchAll() as $r) $out[(int)$r['id']] = $r + ['lines' => []];
    $q = $pdo->prepare('SELECT x.recipe_id, x.is_main, x.qty, ' . ($m ? 'COALESCE(x.sub_recipe_id, 0)' : '0') . ' AS sub, b.id, b.name, b.unit, b.alt_unit FROM recipe_items x JOIN recipes r ON r.id = x.recipe_id LEFT JOIN bom_items b ON b.id = x.bom_item_id WHERE r.event_id = ? ORDER BY x.recipe_id, x.is_main DESC, x.sort_order'); $q->execute([ev()]);
    foreach ($q->fetchAll() as $r) if (isset($out[(int)$r['recipe_id']])) $out[(int)$r['recipe_id']]['lines'][] = $r;
    return $out;
}
/** Recipe $id with every recipe inside it opened: ['main' => qty, 'unit', 'main_name', 'est', 'lines' => [['id','name','unit','qty','main'], ...], 'rows' => [[name, qty, unit], ...]]. lines: each BOM item once, added up; rows: as typed (oil 0.5 and oil 6 stay two rows).
 *  A recipe WITHOUT its own main item (made with other recipes): 'main' = the main items of those recipes added up (5 kg besan + 1 kg masala = 6 kg). est: the typed one, else the sum when every line is a recipe that has one.
 *  null = a part is missing, it contains itself, or the main items have different units */
function bom_flat(array $all, int $id, array $up = []): ?array {
    if (!isset($all[$id]) || isset($up[$id]) || !$all[$id]['lines']) return null;
    $up[$id] = true; $own = (int)$all[$id]['lines'][0]['is_main'] === 1; $main = 0.0; $unit = null; $names = []; $sum = []; $rows = []; $est = 0.0;
    foreach ($all[$id]['lines'] as $k => $l) {
        $q = (float)$l['qty']; $isRec = (int)$l['sub'] > 0;
        if ($isRec) {
            $s = bom_flat($all, (int)$l['sub'], $up); if (!$s) return null; $f = $q / $s['main'];
            $part = array_map(fn($x) => ['qty' => $x['qty'] * $f] + $x, $s['lines']); foreach ($s['rows'] as $x) $rows[] = [$x[0], $x[1] * $f, $x[2], $x[3]];
            $u = $s['unit']; $n = $s['main_name']; $est = $est === null || $s['est'] === null ? null : $est + $s['est'] * $f;
        } else { if ($l['id'] === null) return null; $u = bom_final_unit($l); $n = $l['name']; $part = [['id' => (int)$l['id'], 'name' => $n, 'unit' => $u, 'qty' => $q, 'main' => 0]]; $rows[] = [$n, $q, $u, (int)$l['id']]; $est = null; }
        if ($own ? $k === 0 : $isRec) { if ($unit !== null && $unit !== $u) return null; $unit = $u; $main += $q; foreach (explode(' + ', $n) as $x) $names[$x] = 1; }
        foreach ($part as $p) { if (isset($sum[$p['id']])) $sum[$p['id']]['qty'] += $p['qty']; else $sum[$p['id']] = ['main' => $sum ? 0 : 1] + $p; }
    }
    return $main > 0 ? ['main' => $main, 'unit' => $unit, 'main_name' => implode(' + ', array_keys($names)), 'est' => $all[$id]['est_qty'] === null ? $est : (float)$all[$id]['est_qty'], 'lines' => array_values($sum), 'rows' => $rows, 'multi' => (bool)array_filter(array_column($all[$id]['lines'], 'sub'))] : null;
}
/** is recipe $find used (at any depth) inside recipe $id, or the same recipe? */
function bom_inside(array $all, int $id, int $find, array $up = []): bool {
    if ($id === $find) return true; if (isset($up[$id])) return false; $up[$id] = true;
    foreach ($all[$id]['lines'] ?? [] as $l) if ((int)$l['sub'] && bom_inside($all, (int)$l['sub'], $find, $up)) return true;
    return false;
}

/** Items page of a BOM category (called by stall/items.php): handles the forms and prints the whole page */
function bom_items_page(string $cat): void {
    $pdo = db(); $selfPath = 'stall/items.php?cat=' . urlencode($cat);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        csrf_verify();
        $id = (int)($_POST['id'] ?? 0); $cur = null;
        if ($id > 0) { $q = $pdo->prepare('SELECT * FROM bom_items WHERE id = ? AND event_id = ? AND cat_key = ?'); $q->execute([$id, ev(), $cat]); $cur = $q->fetch() ?: null; }
        $action = (string)($_POST['action'] ?? '');
        if ($id > 0 && !$cur) flash(t('err.access_denied'), 'error');
        elseif ($action === 'bom_toggle' && $cur) { $pdo->prepare('UPDATE bom_items SET is_active = 1 - is_active WHERE id = ? AND event_id = ?')->execute([$id, ev()]); flash(t('items.toggled')); }
        elseif ($action === 'bom_save') {
            $s = fn(string $k): string => is_string($_POST[$k] ?? null) ? trim(preg_replace('/\s+/u', ' ', $_POST[$k])) : '';
            $code = $s('barcode'); $name = $s('name'); $cost = $s('cost_price'); $unit = $s('unit'); $alt = $s('alt_unit');
            if ($alt === $unit) $alt = '';   // the same scale = no change
            $fac = $alt !== '' ? bom_pos($s('alt_factor')) : null;
            $dup = $pdo->prepare('SELECT 1 FROM bom_items WHERE event_id = ? AND barcode = ? AND id <> ?'); $dup->execute([ev(), $code, $id]);
            $dupN = $pdo->prepare('SELECT 1 FROM bom_items WHERE event_id = ? AND cat_key = ? AND LOWER(name) = LOWER(?) AND id <> ?'); $dupN->execute([ev(), $cat, $name, $id]);
            $err = '';
            if ($code === '') $err = t('items.err_barcode');
            elseif (str_len($code) > 60) $err = t('items.err_barcode_len');
            elseif ($dup->fetchColumn()) $err = t('items.err_barcode_dup', ['code' => $code]);
            elseif ($name === '' || str_len($name) > 150) $err = t('items.err_name');
            elseif ($dupN->fetchColumn()) $err = t('bom.err_dup');
            elseif ($cost !== '' && (!is_numeric($cost) || $cost < 0 || $cost > 99999999)) $err = t('pl.err_cost');
            elseif (!in_array($unit, BOM_UNITS, true) || ($alt !== '' && !in_array($alt, BOM_UNITS, true))) $err = t('bom.err_unit');
            elseif ($alt !== '' && $fac === null) $err = t('bom.err_factor');
            elseif ($cur && bom_final_unit($cur) !== ($alt !== '' ? $alt : $unit)) {   // its quantity in a recipe would silently mean something else
                $u = $pdo->prepare('SELECT i.name FROM recipe_items x JOIN recipes r ON r.id = x.recipe_id JOIN items i ON i.id = r.item_id WHERE x.bom_item_id = ? LIMIT 1'); $u->execute([$id]); $in = $u->fetchColumn();
                if ($in !== false) $err = t('bom.err_used', ['name' => (string)$in]);
                elseif ((float)($cur['stock'] ?? 0) != 0 || ($cur['remind_qty'] ?? null) !== null) $err = t('rms.err_scale');
                else { require_once __DIR__ . '/mfg.php'; if (mfg_int_ready()) { $iq = $pdo->prepare('SELECT 1 FROM mfg_internal WHERE bom_item_id = ? AND stock > 0.0004 LIMIT 1'); $iq->execute([$id]); if ($iq->fetchColumn()) $err = t('mfg.int_scale'); } }   // the raw material stock is counted in the old scale
            }
            if ($err === '') {
                $v = [$code, $name, $cost === '' ? null : round((float)$cost, 2), $unit, $alt !== '' ? $alt : null, $fac];
                try {
                    if ($cur) $pdo->prepare('UPDATE bom_items SET barcode = ?, name = ?, cost_price = ?, unit = ?, alt_unit = ?, alt_factor = ? WHERE id = ? AND event_id = ?')->execute(array_merge($v, [$id, ev()]));
                    else $pdo->prepare('INSERT INTO bom_items (barcode, name, cost_price, unit, alt_unit, alt_factor, event_id, cat_key) VALUES (?,?,?,?,?,?,?,?)')->execute(array_merge($v, [ev(), $cat]));
                    flash(t($cur ? 'items.updated' : 'items.added'));
                } catch (PDOException $e) { if ($e->getCode() === '23000') $err = t('items.err_barcode_dup', ['code' => $code]); else { error_log('[OMS bom item] ' . $e->getMessage()); $err = t('api.server'); } }
            }
            if ($err !== '') { flash($err, 'error'); $_SESSION['bom_old'] = ['id' => $id, 'cat' => $cat, 'barcode' => $code, 'name' => $name, 'cost_price' => $cost, 'unit' => $unit, 'alt_unit' => $alt, 'alt_factor' => $s('alt_factor')]; redirect($selfPath . ($id > 0 ? '&bedit=' . $id : '')); }
        }
        redirect($selfPath);
    }
    $q = $pdo->prepare('SELECT * FROM bom_items WHERE event_id = ? AND cat_key = ? ORDER BY is_active DESC, ' . code_order_sql('')); $q->execute([ev(), $cat]); $items = $q->fetchAll();
    $edit = null; foreach ($items as $i) if ((int)$i['id'] === (int)($_GET['bedit'] ?? 0)) $edit = $i;
    $f = $edit ?? ['barcode' => '', 'name' => '', 'cost_price' => '', 'unit' => 'kg', 'alt_unit' => '', 'alt_factor' => ''];
    if (isset($_SESSION['bom_old'])) { $o = $_SESSION['bom_old']; unset($_SESSION['bom_old']); if ($o['cat'] === $cat && $o['id'] === ($edit ? (int)$edit['id'] : 0)) $f = array_merge($f, $o); }   // after an error: what was typed stays
    $opts = function (string $sel, bool $none): string { $h = $none ? '<option value="">' . e(t('bom.no_alt')) . '</option>' : ''; foreach (BOM_UNITS as $u) $h .= '<option value="' . $u . '"' . ($sel === $u ? ' selected' : '') . '>' . e(bom_unit($u)) . '</option>'; return $h; };
    render_header(t('items.title'), 'items'); ?>
<div class="page-head"><h1 class="page-title"><?= e(t('items.heading')) ?></h1></div>
<?= cat_chips(array_merge(cat_all(), array_keys(bom_cats())), $cat, false) ?>
<section class="card">
  <h2><?= e(t($edit ? 'bom.edit_title' : 'bom.add_title')) ?></h2>
  <form method="post" id="bomForm">
    <?= csrf_field() ?><input type="hidden" name="cat" value="<?= e($cat) ?>"><input type="hidden" name="action" value="bom_save"><input type="hidden" name="id" value="<?= $edit ? (int)$edit['id'] : 0 ?>">
    <div class="form-row">
      <label class="field grow"><span><?= e(t('items.f_barcode')) ?></span><input name="barcode" required maxlength="60" autocomplete="off" value="<?= e((string)$f['barcode']) ?>" placeholder="BOM-1"></label>
      <label class="field grow"><span><?= e(t('items.f_name')) ?></span><input name="name" required maxlength="150" autocomplete="off" value="<?= e((string)$f['name']) ?>" placeholder="<?= e(t('bom.ph_name')) ?>"></label>
    </div>
    <div class="form-row" style="margin-top:.8rem">
      <label class="field"><span><?= e(t('pl.f_cost', ['cur' => cur_home()])) ?></span><input type="number" name="cost_price" min="0" step="0.01" inputmode="decimal" value="<?= e((string)$f['cost_price']) ?>"></label>
      <label class="field"><span><?= e(t('bom.f_unit')) ?></span><select name="unit" id="bomU"><?= $opts((string)$f['unit'], false) ?></select></label>
      <label class="field"><span><?= e(t('bom.f_alt')) ?></span><select name="alt_unit" id="bomA"><?= $opts((string)$f['alt_unit'], true) ?></select></label>
      <label class="field" id="bomFw" hidden><span id="bomFl"></span><input type="number" name="alt_factor" id="bomF" min="0.0001" step="0.0001" inputmode="decimal" value="<?= e($f['alt_factor'] === null || $f['alt_factor'] === '' ? '' : (is_numeric($f['alt_factor']) ? bom_num($f['alt_factor']) : (string)$f['alt_factor'])) ?>"></label>
    </div>
    <p class="muted small" id="bomNote" aria-live="polite"></p>
    <div class="field-actions"><button class="btn btn-primary"><?= e(t($edit ? 'items.btn_update' : 'items.btn_add')) ?></button><?php if ($edit): ?><a class="btn btn-ghost" href="<?= e(url($selfPath)) ?>"><?= e(t('common.cancel')) ?></a><?php endif; ?></div>
  </form>
</section>
<script>(function(){
  var T=<?= json_encode(['u' => array_combine(BOM_UNITS, array_map('bom_unit', BOM_UNITS)), 'fac' => t('bom.f_factor'), 'same' => t('bom.note_same'), 'conv' => t('bom.note_conv'), 'cost' => t('bom.note_cost'), 'cur' => cur_home()], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
  var f=document.getElementById('bomForm'),u=document.getElementById('bomU'),a=document.getElementById('bomA'),w=document.getElementById('bomFw'),l=document.getElementById('bomFl'),n=document.getElementById('bomF'),note=document.getElementById('bomNote'),c=f.elements.cost_price;
  function fill(s,m){return s.replace(/\{(\w+)\}/g,function(x,k){return m[k]!==undefined?m[k]:x;});}
  function draw(changed){
    [].forEach.call(a.options,function(o){o.disabled=o.value===u.value;});if(a.value===u.value)a.value='';
    var on=a.value!=='';w.hidden=!on;n.required=on;n.disabled=!on;
    if(changed&&on)n.value=(u.value!=='pcs'&&a.value!=='pcs')?'1':'';   // litre <-> kg starts with 1; pieces must be typed
    var m={a:T.u[u.value],b:T.u[a.value]||'',n:n.value,cur:T.cur};l.textContent=fill(T.fac,m);
    if(!on){note.textContent=fill(T.same,m);return;}
    var x=parseFloat(n.value),p=parseFloat(c.value),s=x>0?fill(T.conv,m):'';if(x>0&&p>=0){m.p=(p/x).toFixed(2);s+=' '+fill(T.cost,m);}note.textContent=s;}
  u.addEventListener('change',function(){draw(true);});a.addEventListener('change',function(){draw(true);});n.addEventListener('input',function(){draw(false);});c.addEventListener('input',function(){draw(false);});draw(false);
})();</script>
<section class="card">
  <h2><?= e(cat_icon($cat)) ?> <?= e(cat_name($cat)) ?> <span class="muted">(<?= count($items) ?>)</span></h2>
  <?php if (!$items): ?><p class="empty"><?= e(t('items.empty')) ?></p><?php else: ?>
  <table class="rtable">
    <thead><tr><th>#</th><th><?= e(t('th.item')) ?></th><th><?= e(t('bom.f_unit')) ?></th><th><?= e(t('bom.f_alt')) ?></th><th class="num"><?= e(t('bom.th_cost')) ?></th><th><?= e(t('th.status')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($items as $n => $i): $fu = bom_final_unit($i); $fc = bom_final_cost($i); $has = $fu !== $i['unit']; ?>
      <tr class="<?= $i['is_active'] ? '' : 'row-off' ?>">
        <td data-label="#"><?= $n + 1 ?></td>
        <td data-label="<?= e(t('th.item')) ?>"><span class="badge b-blue mono"><?= e($i['barcode']) ?></span> <b><?= e($i['name']) ?></b></td>
        <td data-label="<?= e(t('bom.f_unit')) ?>"><?= e(bom_unit($i['unit'])) ?></td>
        <td data-label="<?= e(t('bom.f_alt')) ?>"><?= $has ? '<b>' . e(bom_unit($fu)) . '</b> <span class="muted small">(1 ' . e(bom_unit($i['unit'])) . ' = ' . e(bom_num($i['alt_factor'])) . ' ' . e(bom_unit($fu)) . ')</span>' : '<span class="muted">—</span>' ?></td>
        <td data-label="<?= e(t('bom.th_cost')) ?>" class="num"><?php if ($fc === null): ?><span class="muted">—</span><?php else: ?><b><?= e(money($fc)) ?></b> / <?= e(bom_unit($fu)) ?><?php if ($has): ?><div class="muted small"><?= e(money($i['cost_price'])) ?> / <?= e(bom_unit($i['unit'])) ?></div><?php endif; endif; ?></td>
        <td data-label="<?= e(t('th.status')) ?>"><span class="badge <?= $i['is_active'] ? 'b-green' : 'b-grey' ?>"><?= e($i['is_active'] ? t('common.active') : t('items.hidden')) ?></span></td>
        <td class="actions"><a class="btn btn-ghost btn-sm" href="<?= e(url($selfPath . '&bedit=' . (int)$i['id'])) ?>"><?= e(t('common.edit')) ?></a>
          <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="cat" value="<?= e($cat) ?>"><input type="hidden" name="action" value="bom_toggle"><input type="hidden" name="id" value="<?= (int)$i['id'] ?>"><button class="btn btn-ghost btn-sm"><?= e($i['is_active'] ? t('items.hide') : t('items.show')) ?></button></form></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<?php render_footer();
}

/** The sheet of one recipe / one order line: name, production, one row per item, total, estimated production. $rows = [[name, qty, unit], ...], with 'was' => the ordered quantity when another one was sent (crossed out); $prod null = no production row.
 *  $was = the quantity that was asked first (shown crossed out). $live = a quantity that can still change on the page: then $prod, $rows and $est are the recipe itself and every number follows it (data-per, mfg.js). */
function bom_sheet(string $name, ?float $prod, string $unit, array $rows, ?float $est, string $cls = '', ?float $was = null, ?float $live = null, string $lbl = 'rcp.production'): void {
    $f = fn($n) => $lbl === 'dpk.loose' && $unit === 'pcs' ? bom_num($n, 3) : number_format((float)$n, 3, '.', '');   // pieces of a direct order: 200, not 200.000
    $q = fn($n, $u) => ($live === null ? e($f($n)) : '<span data-per="' . e(bom_num($n / $prod, 10)) . '" data-fix>' . e($f($n * $live / $prod)) . '</span>') . ' ' . e(bom_unit($u));
    $by = $old = []; foreach ($rows as $w) { $by[$w[2]] = ($by[$w[2]] ?? 0) + $w[1]; $old[$w[2]] = ($old[$w[2]] ?? 0) + ($w['was'] ?? $w[1]); }
    $x = fn($was, $now) => $was !== null && $f($was) !== $f($now) ? '<s class="muted">' . e($f($was)) . '</s> ' : ''; ?>
<table class="rcp-sheet <?= $cls ?>"><caption><?= e($name) ?></caption><tbody>
<?php if ($prod !== null): ?><tr class="is-prod"><td><?= e(t($lbl)) ?></td><td><?php if ($was !== null): ?><s class="muted"><?= e($f($was)) ?></s> <?php endif; ?><?= $q($prod, $unit) ?></td></tr><?php endif; ?>

<?php foreach ($rows as $w): ?><tr><td><?= e($w[0]) ?></td><td><?= $x($w['was'] ?? null, $w[1]) . $q($w[1], $w[2]) ?></td></tr><?php endforeach; ?>

<?php if ($rows): ?><tr class="is-total"><td><?= e(t('common.total')) ?></td><td><?= implode(' + ', array_map(fn($u) => $x($old[$u], $by[$u]) . $q($by[$u], $u), array_keys($by))) ?></td></tr><?php endif; ?>

<?php if ($est !== null): ?><tr class="is-total"><td><?= e(t('rcp.est')) ?></td><td><?= $q($est, $unit) ?></td></tr><?php endif; ?>

</tbody></table>
<?php }
