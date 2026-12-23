<?php
// Stall admin: Take funds. Ask for an amount on a date (editable until the Fund Creator accepts), then the accepted amount shows as Take; enter the Return figure (Tally when the Fund Creator enters the same).
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/fund.php';
require_once __DIR__ . '/../includes/layout.php';
$me = require_login(['stall_admin']);
$pdo = db(); $ready = fund_ready() && fund_notes_ready(); $uid = (int)$me['id']; $sid = (int)$me['stall_id']; $today = business_date();

if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify(); $a = (string)($_POST['action'] ?? ''); $d = (string)($_POST['date'] ?? ''); $cn = fund_post_counts('n'); $amt = ($cn === null || fund_counts_empty($cn)) ? null : (float)fund_counts_total($cn);
    if ($a === 'give_add') {
        if (!fund_valid_date($d)) flash(t('fund.err_date'), 'error');
        elseif ($amt === null) flash(t('fund.err_notes'), 'error');
        else { $pdo->prepare('INSERT INTO fund_gives (event_id, stall_id, admin_id, give_date, amount, ' . fund_cols_list() . ') VALUES (?,?,?,?,?,' . fund_cols_marks() . ')')->execute(array_merge([ev(), $sid, $uid, $d, $amt], fund_cols_vals($cn))); flash(t('fund.req_sent')); }
    } elseif ($a === 'give_edit') {
        if ($amt === null) flash(t('fund.err_notes'), 'error');
        else { $q = $pdo->prepare('UPDATE fund_gives SET amount = ?, ' . fund_cols_set() . ' WHERE id = ? AND admin_id = ? AND accepted = 0'); $q->execute(array_merge([$amt], fund_cols_vals($cn), [(int)($_POST['id'] ?? 0), $uid])); flash($q->rowCount() ? t('fund.updated') : t('fund.err_locked'), $q->rowCount() ? 'success' : 'error'); }
    } elseif ($a === 'give_del') {
        $q = $pdo->prepare('DELETE FROM fund_gives WHERE id = ? AND admin_id = ? AND accepted = 0'); $q->execute([(int)($_POST['id'] ?? 0), $uid]); flash($q->rowCount() ? t('fund.deleted') : t('fund.err_locked'), $q->rowCount() ? 'success' : 'error');
    }
    redirect('stall/funds.php');
}
$grid = $ready ? (fund_grid($pdo, '2000-01-01', '2999-12-31', $uid)[$uid] ?? []) : [];
$pend = [];
if ($ready) { $q = $pdo->prepare('SELECT * FROM fund_gives WHERE admin_id = ? AND accepted = 0 ORDER BY give_date DESC, id DESC'); $q->execute([$uid]); $pend = $q->fetchAll(); }
render_header(t('nav.take_funds'), 'funds');
?>
<h1 class="page-title"><?= e(t('nav.take_funds')) ?></h1>
<?php if (!$ready): ?><div class="card"><p class="empty"><?= e(fund_ready() ? t('fund.not_ready33') : t('fund.not_ready')) ?></p></div><?php else: ?>
<section class="card">
  <h2><?= e(t('fund.request_title')) ?></h2>
  <form method="post" class="fn-form"><?= csrf_field() ?><input type="hidden" name="action" value="give_add">
    <label class="field"><span><?= e(t('th.date')) ?></span><input type="date" name="date" value="<?= e($today) ?>" required></label>
    <div class="field"><span><?= e(t('fund.req_notes_hint')) ?></span><?= fund_notes_inputs('n') ?></div>
    <div class="fn-act"><button class="btn btn-primary"><?= e(t('fund.send')) ?></button></div>
  </form>
</section>
<?php if ($pend): ?>
<section class="card">
  <h2><?= e(t('fund.pending')) ?> <span class="muted">(<?= count($pend) ?>)</span></h2>
  <?php foreach ($pend as $p): ?>
    <form method="post" class="fn-req"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
      <div class="fn-req-head"><b><?= e(fmt_date(strtotime($p['give_date']))) ?></b></div>
      <?= fund_notes_inputs('n', fund_row_counts($p)) ?>
      <div class="fn-req-act"><button class="btn btn-outline btn-sm" name="action" value="give_edit"><?= e(t('common.save')) ?></button>
        <button class="btn btn-ghost btn-sm" name="action" value="give_del" onclick="return confirm('<?= e(t('fund.confirm_del')) ?>')">🗑</button></div>
    </form>
  <?php endforeach; ?>
  <p class="muted small"><?= e(t('fund.pending_note')) ?></p>
</section>
<?php endif; ?>
<section class="card">
  <h2><?= e(t('fund.take_return')) ?></h2>
  <p class="muted small"><?= e(t('fund.blind_note')) ?></p>
  <?php if (!$grid): ?><p class="empty"><?= e(t('fund.no_data')) ?></p><?php else: ?>
  <?php $tt = 0; $tr = 0; foreach ($grid as $d => $x): $st = fund_status($x['acc'], $x['got']); $tt += $x['acc']; $tr += (float)$x['got']; ?>
    <details class="fn-admin fn-dayd">
      <summary><span class="fn-an"><b><?= e(fmt_date(strtotime($d))) ?></b></span><?= $st === '' ? '' : fund_badge($st) ?></summary>
      <div class="fn-body fn-body1"><?= fund_notes_view([$x['accn'] ?? [], $x['gotn'] ?? []], [t('fund.take'), t('fund.return')]) ?></div>
    </details>
  <?php endforeach; ?>
  <div class="fn-box fn-day fn-grand"><div class="fn-day-h"><b><?= e(t('common.total')) ?></b></div>
    <div class="fn-sumrow"><span><?= e(t('fund.take')) ?></span><b><?= e(money($tt)) ?></b></div><div class="fn-sumrow"><span><?= e(t('fund.return')) ?></span><b><?= e(money($tr)) ?></b></div></div>
  <?php endif; ?>
</section>
<?php endif; render_footer(['fund.js']); ?>
