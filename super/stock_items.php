<?php
// Super Admin: items that exist ONLY for stock orders (never shown to users or sellers). Stall admins can order them, the stock manager adds their stock.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/doc_export.php';
$me = require_login(['super_admin']);
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? ''; $id = (int)($_POST['id'] ?? 0);
    $name = trim($_POST['name'] ?? ''); $cat = (string)($_POST['cat'] ?? '');
    if ($action === 'add' || $action === 'rename') {
        $priceRaw = trim((string)($_POST['price'] ?? '')); $price = ($priceRaw === '') ? 0.0 : (is_numeric($priceRaw) ? round((float)$priceRaw, 2) : -1.0);   // price is optional: blank = 0
        $dup = $pdo->prepare('SELECT 1 FROM items WHERE event_id = ? AND LOWER(name) = LOWER(?) AND id <> ?'); $dup->execute([ev(), $name, $id]);
        if ($name === '' || str_len($name) > 150) flash(t('so.err_item_name'), 'error');
        elseif ($dup->fetchColumn()) flash(t('so.err_item_dup'), 'error');
        elseif ($price < 0 || $price > 99999999) flash(t('items.err_price'), 'error');
        elseif ($action === 'add' && !cat_valid($cat)) flash(t('cset.err_cat'), 'error');
        elseif (pred_ready() && ($predRaw = trim((string)($_POST['pred'] ?? ''))) !== '' && !preg_match('/^\d{1,9}$/', $predRaw)) flash(t('items.err_pred'), 'error');
        elseif ($action === 'add') {
            $pdo->prepare('INSERT INTO items (event_id, category, stall_id, name, price, weight, stock_only) VALUES (?,?,NULL,?,?,0,1)')->execute([ev(), $cat, $name, $price]);
            if (pred_ready() && ($predRaw ?? '') !== '') $pdo->prepare('UPDATE items SET stock_prediction = ? WHERE id = ?')->execute([(int)$predRaw, (int)$pdo->lastInsertId()]);
            flash(t('so.item_added'));
        }
        else {
            $pdo->prepare('UPDATE items SET name = ?, price = ? WHERE id = ? AND event_id = ? AND stock_only = 1')->execute([$name, $price, $id, ev()]);
            if (pred_ready() && isset($_POST['pred'])) $pdo->prepare('UPDATE items SET stock_prediction = ? WHERE id = ? AND event_id = ? AND stock_only = 1')->execute([($predRaw ?? '') === '' ? null : (int)$predRaw, $id, ev()]);
            flash(t('items.updated'));
        }
    } elseif ($action === 'qty') {   // quantity into the godown
        $q = trim((string)($_POST['qty'] ?? ''));
        if (!preg_match('/^\d{1,7}$/', $q) || (int)$q < 1) flash(t('items.err_restock'), 'error');
        else { $pdo->beginTransaction(); $r = $pdo->prepare('UPDATE items SET warehouse_stock = warehouse_stock + ? WHERE id = ? AND event_id = ? AND stock_only = 1'); $r->execute([(int)$q, $id, ev()]); if ($r->rowCount()) wh_log($pdo, $id, (int)$q, 'in'); $pdo->commit(); flash($r->rowCount() ? t('items.restocked', ['n' => (int)$q]) : t('err.access_denied'), $r->rowCount() ? 'success' : 'error'); }
    } elseif ($action === 'links' && sil_ready()) {   // the items this stock item is used for (same event and category, normal items only)
        $st = $pdo->prepare('SELECT category FROM items WHERE id = ? AND event_id = ? AND stock_only = 1'); $st->execute([$id, ev()]); $sc = $st->fetchColumn();
        if ($sc === false) flash(t('err.access_denied'), 'error');
        else {
            $want = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['kids'] ?? [])))));
            $ok = [];
            if ($want) { $v = $pdo->prepare('SELECT id FROM items WHERE event_id = ? AND stock_only = 0 AND category = ? AND id IN (' . implode(',', $want) . ')'); $v->execute([ev(), $sc]); $ok = array_map('intval', $v->fetchAll(PDO::FETCH_COLUMN)); }
            $pdo->beginTransaction();
            try { $pdo->prepare('DELETE FROM stock_item_links WHERE stock_item_id = ?')->execute([$id]); $ins = $pdo->prepare('INSERT INTO stock_item_links (stock_item_id, item_id) VALUES (?,?)'); foreach ($ok as $k) $ins->execute([$id, $k]); $pdo->commit(); flash(t('sf.saved')); }
            catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS stock links] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
        }
    } elseif ($action === 'toggle') {
        $pdo->prepare('UPDATE items SET is_active = 1 - is_active WHERE id = ? AND event_id = ? AND stock_only = 1')->execute([$id, ev()]); flash(t('items.toggled'));
    }
    redirect('super/stock_items.php');
}

