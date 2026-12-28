<?php
// Super admin Settings > Countries & sale price: the countries with their currency. The prices are typed on super/sale_price.php.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/settings_ui.php';
require_login(['super_admin']);
$pdo = db();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify(); $a = (string)($_POST['action'] ?? ''); $id = (int)($_POST['id'] ?? 0); $all = ctry_ensure();
    if (!ctry_ready()) flash(t('cp.err_sql'), 'error');
    elseif ($a === 'save') {
        $n = trim(preg_replace('/\s+/u', ' ', (string)($_POST['name'] ?? ''))); $c = trim(preg_replace('/\s+/u', ' ', (string)($_POST['currency'] ?? '')));
        $dup = false; foreach ($all as $r) if ((int)$r['id'] !== $id && mb_strtolower($r['name']) === mb_strtolower($n)) $dup = true;
        if ($id && !isset($all[$id])) flash(t('err.access_denied'), 'error');
        elseif ($n === '' || mb_strlen($n) > 60) flash(t('cp.err_name'), 'error');
        elseif ($c === '' || mb_strlen($c) > 8 || preg_match('/[\d<>"\']/', $c)) flash(t('cp.err_cur'), 'error');
        elseif ($dup) flash(t('cp.err_dup', ['name' => $n]), 'error');
        else {
            try {
                if ($id) $pdo->prepare('UPDATE countries SET name = ?, currency = ? WHERE id = ? AND event_id = ?')->execute([$n, $c, $id, ctry_ev()]);
                else $pdo->prepare('INSERT INTO countries (event_id, name, currency) VALUES (?,?,?)')->execute([ctry_ev(), $n, $c]);
                flash(t($id ? 'cp.saved' : 'cp.added', ['name' => $n]));
            } catch (PDOException $e) { if ((int)($e->errorInfo[1] ?? 0) !== 1062) throw $e; flash(t('cp.err_dup', ['name' => $n]), 'error'); }
        }
    } elseif ($a === 'delete' && isset($all[$id])) {
        $q = $pdo->prepare('SELECT GROUP_CONCAT(name ORDER BY name SEPARATOR \', \') FROM stalls WHERE country_id = ?'); $q->execute([$id]); $used = (string)$q->fetchColumn();
        if ((int)$all[$id]['is_default']) flash(t('cp.err_home'), 'error');
        elseif ($used !== '') flash(t('cp.err_used', ['stalls' => $used]), 'error');
        else { $pdo->prepare('DELETE FROM countries WHERE id = ? AND event_id = ? AND is_default = 0')->execute([$id, ctry_ev()]); if (mp_ready()) $pdo->prepare('DELETE FROM item_multi_prices WHERE country_id = ?')->execute([$id]); flash(t('cp.deleted', ['name' => $all[$id]['name']])); }
    }
    redirect('super/settings_country.php');
}
$list = ctry_ensure(); $use = [];
if ($list) {   // the stalls of every country (Food + Book)
    $home = (int)(ctry_home()['id'] ?? 0); $evs = array_filter([ctry_ev(), section_ready() ? book_twin_of(ctry_ev()) : 0]);
    foreach ($pdo->query('SELECT name, country_id FROM stalls WHERE is_active = 1 AND event_id IN (' . implode(',', array_map('intval', $evs)) . ') ORDER BY event_id, name')->fetchAll() as $r) $use[isset($list[(int)$r['country_id']]) ? (int)$r['country_id'] : $home][] = $r['name'];
}
$ed = $list[(int)($_GET['edit'] ?? 0)] ?? null;
render_header(t('set.country'), 'settings');
settings_tabs('country');
?>
<div class="page-head"><h1 class="page-title">🌍 <?= e(t('set.country')) ?></h1><?php if ($list): ?><a class="btn btn-primary" href="<?= e(url('super/sale_price.php')) ?>">🏷️ <?= e(t('cp.btn_price')) ?></a><?php endif; ?></div>
<?php if (!ctry_ready()): ?><section class="card"><p class="alert alert-error"><?= e(t('cp.err_sql')) ?></p></section><?php else: ?>
<section class="card" id="cForm">
  <h2><?= e(t($ed ? 'cp.edit' : 'cp.add')) ?></h2>
  <form method="post" class="form-row" action="<?= e(url('super/settings_country.php')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)($ed['id'] ?? 0) ?>">
    <label class="field grow"><span><?= e(t('cp.country')) ?></span><input name="name" id="cName" list="cList" required maxlength="60" autocomplete="off" value="<?= e($ed['name'] ?? '') ?>"></label>
    <label class="field"><span><?= e(t('cp.currency')) ?></span><input name="currency" id="cCur" required maxlength="8" autocomplete="off" placeholder="$ / AED" value="<?= e($ed['currency'] ?? '') ?>"></label>
    <div class="field-actions"><button class="btn btn-primary"><?= e(t($ed ? 'common.save' : 'cp.btn_add')) ?></button><?php if ($ed): ?> <a class="btn btn-ghost" href="<?= e(url('super/settings_country.php')) ?>"><?= e(t('common.cancel')) ?></a><?php endif; ?></div>
  </form>
  <datalist id="cList"><?php foreach (CTRY_LIST as $n => $c): ?><option value="<?= e($n) ?>"><?= e($c) ?></option><?php endforeach; ?></datalist>
  <p class="muted small"><?= e(t('cp.add_note')) ?></p>
</section>
<section class="card">
  <h2><?= e(t('cp.list')) ?> <span class="muted">(<?= count($list) ?>)</span></h2>
  <table class="rtable"><thead><tr><th><?= e(t('cp.country')) ?></th><th><?= e(t('cp.currency')) ?></th><th><?= e(t('cp.stalls')) ?></th><th></th></tr></thead><tbody>
  <?php foreach ($list as $id => $r): ?>
    <tr><td data-label="<?= e(t('cp.country')) ?>"><b><?= e($r['name']) ?></b><?= (int)$r['is_default'] ? ' <span class="badge b-green">' . e(t('cp.home')) . '</span>' : '' ?></td>
      <td data-label="<?= e(t('cp.currency')) ?>"><b><?= e($r['currency']) ?></b></td>
      <td data-label="<?= e(t('cp.stalls')) ?>"><?php foreach ($use[$id] ?? [] as $n): ?><span class="badge b-blue"><?= e($n) ?></span> <?php endforeach; ?><?= empty($use[$id]) ? '<span class="muted">—</span>' : '' ?></td>
      <td class="actions"><a class="btn btn-ghost btn-sm" href="<?= e(url('super/settings_country.php?edit=' . $id)) ?>"><?= e(t('common.edit')) ?></a>
        <?php if (!(int)$r['is_default']): ?><form method="post" class="inline" onsubmit="return confirm(<?= e(json_encode(t('cp.confirm_del', ['name' => $r['name']]), JSON_UNESCAPED_UNICODE)) ?>)"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $id ?>"><button class="btn btn-ghost btn-sm">🗑</button></form><?php endif; ?></td></tr>
  <?php endforeach; ?></tbody></table>
  <p class="muted small"><?= e(t('cp.list_note')) ?></p>
</section>
<script>(function(){var n=document.getElementById('cName'),c=document.getElementById('cCur'),L=<?= json_encode(CTRY_LIST, JSON_UNESCAPED_UNICODE) ?>,last='';   // a known country fills its currency
  if(n)n.addEventListener('input',function(){var v=L[n.value.trim()];if(v&&(c.value===''||c.value===last)){c.value=v;last=v;}});})();</script>
<?php endif; ?>
<?php render_footer(); ?>
