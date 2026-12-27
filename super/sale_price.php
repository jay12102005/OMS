<?php
// Super admin Settings > Countries > Define sale price: every item of the section in rows, every country in columns.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/settings_ui.php';
require_login(['super_admin']);
$pdo = db(); $list = ctry_ensure();
if (!$list) redirect('super/settings_country.php');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {   // data = {item: {country: [price, packing]}} : only the boxes that were changed, so two people can work at the same time
    csrf_verify(); $d = json_decode((string)($_POST['data'] ?? ''), true); $ok = []; $bad = '';
    $mine = array_column($pdo->query('SELECT id, name FROM items WHERE event_id = ' . ev())->fetchAll(), 'name', 'id');
    $num = function ($v) { $v = str_replace(',', '.', digits_ascii(trim((string)$v))); if ($v === '') return 0.0; return preg_match('/^\d{1,8}(\.\d{1,2})?$/', $v) ? (float)$v : null; };
    foreach (is_array($d) ? $d : [] as $iid => $cs) foreach (is_array($cs) ? $cs : [] as $cid => $v) {
        if (!isset($mine[(int)$iid], $list[(int)$cid]) || !is_array($v)) continue;
        $p = array_key_exists(0, $v) && $v[0] !== null ? $num($v[0]) : false; $k = array_key_exists(1, $v) && $v[1] !== null ? $num($v[1]) : false;   // false = not changed
        if ($p === null || $k === null) { $bad = $mine[(int)$iid] . ' (' . $list[(int)$cid]['name'] . ')'; break 2; }
        $ok[] = [(int)$iid, (int)$cid, $p, $k];
    }
    if ($bad !== '') flash(t('cp.err_price', ['name' => $bad]), 'error');
    elseif (!$ok) flash(t('cp.nothing'), 'error');
    else {
        $pdo->beginTransaction();
        try {
            foreach ($ok as [$iid, $cid, $p, $k]) {
                if ((int)$list[$cid]['is_default']) { if ($p !== false) $pdo->prepare('UPDATE items SET price = ? WHERE id = ? AND event_id = ?')->execute([$p, $iid, ev()]); continue; }
                $pdo->prepare('INSERT INTO item_prices (item_id, country_id, price, pack_charge) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE ' . implode(', ', array_merge($p !== false ? ['price = VALUES(price)'] : [], $k !== false ? ['pack_charge = VALUES(pack_charge)'] : []) ?: ['price = price']))
                    ->execute([$iid, $cid, $p === false ? 0 : $p, $k === false ? 0 : $k]);
            }
            $pdo->commit(); flash(t('cp.prices_saved', ['n' => count($ok)]));
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS sale price] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
    }
    redirect('super/sale_price.php');
}
$items = $pdo->query('SELECT id, name, category, price, pack_charge, stock_only, is_active, ' . (barcode_ready() ? 'barcode' : 'NULL AS barcode') . ' FROM items WHERE event_id = ' . ev() . ' AND is_active = 1 ORDER BY stock_only, category, name, id')->fetchAll();
$ex = []; foreach ($pdo->query('SELECT p.* FROM item_prices p JOIN items i ON i.id = p.item_id WHERE i.event_id = ' . ev())->fetchAll() as $r) $ex[(int)$r['item_id']][(int)$r['country_id']] = $r;
$cats = array_values(array_unique(array_filter(array_column($items, 'category'), 'cat_valid')));
$f = fn($v) => (float)$v > 0 ? rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.') : '';
render_header(t('cp.title'), 'settings');
settings_tabs('country');
?>
<div class="page-head"><h1 class="page-title">🏷️ <?= e(t('cp.title')) ?></h1><a class="btn btn-ghost btn-sm" href="<?= e(url('super/settings_country.php')) ?>">← <?= e(t('set.country')) ?></a></div>
<section class="card">
  <p class="muted small"><?= e(t('cp.price_note')) ?></p>
  <div class="cp-tools">
    <input type="search" id="cpQ" placeholder="<?= e(t('items.search_ph')) ?>" autocomplete="off">
    <select id="cpC" aria-label="<?= e(t('cat.category')) ?>"><option value=""><?= e(t('common.all')) ?></option><?php foreach ($cats as $c): ?><option value="<?= e($c) ?>"><?= e(cat_name($c)) ?></option><?php endforeach; ?></select>
    <label class="gdr-cat"><input type="checkbox" id="cpE"> <?= e(t('cp.only_empty')) ?></label>
  </div>
  <?php if (!$items): ?><p class="empty"><?= e(t('items.empty')) ?></p><?php else: ?>
  <form method="post" id="cpForm"><?= csrf_field() ?><input type="hidden" name="data" value="">
  <div class="cp-wrap"><table class="cp-table" id="cpT">
    <thead><tr><th><?= e(t('th.item')) ?></th><?php foreach ($list as $c): ?><th><?= e($c['name']) ?><small><?= e($c['currency']) ?></small></th><?php endforeach; ?></tr></thead><tbody>
    <?php foreach ($items as $i): $iid = (int)$i['id']; $pk = (float)$i['pack_charge'] > 0; $so = (int)$i['stock_only'] === 1; ?>
      <tr data-c="<?= e($i['category']) ?>" data-s="<?= e(mb_strtolower($i['name'] . ' ' . $i['barcode'])) ?>"<?= $so ? ' data-so="1"' : '' ?>>
        <td><b><?= e($i['name']) ?></b><small><?php if ((string)$i['barcode'] !== ''): ?><span class="mono"><?= e($i['barcode']) ?></span> · <?php endif; ?><?= e(cat_valid($i['category']) ? cat_name($i['category']) : '') ?><?= $so ? ' · ' . e(t('cp.stock_only')) : '' ?></small></td>
        <?php foreach ($list as $cid => $c): $home = (int)$c['is_default'] === 1; $r = $ex[$iid][$cid] ?? null; $v = $f($home ? $i['price'] : ($r['price'] ?? 0)); $k = $f($r['pack_charge'] ?? 0); ?>
        <td><input type="text" inputmode="decimal" maxlength="11" autocomplete="off" data-i="<?= $iid ?>" data-k="<?= $cid ?>" data-f="0" data-o="<?= e($v) ?>" value="<?= e($v) ?>" aria-label="<?= e($i['name'] . ' ' . $c['name']) ?>">
          <?php if ($pk): ?><span class="cp-pk" title="<?= e(t('cp.packing')) ?>">📦 <?php if ($home): ?><?= e($f($i['pack_charge'])) ?><?php else: ?><input type="text" inputmode="decimal" maxlength="11" autocomplete="off" data-i="<?= $iid ?>" data-k="<?= $cid ?>" data-f="1" data-o="<?= e($k) ?>" value="<?= e($k) ?>" aria-label="<?= e(t('cp.packing') . ' ' . $i['name'] . ' ' . $c['name']) ?>"><?php endif; ?></span><?php endif; ?></td>
        <?php endforeach; ?>
      </tr>
    <?php endforeach; ?></tbody></table></div>
  <p class="empty" id="cpNone" hidden><?= e(t('cp.no_match')) ?></p>
  <div class="cp-save"><span id="cpN" class="muted"></span><button class="btn btn-primary btn-lg" id="cpS" disabled><?= e(t('common.save')) ?></button></div>
  </form>
  <?php endif; ?>
