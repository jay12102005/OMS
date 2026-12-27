<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/cash_day.php';
$me = require_login(['cash']);
$pdo = db();
$st = $pdo->prepare("SELECT * FROM stalls WHERE id = ? AND event_id = ? AND type = 'food' AND is_active = 1"); $st->execute([(int)($_GET['stall'] ?? 0), ev()]);
$stall = $st->fetch();
$n = (int)($_GET['r'] ?? 0); $cat = $_GET['cat'] ?? '';
if (!$stall || !cash_round($n) || !in_array($cat, cash_stall_cats((int)$stall['id']), true)) redirect('cash/stalls.php?type=food');
$sid = (int)$stall['id'];
[$date, $edit] = cash_work_date($sid, (string)($_GET['date'] ?? $_POST['date'] ?? ''));   // today, or a past day the super admin allowed to edit
$dq = $edit ? '&date=' . $date : '';
$back = 'cash/round.php?stall=' . $sid . '&r=' . $n . $dq;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    // Server-side rules: the round must be open right now, the day must not be submitted, and an entry can be submitted only once (no edit)
    if (cash_date_moved((string)($_POST['date'] ?? ''), $date)) flash(t('cd.err_moved'), 'error');
    elseif (!$edit && round_state($date, $n) !== 'open') flash(t('cash.round_closed'), 'error');
    elseif (!$edit && cash_day_row($pdo, $sid, $date)) flash(t('cash.day_done'), 'error');
    else {
        $counts = []; $ok = true;
        foreach (NOTES as $note) {
            $v = trim((string)($_POST['n' . $note] ?? ''));
            if ($v === '') $v = '0';
            if (!preg_match('/^\d{1,7}$/', $v)) { $ok = false; break; }
            $counts[$note] = (int)$v;
        }
        $coin = trim((string)($_POST['coin'] ?? '')); if ($coin === '') $coin = '0';
        if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $coin)) $ok = false;
        if (!$ok) flash(t('cash.err_count'), 'error');
        else {
            try {
                $cols = implode(',', array_map(fn($x) => 'n' . $x, NOTES));
                $pdo->prepare("INSERT INTO cash_entries (stall_id, entry_date, round_no, category, $cols, coin, total, submitted_by) VALUES (?,?,?,?," . implode(',', array_fill(0, count(NOTES), '?')) . ",?,?,?)" . ($edit ? ' ON DUPLICATE KEY UPDATE ' . implode(',', array_map(fn($x) => "n$x = VALUES(n$x)", NOTES)) . ', n5 = 0, n2 = 0, n1 = 0, coin = VALUES(coin), total = VALUES(total), submitted_by = VALUES(submitted_by)' : ''))   // edit permission: the entry is replaced (or filled in when it was empty)
                    ->execute(array_merge([$sid, $date, $n, $cat], array_values($counts), [number_format((float)$coin, 2, '.', ''), number_format(notes_total($counts) + (float)$coin, 2, '.', ''), $me['id']]));
                flash(t('cash.entry_saved'));
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? 0) == 1062) flash(t('cash.err_dup'), 'error'); else throw $e;
            }
        }
    }
    redirect($back);
}

$st = $pdo->prepare('SELECT * FROM cash_entries WHERE stall_id = ? AND entry_date = ? AND round_no = ? AND category = ?'); $st->execute([$sid, $date, $n, $cat]);
$row = $st->fetch();
$day = cash_day_row($pdo, $sid, $date);
$editable = $edit || (!$row && !$day && round_state($date, $n) === 'open');
if (!$row && !$editable) redirect($back);
render_header(cgrp_name($sid, $cat), 'cash');
?>
<div class="page-head"><h1 class="page-title"><?= e($stall['name']) ?> · <?= e(round_label($n)) ?> · <?= e(cgrp_name($sid, $cat)) ?></h1>
  <a class="btn btn-ghost btn-sm" href="<?= e(url($back)) ?>">← <?= e(t('common.back')) ?></a></div>
<section class="card notes-card">
  <form method="post" id="notesForm" autocomplete="off">
    <?= csrf_field() ?><input type="hidden" name="date" value="<?= e($date) ?>">
    <table class="ntable">
      <thead><tr><th><?= e(t('cash.note')) ?></th><th class="num"><?= e(t('cash.count')) ?></th><th class="num"><?= e(t('th.amount')) ?></th></tr></thead>
      <tbody>
      <?php foreach (NOTES as $note): $v = $row ? (int)$row['n' . $note] : ''; ?>
        <tr>
          <td data-label="<?= e(t('cash.note')) ?>"><b><?= e(cur_sym()) ?> <?= $note ?></b> <span class="muted">×</span></td>
          <td data-label="<?= e(t('cash.count')) ?>" class="num"><?php if ($editable): ?><input class="note-in" type="number" name="n<?= $note ?>" data-note="<?= $note ?>" min="0" max="9999999" step="1" inputmode="numeric" placeholder="0" value="<?= $row && $v ? $v : '' ?>"><?php else: ?><b><?= $v ?></b><?php endif; ?></td>
          <td data-label="<?= e(t('th.amount')) ?>" class="num"><span data-line="<?= $note ?>"><?= $row ? e(money($v * $note)) : e(money(0)) ?></span></td>
        </tr>
      <?php endforeach; ?>
        <tr>
          <td data-label="<?= e(t('cash.note')) ?>"><b><?= e(t('uc.coin')) ?></b></td>
          <td data-label="<?= e(t('cash.count')) ?>" class="num"><?php if ($editable): ?><input class="note-in" type="number" name="coin" id="coinIn" min="0" max="9999999" step="0.01" inputmode="decimal" placeholder="0" value="<?= $row ? e((float)($row['coin'] ?? 0) + (int)$row['n5'] * 5 + (int)$row['n2'] * 2 + (int)$row['n1'] ?: '') : '' ?>"><?php else: ?>—<?php endif; ?></td>
          <td data-label="<?= e(t('th.amount')) ?>" class="num"><span id="coinLine"><?= $row ? e(money(((float)($row['coin'] ?? 0)) + (int)$row['n5'] * 5 + (int)$row['n2'] * 2 + (int)$row['n1'])) : e(money(0)) ?></span></td>
        </tr>
      </tbody>
      <tfoot><tr class="grand-row"><td colspan="2"><b><?= e(t('common.total')) ?></b></td><td class="num"><b id="grandTotal"><?= $row ? e(money($row['total'])) : e(money(0)) ?></b></td></tr></tfoot>
    </table>
    <?php if ($editable): ?>
      <div class="so-actions"><button class="btn btn-primary btn-lg" onclick="return confirm(<?= e(json_encode(t('cash.confirm_entry'), JSON_UNESCAPED_UNICODE)) ?>)"><?= e(t('cash.submit')) ?></button></div>
      <p class="muted small"><?= e(t($edit ? 'cd.edit_entry_note' : 'cash.no_edit_note')) ?></p>
    <?php else: ?>
      <p class="muted small">✔ <?= e(t('cash.submitted')) ?> · <?= e(fmt_dt(strtotime($row['submitted_at']))) ?> · <?= e(t('cash.no_edit_note')) ?></p>
    <?php endif; ?>
  </form>
</section>
<?php render_footer($editable ? ['cash.js'] : []); ?>
