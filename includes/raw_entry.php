<?php
/** Raw Material Godown Admin: Material use (kind 'use') and Damage return (kind 'damage'), upgrade.sql section 109. An entry takes its quantities out of the raw material stock at once, nobody has to approve it.
 *  The Super Admin sees them in Records > Material use and in Damage approvals > Raw material. Every line is in mfg_stock_log too (entry_id), so the raw material reports count it as outward. */
require_once __DIR__ . '/mfg.php';
require_once __DIR__ . '/cash.php';

function raw_ready(): bool { static $r = null; if ($r === null) { try { $r = mfg_stock_ready() && schema_has("SHOW TABLES LIKE 'raw_entry_items'") && schema_has("SHOW COLUMNS FROM mfg_stock_log LIKE 'entry_id'"); } catch (Throwable $e) { $r = false; } } return $r; }

/** the form was sent: qty[bom id], note */
function raw_post(PDO $pdo, array $me, string $kind, string $self): void {
    csrf_verify(); $fresh = mfg_nonce_ok(); $rows = mfg_stock_rows($pdo); $want = []; $bad = false; $note = mfg_note_clean($_POST['note'] ?? '');
    foreach ((array)($_POST['qty'] ?? []) as $id => $v) {
        $v = is_string($v) ? trim($v) : 'x'; if ($v === '' || !isset($rows[(int)$id])) continue;
        if (!is_numeric($v) || $v < 0 || $v > 999999) { $bad = true; continue; }
        if (round((float)$v, 3) > 0) $want[(int)$id] = round((float)$v, 3);
    }
    if (!$fresh) flash(t('mfg.err_dup_stock'), 'error');
    elseif ($bad) flash(t('mfg.err_qty'), 'error');
    elseif (!$want) flash(t('raw.err_empty'), 'error');
    else {
        ksort($want); $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO raw_entries (event_id, kind, note, created_by) VALUES (?,?,?,?)')->execute([ev(), $kind, $note, (int)$me['id']]); $eid = (int)$pdo->lastInsertId();
            $up = $pdo->prepare('UPDATE bom_items SET stock = stock - ? WHERE id = ? AND event_id = ? AND stock >= ?'); $lg = $pdo->prepare('INSERT INTO mfg_stock_log (event_id, bom_item_id, qty, user_id, entry_id) VALUES (?,?,?,?,?)');
            $in = $pdo->prepare('INSERT INTO raw_entry_items (entry_id, bom_item_id, barcode, name, unit, qty, cost_price) VALUES (?,?,?,?,?,?,?)');
            foreach ($want as $id => $v) {
                $b = $rows[$id]; $up->execute([$v, $id, ev(), $v]); if ($up->rowCount() !== 1) throw new RuntimeException(t('raw.err_stock', ['name' => $b['name'], 'n' => mfg_q($b['stock']) . ' ' . bom_unit(bom_final_unit($b))]));
                $lg->execute([ev(), $id, -$v, (int)$me['id'], $eid]); $in->execute([$eid, $id, $b['barcode'], $b['name'], bom_final_unit($b), $v, mfg_unit_cost($b)]);
            }
            $pdo->commit(); flash(t($kind === 'use' ? 'raw.saved_use' : 'raw.saved_damage', ['n' => count($want)]));
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); $own = $e instanceof RuntimeException && !($e instanceof PDOException); if (!$own) error_log('[OMS raw entry] ' . $e->getMessage()); flash($own ? $e->getMessage() : t('api.server'), 'error'); }
    }
    redirect($self);
}
/** entries of the picked day (day_pick()) or dates (range_pick()), newest first: row + no (1, 2, 3 ... of this kind in this event), by_name, lines, total, miss (a line without a cost price) */
function raw_fetch(PDO $pdo, string $kind, array $day, int $limit): array {
    $par = [ev(), $kind]; $w = day_sql('g.created_at', $day, $par); $out = [];
    $q = $pdo->prepare('SELECT g.*, u.name AS by_name, (SELECT COUNT(*) FROM raw_entries x WHERE x.event_id = g.event_id AND x.kind = g.kind AND x.id <= g.id) AS no FROM raw_entries g LEFT JOIN users u ON u.id = g.created_by WHERE g.event_id = ? AND g.kind = ?' . $w . ' ORDER BY g.id DESC LIMIT ' . $limit); $q->execute($par);
    foreach ($q->fetchAll() as $r) $out[(int)$r['id']] = $r + ['lines' => [], 'total' => 0.0, 'miss' => false];
    foreach (array_chunk(array_keys($out), 500) as $p) foreach ($pdo->query('SELECT * FROM raw_entry_items WHERE entry_id IN (' . implode(',', $p) . ') ORDER BY ' . code_order_sql(''))->fetchAll() as $l) {
        $l['amount'] = $l['cost_price'] === null ? null : round((float)$l['qty'] * (float)$l['cost_price'], 2); $g = &$out[(int)$l['entry_id']]; $g['lines'][] = $l; $g['total'] += (float)$l['amount']; if ($l['amount'] === null) $g['miss'] = true; unset($g);
    }
    return $out;
}
/** totals of ALL entries of the day(s): number, quantity of every scale, value */
function raw_sum(PDO $pdo, string $kind, array $day): array {
    $par = [ev(), $kind]; $w = day_sql('g.created_at', $day, $par); $q = $pdo->prepare('SELECT COUNT(*) FROM raw_entries g WHERE g.event_id = ? AND g.kind = ?' . $w); $q->execute($par); $n = (int)$q->fetchColumn();
    $q = $pdo->prepare('SELECT i.unit, SUM(i.qty) q, SUM(ROUND(i.qty * COALESCE(i.cost_price, 0), 2)) v FROM raw_entries g JOIN raw_entry_items i ON i.entry_id = g.id WHERE g.event_id = ? AND g.kind = ?' . $w . ' GROUP BY i.unit'); $q->execute($par);
    $u = []; $v = 0.0; foreach ($q->fetchAll() as $r) { $u[] = mfg_q($r['q']) . ' ' . bom_unit($r['unit']); $v += (float)$r['v']; }
    return [$n, implode(' + ', $u), $v];
}
function raw_sum_text(array $s, bool $money): string { return t('raw.sum', ['n' => $s[0], 'q' => $s[1]]) . ($money ? ' · ' . money($s[2]) : ''); }