</section>
<script>(function(){
  var T=document.getElementById('cpT');if(!T)return;
  var q=document.getElementById('cpQ'),c=document.getElementById('cpC'),em=document.getElementById('cpE'),F=document.getElementById('cpForm'),S=document.getElementById('cpS'),N=document.getElementById('cpN'),sent=false;
  var L=<?= json_encode(['n' => t('cp.changed'), 'bad' => t('cp.err_num')], JSON_UNESCAPED_UNICODE) ?>;
  var val=function(x){return x.value.trim().replace(',','.');},bad=function(x){return !/^(\d{1,8}(\.\d{0,2})?)?$/.test(val(x));};
  function mark(x){var v=val(x);x.classList.toggle('cp-ch',v!==x.dataset.o);x.classList.toggle('cp-bad',bad(x));x.classList.toggle('cp-no',x.dataset.f==='0'&&!(parseFloat(v)>0)&&!x.closest('tr').dataset.so);}
  function count(){var n=T.querySelectorAll('input.cp-ch').length;S.disabled=!n;N.textContent=n?L.n.replace('{n}',n):'';}
  function filt(){var v=q.value.trim().toLowerCase(),any=false;Array.prototype.forEach.call(T.tBodies[0].rows,function(r){var on=(!v||r.dataset.s.indexOf(v)>-1)&&(!c.value||r.dataset.c===c.value)&&(!em.checked||!!r.querySelector('input.cp-no'));r.hidden=!on;any=any||on;});document.getElementById('cpNone').hidden=any;}
  Array.prototype.forEach.call(T.querySelectorAll('input'),mark);count();
  T.addEventListener('input',function(e){mark(e.target);count();});
  T.addEventListener('focusin',function(e){if(e.target.select)e.target.select();});
  T.addEventListener('keydown',function(e){var x=e.target,d=e.key==='Enter'||e.key==='ArrowDown'?1:e.key==='ArrowUp'?-1:0;if(!d||x.tagName!=='INPUT')return;e.preventDefault();   // Enter / arrows: the same country of the next item
    var r=x.closest('tr');do{r=d>0?r.nextElementSibling:r.previousElementSibling;if(!r)return;var y=r.hidden?null:r.querySelector('input[data-k="'+x.dataset.k+'"][data-f="'+x.dataset.f+'"]');}while(!y);y.focus();});
  [q,em].forEach(function(x){x.addEventListener('input',filt);});c.addEventListener('change',filt);
  F.addEventListener('submit',function(e){var b=T.querySelector('input.cp-bad');if(b){e.preventDefault();q.value='';c.value='';em.checked=false;filt();b.focus();alert(L.bad);return;}
    var o={};Array.prototype.forEach.call(T.querySelectorAll('input.cp-ch'),function(x){var i=o[x.dataset.i]=o[x.dataset.i]||{},k=i[x.dataset.k]=i[x.dataset.k]||[null,null];k[+x.dataset.f]=val(x).replace(/\.$/,'');});F.elements.data.value=JSON.stringify(o);sent=true;});
  window.addEventListener('beforeunload',function(e){if(!sent&&!S.disabled){e.preventDefault();e.returnValue='';}});
})();</script>
<?php render_footer(); ?>