$items = $pdo->query('SELECT id, name, price, category, warehouse_stock, is_active' . (pred_ready() ? ', stock_prediction' : ', NULL AS stock_prediction') . ' FROM items WHERE event_id = ' . ev() . ' AND stock_only = 1 ORDER BY is_active DESC, ' . code_order_sql(''))->fetchAll();
$byCat = []; foreach ($items as $i) $byCat[$i['category']][] = $i;
// items a stock item is used for + the normal items of each category (to tick)
$linked = []; $normal = [];
if (sil_ready()) {
    $q = $pdo->prepare('SELECT l.stock_item_id, l.item_id FROM stock_item_links l JOIN items s ON s.id = l.stock_item_id WHERE s.event_id = ?'); $q->execute([ev()]);
    foreach ($q->fetchAll() as $r) $linked[(int)$r['stock_item_id']][(int)$r['item_id']] = true;
    $q = $pdo->prepare('SELECT id, name, category, is_active FROM items WHERE event_id = ? AND stock_only = 0 ORDER BY ' . code_order_sql('')); $q->execute([ev()]);
    foreach ($q->fetchAll() as $r) $normal[$r['category']][] = $r;
}
// report: the quantity ordered per item (stock_order_for), by date and stall
$fFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? (string)$_GET['from'] : ''; $fTo = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? (string)$_GET['to'] : ''; $fStall = (int)($_GET['stall'] ?? 0);
$rep = []; $stallOpts = [];
if (sil_ready()) {
    $q = $pdo->prepare('SELECT id, name FROM stalls WHERE event_id = ? ORDER BY name'); $q->execute([ev()]); $stallOpts = $q->fetchAll();
    $H = (int)DAY_ROLLOVER_HOUR; $w = ' WHERE s.event_id = ?'; $p = [ev()];
    if ($fFrom !== '') { $w .= " AND so.created_at >= DATE_ADD(?, INTERVAL $H HOUR)"; $p[] = $fFrom; }
    if ($fTo !== '') { $w .= " AND so.created_at < DATE_ADD(?, INTERVAL " . (24 + $H) . ' HOUR)'; $p[] = $fTo; }
    if ($fStall > 0) { $w .= ' AND so.stall_id = ?'; $p[] = $fStall; }
    $q = $pdo->prepare('SELECT soi.item_id sid, si.name sname, f.item_name fname, SUM(f.qty) n FROM stock_order_for f JOIN stock_order_items soi ON soi.id = f.stock_order_item_id JOIN stock_orders so ON so.id = soi.stock_order_id JOIN stalls s ON s.id = so.stall_id JOIN items si ON si.id = soi.item_id' . $w . ' GROUP BY soi.item_id, si.name, f.item_name');
    $q->execute($p);
    foreach ($q->fetchAll() as $r) { $rep[(int)$r['sid']]['name'] = $r['sname']; $rep[(int)$r['sid']]['by'][$r['fname']]['o'] = (int)$r['n']; }
    if (saf_ready()) {   // First assign by the Godown Admin
        $w2 = ' WHERE s.event_id = ?'; $p2 = [ev()];
        if ($fFrom !== '') { $w2 .= ' AND a.assign_date >= ?'; $p2[] = $fFrom; }
        if ($fTo !== '') { $w2 .= ' AND a.assign_date <= ?'; $p2[] = $fTo; }
        if ($fStall > 0) { $w2 .= ' AND a.stall_id = ?'; $p2[] = $fStall; }
        $q = $pdo->prepare('SELECT a.item_id sid, si.name sname, f.item_name fname, SUM(f.qty) n FROM stock_assign_for f JOIN stock_first_assign a ON a.id = f.assign_id JOIN stalls s ON s.id = a.stall_id JOIN items si ON si.id = a.item_id' . $w2 . ' GROUP BY a.item_id, si.name, f.item_name');
        $q->execute($p2);
        foreach ($q->fetchAll() as $r) { $rep[(int)$r['sid']]['name'] = $r['sname']; $rep[(int)$r['sid']]['by'][$r['fname']]['a'] = (int)$r['n']; }
    }
    foreach ($rep as $k => $v) $rep[$k]['id'] = (int)$k;   $rep = $rep ? array_column(by_code(array_values($rep), 'id'), null, 'id') : [];
    foreach ($rep as $k => $v) {
        uksort($v['by'], fn($x, $y) => code_name_cmp((string)$x, (string)$y)); $rows = [];
        foreach ($v['by'] as $nm => $x) $rows[] = ['fname' => $nm, 'o' => $x['o'] ?? 0, 'a' => $x['a'] ?? 0, 'n' => ($x['o'] ?? 0) + ($x['a'] ?? 0)];
        $rep[$k]['rows'] = $rows; $rep[$k]['total'] = array_sum(array_column($rows, 'n'));
        $rep[$k]['to'] = array_sum(array_column($rows, 'o')); $rep[$k]['ta'] = array_sum(array_column($rows, 'a'));
    }
}
if (($f = doc_requested()) !== '') {   // Word / PDF of the list
    $blocks = [];
    foreach (cat_all() as $c) if (!empty($byCat[$c])) $blocks[] = ['title' => cat_name($c) . ' (' . count($byCat[$c]) . ')' . (cat_is_on($c) ? '' : ' - ' . t('cset.off')), 'head' => [t('th.item'), t('so.available'), t('th.status')],
        'rows' => array_map(fn($i) => [$i['name'], (int)$i['warehouse_stock'], $i['is_active'] ? t('common.active') : t('users.disabled')], $byCat[$c]), 'align' => ['L', 'R', 'L']];
    if ($rep) { $rows = []; foreach ($rep as $g) { foreach ($g['rows'] as $r) $rows[] = [$g['name'], $r['fname'], (int)$r['o'], (int)$r['a'], (int)$r['n']]; $rows[] = [$g['name'] . ' - ' . t('common.total'), '', (int)$g['to'], (int)$g['ta'], (int)$g['total']]; }
        $blocks[] = ['title' => t('sf.report'), 'head' => [t('so.f_item'), t('sf.for'), t('sf.by_order'), t('sf.by_assign'), t('common.total')], 'rows' => $rows, 'align' => ['L', 'L', 'R', 'R', 'R']]; }
    if (!$blocks) $blocks[] = ['k' => 'text', 'text' => t('items.empty')];
    doc_send($f, t('nav.stock_items'), '', $blocks, 'stock-items-' . date('Y-m-d'));
}
render_header(t('nav.stock_items'), 'stockitems');
?>
<div class="page-head"><h1 class="page-title"><?= e(t('nav.stock_items')) ?></h1><?= doc_bar('super/stock_items.php') ?></div>
<section class="card">
  <h2><?= e(t('so.add_item_title')) ?></h2>
  <form method="post" class="form-row">
    <?= csrf_field() ?><input type="hidden" name="action" value="add">
    <label class="field grow"><span><?= e(t('so.f_item')) ?></span><input name="name" required maxlength="150" placeholder="<?= e(t('so.ph_item')) ?>"></label>
    <label class="field"><span><?= e(t('items.f_price', ['cur' => cur_home()])) ?></span><input type="number" name="price" min="0" step="0.01" inputmode="decimal" placeholder="0" style="max-width:9rem"></label>
    <?php if (pred_ready()): ?><label class="field"><span><?= e(t('items.f_pred')) ?></span><input type="number" name="pred" min="0" step="1" inputmode="numeric" placeholder="0" style="max-width:9rem"></label><?php endif; ?>
    <label class="field"><span><?= e(t('cat.category')) ?></span><select name="cat"><?php foreach (cat_all() as $c): ?><option value="<?= e($c) ?>"><?= e(cat_name($c)) ?></option><?php endforeach; ?></select></label>
    <div class="field-actions"><button class="btn btn-primary"><?= e(t('so.btn_add_item')) ?></button></div>
  </form>
  <p class="muted small"><?= e(t('so.add_item_note')) ?></p>