/** the entries as cards. $money = with the cost price (Super Admin) */
function raw_cards(array $rows, bool $money): string {
    if (!$rows) return '<p class="empty">' . e(t('gs.none')) . '</p>';
    $td = fn($k, $v, $c = '') => '<td data-label="' . e(t($k)) . '"' . ($c ? ' class="' . $c . '"' : '') . '>' . $v . '</td>'; $h = '';
    foreach ($rows as $o) {
        $h .= '<details class="ocard"' . ($money ? '' : ' open') . '><summary><span class="oc-code mono">#' . (int)$o['no'] . '</span><span class="oc-cust">' . e((string)$o['by_name']) . '<small>' . e(fmt_dt(strtotime($o['created_at']))) . '</small></span><span class="badge b-blue">' . e(t('mfg.picked', ['n' => count($o['lines'])])) . '</span>'
            . ($money && ($o['total'] > 0 || !$o['miss']) ? '<span class="badge b-green">' . e(money($o['total'])) . '</span>' : '') . '</summary><div class="ocard-body">' . ((string)$o['note'] !== '' ? '<p><b>' . e(t('mfg.note')) . ':</b> ' . e($o['note']) . '</p>' : '')
            . '<table class="rtable"><thead><tr><th>' . e(t('th.item')) . '</th><th class="num">' . e(t('th.qty')) . '</th>' . ($money ? '<th class="num">' . e(t('bom.th_cost')) . '</th><th class="num">' . e(t('th.amount')) . '</th>' : '') . '</tr></thead><tbody>';
        foreach ($o['lines'] as $l) $h .= '<tr>' . $td('th.item', '<span><span class="badge b-blue mono">' . e($l['barcode']) . '</span> <b>' . e($l['name']) . '</b></span>') . $td('th.qty', e(mfg_q($l['qty']) . ' ' . bom_unit($l['unit'])), 'num')
            . ($money ? $td('bom.th_cost', $l['cost_price'] === null ? '—' : e(mfg_price((float)$l['cost_price'])), 'num') . $td('th.amount', $l['amount'] === null ? '—' : e(money($l['amount'])), 'num') : '') . '</tr>';
        $h .= '</tbody>' . ($money && count($o['lines']) > 1 ? '<tfoot><tr><td><b>' . e(t('common.total')) . '</b></td><td></td><td></td><td class="num"><b>' . e(money($o['total'])) . '</b></td></tr></tfoot>' : '') . '</table></div></details>';
    }
    return $h;
}
/** Super Admin: Excel / PDF when asked for (?export=) */
function raw_export(PDO $pdo, string $kind, array $day, string $title, string $base): void {
    if (!raw_ready() || ($f = doc_requested()) === '') return;
    $rows = raw_fetch($pdo, $kind, $day, 20000); $s = raw_sum($pdo, $kind, $day); $out = [];
    foreach ($rows as $o) foreach ($o['lines'] as $n => $l) $out[] = [$n ? '' : '#' . (int)$o['no'], $n ? '' : fmt_dt(strtotime($o['created_at'])), $n ? '' : (string)$o['by_name'] . ((string)$o['note'] !== '' ? ' (' . $o['note'] . ')' : ''), $l['name'], mfg_q($l['qty']) . ' ' . bom_unit($l['unit']), $l['cost_price'] === null ? '—' : mfg_price((float)$l['cost_price']), $l['amount'] ?? '—'];
    $blocks = [['k' => 'text', 'b' => true, 'text' => $rows ? raw_sum_text($s, true) : t('gs.none')]];
    if ($rows) { $out[] = ['c' => [t('common.total'), '', '', '', $s[1], '', $s[2]], 'b' => true]; $blocks[] = ['title' => $title, 'head' => ['#', t('th.date'), t('gd.by'), t('th.item'), t('th.qty'), t('bom.th_cost'), t('th.amount')], 'align' => ['L', 'L', 'L', 'L', 'R', 'R', 'R'], 'rows' => $out]; }
    doc_send($f, $title, $day[0] === 'all' ? t('gs.all_dates') : range_text($day), $blocks, $base . '-' . ($day[0] === 'all' ? 'all-dates' : $day[0]));
}
/** Super Admin: note, totals and the entries (without the page head) */
function raw_admin_list(PDO $pdo, string $kind, array $day): void {
    if (!raw_ready()) { echo '<p class="alert alert-error">' . e(t('raw.err_sql')) . '</p>'; return; }
    $max = 300; $rows = raw_fetch($pdo, $kind, $day, $max); $s = raw_sum($pdo, $kind, $day); ?>
<p class="muted small"><?= e(t($kind === 'use' ? 'raw.use_rec_note' : 'raw.damage_rec_note')) ?></p>
<?php if ($rows): ?><p><b><?= e(raw_sum_text($s, true)) ?></b></p><?php endif; ?>
<?php if ($s[0] > $max): ?><p class="alert alert-info"><?= e(t('gs.newest', ['n' => $max])) ?></p><?php endif; ?>
<section class="card tblkeep"><?= raw_cards($rows, true) ?></section>
<?php }

