<?php
// Auditor: his own audits (item wise difference and its amount)
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['auditor']);
$pdo = db();
$ok = fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
$to = $ok($_GET['to'] ?? '') ? $_GET['to'] : business_date();
$from = $ok($_GET['from'] ?? '') ? $_GET['from'] : date('Y-m-d', strtotime($to . ' -6 day'));
$openId = (int)($_GET['id'] ?? 0);
$stalls = audit_ready() ? auditor_stall_ids((int)$me['id']) : [];
$sel = (int)($_GET['stall'] ?? 0);
$ids = $sel && in_array($sel, $stalls, true) ? [$sel] : $stalls;
if ($openId > 0) { $q = $pdo->prepare('SELECT audit_date FROM audits WHERE id = ? AND auditor_id = ?'); $q->execute([$openId, (int)$me['id']]); $d = $q->fetchColumn(); if ($d) { if ($d < $from) $from = $d; if ($d > $to) $to = $d; } }
$audits = $ids ? audit_fetch($pdo, $ids, $from, $to, (int)$me['id']) : [];
$names = $stalls ? array_column($pdo->query('SELECT id, name FROM stalls WHERE id IN (' . implode(',', array_map('intval', $stalls)) . ')')->fetchAll(), 'name', 'id') : [];
render_header(t('au.report'), 'auditrep');
?>
<div class="page-head"><h1 class="page-title">📋 <?= e(t('au.report')) ?></h1><a class="btn btn-primary btn-sm" href="<?= e(url('auditor/index.php')) ?>">🔎 <?= e(t('au.menu')) ?></a></div>
<form method="get" class="card filters">
  <?php if (count($stalls) > 1): ?><label class="field"><span><?= e(t('common.stall')) ?></span><select name="stall"><option value=""><?= e(t('mx.all_stalls')) ?></option>
    <?php foreach ($stalls as $sidx): ?><option value="<?= (int)$sidx ?>" <?= $sel === (int)$sidx ? 'selected' : '' ?>><?= e($names[$sidx] ?? $sidx) ?></option><?php endforeach; ?></select></label><?php endif; ?>
  <label class="field"><span><?= e(t('rep.from')) ?></span><input type="date" name="from" value="<?= e($from) ?>"></label>
  <label class="field"><span><?= e(t('rep.to')) ?></span><input type="date" name="to" value="<?= e($to) ?>"></label>
  <div class="field-actions"><button class="btn btn-primary"><?= e(t('common.apply')) ?></button></div>
</form>
<?php render_audit_report($audits, $openId, false); ?>
<?php render_footer(); ?>