</section>
<?php foreach (cat_all() as $c): ?>
<section class="card">
  <h2><?= cat_icon($c) ?> <?= e(cat_name($c)) ?> <span class="muted">(<?= count($byCat[$c] ?? []) ?>)</span><?= cat_is_on($c) ? '' : ' <span class="badge b-grey">' . e(t('cset.off')) . '</span>' ?></h2>
  <?php $citems = $byCat[$c] ?? []; if (!$citems): ?><p class="empty"><?= e(t('items.empty')) ?></p><?php else: ?>
  <table class="rtable">
    <thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('so.available')) ?></th><th><?= e(t('th.status')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($citems as $i): ?>
      <tr class="<?= $i['is_active'] ? '' : 'row-off' ?>">
        <td data-label="<?= e(t('th.item')) ?>">
          <form method="post" class="inline-form si-rename"><?= csrf_field() ?><input type="hidden" name="action" value="rename"><input type="hidden" name="id" value="<?= (int)$i['id'] ?>">
            <input name="name" value="<?= e($i['name']) ?>" maxlength="150" required> <input type="number" name="price" min="0" step="0.01" inputmode="decimal" value="<?= (float)$i['price'] > 0 ? e(rtrim(rtrim(number_format((float)$i['price'], 2, '.', ''), '0'), '.')) : '' ?>" placeholder="<?= e(t('th.price')) ?>" aria-label="<?= e(t('items.f_price', ['cur' => cur_home()])) ?>" style="max-width:7rem"> <?php if (pred_ready()): ?><input type="number" name="pred" min="0" step="1" inputmode="numeric" value="<?= $i['stock_prediction'] !== null ? (int)$i['stock_prediction'] : '' ?>" placeholder="<?= e(t('items.pred')) ?>" title="<?= e(t('items.f_pred')) ?>" aria-label="<?= e(t('items.f_pred')) ?>" style="max-width:7rem"> <?php endif; ?><button class="btn btn-ghost btn-sm"><?= e(t('common.save')) ?></button></form></td>
        <td data-label="<?= e(t('so.available')) ?>" class="num"><b><?= number_format((int)$i['warehouse_stock']) ?></b>
          <form method="post" class="inline-form restock"><?= csrf_field() ?><input type="hidden" name="action" value="qty"><input type="hidden" name="id" value="<?= (int)$i['id'] ?>">
            <input type="number" name="qty" min="1" step="1" required placeholder="<?= e(t('items.ph_add')) ?>" inputmode="numeric" aria-label="<?= e(t('items.add_aria')) ?>"> <button class="btn btn-outline btn-sm"><?= e(t('items.add_btn')) ?></button></form></td>
        <td data-label="<?= e(t('th.status')) ?>"><span class="badge <?= $i['is_active'] ? 'b-green' : 'b-grey' ?>"><?= e($i['is_active'] ? t('common.active') : t('users.disabled')) ?></span></td>
        <td class="actions"><?php if (sil_ready()): $kids = $normal[$c] ?? []; $lk = $linked[(int)$i['id']] ?? []; ?>
          <details class="sf-kids"><summary class="btn btn-outline btn-sm">🔗 <?= e(t('sf.items')) ?> (<?= count($lk) ?>)</summary>
            <form method="post" class="sf-form"><?= csrf_field() ?><input type="hidden" name="action" value="links"><input type="hidden" name="id" value="<?= (int)$i['id'] ?>">
              <p class="muted small"><?= e(t('sf.note')) ?></p>
              <?php if (!$kids): ?><p class="empty"><?= e(t('items.empty')) ?></p><?php else: foreach ($kids as $k): ?>
                <label class="sf-opt"><input type="checkbox" name="kids[]" value="<?= (int)$k['id'] ?>"<?= isset($lk[(int)$k['id']]) ? ' checked' : '' ?>> <?= e($k['name']) ?><?= $k['is_active'] ? '' : ' <span class="muted small">(' . e(t('users.disabled')) . ')</span>' ?></label>
              <?php endforeach; ?><button class="btn btn-primary btn-sm"><?= e(t('common.save')) ?></button><?php endif; ?>
            </form></details><?php endif; ?>
          <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int)$i['id'] ?>">
          <button class="btn btn-ghost btn-sm"><?= e($i['is_active'] ? t('users.disable') : t('users.enable')) ?></button></form></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<?php endforeach; ?>