/** whole page of the Raw Material Godown Admin */
function raw_page(string $kind, string $self, string $nav): void {
    $me = require_login(['mgodown']); $pdo = db(); $ok = raw_ready(); $title = t('raw.' . $kind);
    if ($ok && $_SERVER['REQUEST_METHOD'] === 'POST') raw_post($pdo, $me, $kind, $self);
    render_header($title, $nav); echo '<h1 class="page-title">' . e($title) . '</h1>';
    if (!$ok) { echo '<div class="alert alert-error">' . e(t('raw.err_sql')) . '</div>'; render_footer(); return; }
    $rows = array_filter(mfg_stock_rows($pdo), fn($r) => (float)$r['stock'] > 0); $day = day_pick(); $list = raw_fetch($pdo, $kind, $day, 300); $lab = t($kind === 'use' ? 'raw.qty_use' : 'raw.qty_damage'); ?>
<section class="card"><p class="muted small"><?= e(t($kind === 'use' ? 'raw.use_note' : 'raw.damage_note')) ?></p>
  <?php if (!$rows): ?><p class="empty"><?= e(t('raw.no_stock')) ?></p><?php else: ?>
  <div class="form-row mf-filter"><label class="field grow"><span><?= e(t('mfg.search')) ?></span><input type="search" id="mfS" placeholder="<?= e(t('rcp.search_ph')) ?>" autocomplete="off"></label></div>
  <form method="post" id="mfForm"><?= csrf_field() ?><input type="hidden" name="nonce" value="<?= e(mfg_nonce()) ?>">
  <table class="rtable" id="mfT"><thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('rms.stock')) ?></th><th class="num"><?= e($lab) ?></th></tr></thead><tbody>
  <?php foreach ($rows as $id => $r): $u = bom_unit(bom_final_unit($r)); ?>
    <tr data-c="" data-n="<?= e($r['name']) ?>" data-b="<?= e($r['barcode']) ?>"><td data-label="<?= e(t('th.item')) ?>"><span><span class="badge b-blue mono"><?= e($r['barcode']) ?></span> <b><?= e($r['name']) ?></b></span></td>
      <td data-label="<?= e(t('rms.stock')) ?>" class="num"><span><b><?= e(mfg_q($r['stock'])) ?></b> <?= e($u) ?></span></td>
      <td data-label="<?= e($lab) ?>" class="num"><span class="mf-in"><input type="number" name="qty[<?= $id ?>]" min="0" max="<?= e(mfg_q($r['stock'])) ?>" step="0.001" inputmode="decimal" placeholder="0" aria-label="<?= e($r['name'] . ' - ' . $lab) ?>"> <?= e($u) ?></span></td></tr>
  <?php endforeach; ?></tbody></table>
  <p class="empty" id="mfN" hidden><?= e(t('rcp.none')) ?></p>
  <label class="field raw-note"><span><?= e(t('raw.note')) ?></span><input type="text" name="note" maxlength="300" autocomplete="off" placeholder="<?= e(t($kind === 'use' ? 'raw.note_ph_use' : 'raw.note_ph_damage')) ?>"></label>
  <div class="mf-bar"><span id="mfSum" class="muted" aria-live="polite"></span><button class="btn btn-primary"><?= e(t('common.save')) ?></button></div></form>
  <script>window.MF=<?= json_encode(['n' => t('mfg.picked')], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;</script>
  <?php endif; ?></section>
<section class="card tblkeep"><h2><?= e(t('raw.entries')) ?></h2><?= day_bar($day) ?>
  <?php if ($list): ?><p><b><?= e(raw_sum_text(raw_sum($pdo, $kind, $day), false)) ?></b></p><?php endif; ?><?= raw_cards($list, false) ?></section>
<?php render_footer(['recipe.js', 'mfg.js']); }
