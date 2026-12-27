<?php
// Order person, page 2: create the tables of the stall
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['waiter']); $sid = (int)$me['stall_id']; $on = dn_on($sid); $pdo = db();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify(); $a = (string)($_POST['action'] ?? '');
    if (!$on) flash(t('dn.off'), 'error');
    elseif ($a === 'add') {
        $v = trim(digits_ascii((string)($_POST['name'] ?? ''))); $names = [$v];
        if (preg_match('/^(\d{1,3})\s*-\s*(\d{1,3})$/', $v, $m)) $names = (int)$m[1] >= 1 && (int)$m[2] >= (int)$m[1] && (int)$m[2] - (int)$m[1] < 100 ? range((int)$m[1], (int)$m[2]) : [''];   // 1-10 = ten tables
        if ($v === '' || $names === [''] || mb_strlen((string)$names[0]) > 12) flash(t('dn.err_name'), 'error');
        else {
            $n = 0; $ins = $pdo->prepare('INSERT INTO dine_tables (stall_id, name, created_by) VALUES (?,?,?) ON DUPLICATE KEY UPDATE is_active = 1');
            foreach ($names as $x) { $ins->execute([$sid, (string)$x, (int)$me['id']]); if ($ins->rowCount() > 0) $n++; }
            flash($n ? t('dn.added', ['n' => $n]) : t('dn.err_exists'), $n ? 'success' : 'error');
        }
    } elseif ($a === 'del') {
        $id = (int)($_POST['id'] ?? 0);
        dn_tx($pdo, function () use ($pdo, $id, $sid) {
            $q = $pdo->prepare('SELECT 1 FROM dine_tables WHERE id = ? AND stall_id = ? FOR UPDATE'); $q->execute([$id, $sid]); if (!$q->fetchColumn()) return;
            $q = $pdo->prepare('SELECT 1 FROM dine_bills WHERE table_id = ? AND status IN (1,2)'); $q->execute([$id]);
            if ($q->fetchColumn()) { flash(t('dn.err_busy'), 'error'); return; }
            $pdo->prepare('UPDATE dine_tables SET is_active = 0 WHERE id = ?')->execute([$id]); flash(t('dn.deleted'));
        });
    }
    redirect('waiter/tables.php');
}
$tbs = []; if ($on) { $q = $pdo->prepare('SELECT t.id, t.name, EXISTS (SELECT 1 FROM dine_bills b WHERE b.table_id = t.id AND b.status IN (1,2)) AS busy FROM dine_tables t WHERE t.stall_id = ? AND t.is_active = 1 ORDER BY LENGTH(t.name), t.name'); $q->execute([$sid]); $tbs = $q->fetchAll(); }
render_header(t('dn.create'), 'wcreate');
?>
<h1 class="page-title">➕ <?= e(t('dn.create')) ?></h1>
<?php if (!$on): ?><p class="empty card"><?= e(t('dn.off')) ?></p><?php render_footer(); exit; endif; ?>
<section class="card">
  <form method="post" class="form-row"><?= csrf_field() ?><input type="hidden" name="action" value="add">
    <label class="field grow"><span><?= e(t('dn.name')) ?></span><input name="name" required maxlength="12" autocomplete="off" autofocus></label>
    <div class="field-actions"><button class="btn btn-primary"><?= e(t('dn.btn_add')) ?></button></div></form>
  <p class="muted small"><?= e(t('dn.name_note')) ?></p>
</section>
<section class="card"><h2><?= e(t('dn.tables')) ?> <span class="muted">(<?= count($tbs) ?>)</span></h2>
  <?php if (!$tbs): ?><p class="empty"><?= e(t('js.dn_no_tables')) ?></p><?php endif; ?>
  <div class="wt-grid"><?php foreach ($tbs as $x): ?><div class="wt-tile <?= $x['busy'] ? 'open' : '' ?>"><b><?= e($x['name']) ?></b>
    <?php if ($x['busy']): ?><small><?= e(t('js.dn_open')) ?></small><?php else: ?><form method="post" onsubmit="return confirm(<?= e(json_encode(t('dn.del_q', ['t' => $x['name']]), JSON_UNESCAPED_UNICODE)) ?>)"><?= csrf_field() ?><input type="hidden" name="action" value="del"><input type="hidden" name="id" value="<?= (int)$x['id'] ?>"><button class="btn btn-ghost btn-sm">🗑</button></form><?php endif; ?></div><?php endforeach; ?></div>
</section>
<?php render_footer(); ?>
