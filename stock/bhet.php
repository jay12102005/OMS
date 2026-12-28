<?php
// Godown Management: BHET (offering) from the GODOWN stock. Pick the items + qty (the value = qty x price is shown), press Next, take a photo, submit.
// The qty leaves the godown stock (items.warehouse_stock) at once. The record is for the super admin's "Bhet records" page (Godown Bhet); no report uses it.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/items.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['stock']);
$pdo = db();
$ready = gbhet_ready();
$self = 'stock/bhet.php';

if ($ready && isset($_GET['photo'])) gbhet_send_photo((int)$_GET['photo']);

// the items that are in the godown (stock > 0), per category
$data = []; $byId = [];
if ($ready) {
    $q = $pdo->prepare('SELECT id, name, ' . item_code_sel('') . 'category, price, warehouse_stock AS stock FROM items WHERE event_id = ? AND is_active = 1 AND warehouse_stock > 0 ORDER BY category, ' . code_order_sql('')); $q->execute([ev()]);
    foreach ($q->fetchAll() as $r) { $data[$r['category']][] = $r; $byId[(int)$r['id']] = $r; }
}

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $lines = [];
    foreach ((array)($_POST['qty'] ?? []) as $id => $q) {
        $id = (int)$id; $q = trim((string)$q);
        if ($q === '' || !isset($byId[$id])) continue;
        if (!preg_match('/^\d{1,6}$/', $q)) { $lines = null; break; }
        if ((int)$q > 0) $lines[$id] = (int)$q;
    }
    $photo = null;
    if ($lines === null) flash(t('so.err_qty'), 'error');
    elseif (!$lines) flash(t('bhet.err_empty'), 'error');
    elseif (!($photo = bhet_save_photo($_FILES['photo'] ?? []))) flash(t('bhet.err_photo'), 'error');
    else {
        $pdo->beginTransaction();
        try {
            ksort($lines); $total = 0.0;
            $take = $pdo->prepare('UPDATE items SET warehouse_stock = warehouse_stock - ? WHERE id = ? AND event_id = ? AND warehouse_stock >= ?');
            foreach ($lines as $id => $q) {
                $take->execute([$q, $id, ev(), $q]);
                if ($take->rowCount() !== 1) {
                    $left = $pdo->prepare('SELECT warehouse_stock FROM items WHERE id = ? AND event_id = ?'); $left->execute([$id, ev()]); $left = (int)$left->fetchColumn();
                    throw new RuntimeException($left < 1 ? t('gbhet.err_none', ['name' => $byId[$id]['name']]) : t('gbhet.err_only', ['name' => $byId[$id]['name'], 'n' => $left]));
                }
                wh_log($pdo, (int)$id, (int)$q, 'out');
                $total += $q * (float)$byId[$id]['price'];
            }
            $pdo->prepare('INSERT INTO godown_bhet_records (event_id, created_by, total_value, photo) VALUES (?,?,?,?)')->execute([ev(), $me['id'], round($total, 2), $photo]);
            $rid = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare('INSERT INTO godown_bhet_items (bhet_id, item_id, item_name, qty, price) VALUES (?,?,?,?,?)');
            foreach ($lines as $id => $q) $ins->execute([$rid, $id, $byId[$id]['name'], $q, (float)$byId[$id]['price']]);
            $pdo->commit();
            flash(t('gbhet.placed', ['id' => seq_no('godown_bhet_records', $rid), 'v' => money($total)]));
        } catch (RuntimeException $e) { $pdo->rollBack(); @unlink(bhet_dir() . '/' . $photo); flash($e->getMessage(), 'error');
        } catch (Throwable $e) { $pdo->rollBack(); @unlink(bhet_dir() . '/' . $photo); error_log('[OMS bhet] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
    }
    redirect($self);
}

$hist = [];
if ($ready) {
    $day = day_pick(); $par = [ev()]; $dw = day_sql('r.created_at', $day, $par);
    $q = $pdo->prepare('SELECT r.*, u.name AS by_name FROM godown_bhet_records r JOIN users u ON u.id = r.created_by WHERE r.event_id = ?' . $dw . ' ORDER BY r.id DESC LIMIT 200'); $q->execute($par); $hist = $q->fetchAll();
}
render_header(t('gbhet.menu'), 'gbhet');
?>
<h1 class="page-title">🙏 <?= e(t('gbhet.title')) ?></h1>
<?php if (!$ready): ?><p class="alert alert-error"><?= e(t('gbhet.sql_needed')) ?></p><?php else: ?>
<form method="post" enctype="multipart/form-data" id="bhForm" class="bh-form">
  <?= csrf_field() ?>
  <div id="bhStep1">
    <p class="muted small"><?= e(t('bhet.hint')) ?></p>
    <?php if (!$data): ?><p class="empty card"><?= e(t('gbhet.no_stock')) ?></p><?php endif; ?>
    <?php foreach ($data as $c => $rows): ?>
    <section class="card">
      <h2><?= cat_icon($c) ?> <?= e(cat_name($c)) ?></h2>
      <div class="sm-wrap"><table class="sm-table bh-table">
        <thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.price')) ?></th><th class="num"><?= e(t('th.stock')) ?></th><th class="num"><?= e(t('th.qty')) ?></th><th class="num"><?= e(t('bhet.th_val')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): $stk = max(0, (int)$r['stock']); ?>
          <tr data-name="<?= e($r['name']) ?>" data-price="<?= e((float)$r['price']) ?>">
            <td><b><?= e($r['name']) ?></b><?= item_code_tag($r) ?></td>
            <td class="num"><?= e(money($r['price'])) ?></td>
            <td class="num"><?= number_format($stk) ?></td>
            <td class="num"><input type="number" class="bh-q" name="qty[<?= (int)$r['id'] ?>]" min="0" max="<?= $stk ?>" step="1" inputmode="numeric" placeholder="0" <?= $stk < 1 ? 'disabled' : '' ?>></td>
            <td class="num bh-v">–</td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    </section>
    <?php endforeach; ?>
    <div class="bh-bar"><span><?= e(t('bhet.total')) ?>: <b id="bhTot1"><?= e(money(0)) ?></b></span>
      <button type="button" class="btn btn-primary" id="bhNext"><?= e(t('bhet.next')) ?> →</button></div>
    <p class="alert alert-error" id="bhErr" hidden></p>
  </div>

  <div id="bhStep2" hidden>
    <section class="card">
      <h2><?= e(t('bhet.review')) ?></h2>
      <div class="sm-wrap"><table class="sm-table"><thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.qty')) ?></th><th class="num"><?= e(t('bhet.th_val')) ?></th></tr></thead><tbody id="bhRev"></tbody>
        <tfoot><tr><th colspan="2"><?= e(t('bhet.total')) ?></th><th class="num" id="bhTot2"></th></tr></tfoot></table></div>
    </section>
    <section class="card">
      <h2>📷 <?= e(t('bhet.photo')) ?></h2>
      <p class="muted small"><?= e(t('bhet.photo_hint')) ?></p>
      <input type="file" name="photo" id="bhPhoto" accept="image/*" capture="environment" hidden>
      <button type="button" class="btn btn-primary" id="bhCam">📷 <?= e(t('bhet.take')) ?></button>
      <div class="bh-prev" id="bhPrev" hidden><img id="bhImg" alt=""></div>
    </section>
    <div class="bh-bar"><button type="button" class="btn btn-ghost" id="bhBack">← <?= e(t('bhet.back')) ?></button>
      <button class="btn btn-primary" id="bhSubmit" hidden onclick="this.disabled=true;this.form.submit();return false"><?= e(t('bhet.submit')) ?></button></div>
  </div>
</form>

<section class="card">
  <h2><?= e(t('bhet.history')) ?></h2>
<?= day_bar($day) ?>
  <?php if (!$hist): ?><p class="empty"><?= e(t('bhet.none')) ?></p><?php endif; ?>
  <?php if ($hist): $hi = []; $iq = $pdo->query('SELECT * FROM godown_bhet_items WHERE bhet_id IN (' . implode(',', array_map('intval', array_column($hist, 'id'))) . ') ORDER BY id'); foreach (by_code($iq->fetchAll()) as $x) $hi[$x['bhet_id']][] = $x; ?>
  <div class="bh-hist">
    <?php foreach ($hist as $h): ?>
    <div class="bh-rec"><a href="<?= e(url('stock/bhet.php?photo=' . (int)$h['id'])) ?>" target="_blank"><img loading="lazy" src="<?= e(url('stock/bhet.php?photo=' . (int)$h['id'])) ?>" alt=""></a>
      <div><b>#<?= seq_no('godown_bhet_records', (int)$h['id']) ?></b> · <?= e(fmt_dt(strtotime($h['created_at']))) ?> · <?= e($h['by_name']) ?>
        <div class="muted small"><?php foreach ($hi[$h['id']] ?? [] as $x): ?><?= e($x['item_name']) ?> × <?= (int)$x['qty'] ?>; <?php endforeach; ?></div>
        <b><?= e(money($h['total_value'])) ?></b></div></div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>
<script>(function(){
  var f=document.getElementById('bhForm');if(!f)return;
  var s1=document.getElementById('bhStep1'),s2=document.getElementById('bhStep2'),err=document.getElementById('bhErr');
  var inp=f.querySelectorAll('.bh-q'),ph=document.getElementById('bhPhoto'),sub=document.getElementById('bhSubmit');
  function cur(){return '<?= e(cur_pre(cur_home())) ?>';}
  function fm(n){return cur()+n.toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2});}
  function calc(){var t=0;inp.forEach(function(i){var tr=i.closest('tr'),q=parseInt(i.value||'0',10)||0,v=q*parseFloat(tr.dataset.price);tr.querySelector('.bh-v').textContent=q>0?fm(v):'–';t+=v;});document.getElementById('bhTot1').textContent=fm(t);return t;}
  inp.forEach(function(i){i.addEventListener('input',calc);});
  document.getElementById('bhNext').addEventListener('click',function(){
    var rows=[],t=0,bad=null;
    inp.forEach(function(i){var q=i.value===''?0:Number(i.value),tr=i.closest('tr'),mx=parseInt(i.max,10);
      if(q<0||q%1!==0||q>mx){bad=tr.dataset.name+' (max '+mx+')';}
      if(q>0){rows.push([tr.dataset.name,q,q*parseFloat(tr.dataset.price)]);t+=q*parseFloat(tr.dataset.price);}});
    if(bad){err.textContent=<?= json_encode(t('bhet.err_qty'), JSON_UNESCAPED_UNICODE) ?>+' '+bad;err.hidden=false;return;}
    if(!rows.length){err.textContent=<?= json_encode(t('bhet.err_empty'), JSON_UNESCAPED_UNICODE) ?>;err.hidden=false;return;}
    err.hidden=true;
    var tb=document.getElementById('bhRev');tb.textContent='';
    rows.forEach(function(r){var tr=document.createElement('tr');[r[0],r[1],fm(r[2])].forEach(function(x,k){var td=document.createElement('td');if(k)td.className='num';td.textContent=x;tr.appendChild(td);});tb.appendChild(tr);});
    document.getElementById('bhTot2').textContent=fm(t);
    s1.hidden=true;s2.hidden=false;window.scrollTo(0,0);
  });
  document.getElementById('bhBack').addEventListener('click',function(){s2.hidden=true;s1.hidden=false;});
  document.getElementById('bhCam').addEventListener('click',function(){ph.click();});
  ph.addEventListener('change',function(){
    var fl=ph.files&&ph.files[0];
    if(!fl){sub.hidden=true;document.getElementById('bhPrev').hidden=true;return;}
    var im=document.getElementById('bhImg');im.src=URL.createObjectURL(fl);document.getElementById('bhPrev').hidden=false;sub.hidden=false;
  });
})();</script>
<?php endif; ?>
<?php render_footer(); ?>