<?php if (sil_ready()): ?>
<section class="card">
  <h2>📊 <?= e(t('sf.report')) ?></h2>
  <p class="muted small"><?= e(t('sf.report_note')) ?></p>
  <form method="get" class="filters">
    <label class="field"><span><?= e(t('ps.from')) ?></span><input type="date" name="from" value="<?= e($fFrom) ?>"></label>
    <label class="field"><span><?= e(t('ps.to')) ?></span><input type="date" name="to" value="<?= e($fTo) ?>"></label>
    <label class="field"><span><?= e(t('ps.stall')) ?></span><select name="stall"><option value="0"><?= e(t('common.all')) ?></option><?php foreach ($stallOpts as $so): ?><option value="<?= (int)$so['id'] ?>"<?= $fStall === (int)$so['id'] ? ' selected' : '' ?>><?= e($so['name']) ?></option><?php endforeach; ?></select></label>
    <div class="field-actions"><button class="btn btn-primary"><?= e(t('common.apply')) ?></button></div>
  </form>
  <?php if (!$rep): ?><p class="empty"><?= e(t('sf.report_none')) ?></p><?php else: foreach ($rep as $g): ?>
    <table class="rtable sf-rep">
      <thead><tr><th><?= e($g['name']) ?></th><th class="num"><?= e(t('sf.by_order')) ?></th><th class="num"><?= e(t('sf.by_assign')) ?></th><th class="num"><?= e(t('common.total')) ?></th></tr></thead>
      <tbody><?php foreach ($g['rows'] as $r): ?><tr><td data-label="<?= e(t('sf.for')) ?>"><?= e(t('sf.for')) ?>: <b><?= e($r['fname']) ?></b></td><td data-label="<?= e(t('sf.by_order')) ?>" class="num"><?= (int)$r['o'] ?></td><td data-label="<?= e(t('sf.by_assign')) ?>" class="num"><?= (int)$r['a'] ?></td><td data-label="<?= e(t('common.total')) ?>" class="num"><b><?= (int)$r['n'] ?></b></td></tr><?php endforeach; ?></tbody>
      <tfoot><tr><td><b><?= e(t('common.total')) ?></b></td><td class="num"><b><?= (int)$g['to'] ?></b></td><td class="num"><b><?= (int)$g['ta'] ?></b></td><td class="num"><b><?= (int)$g['total'] ?></b></td></tr></tfoot>
    </table>
  <?php endforeach; endif; ?>
</section>
<?php endif; ?>
<?php render_footer(); ?>
