<?php
// Packaging Admin: every order the Manufacturer sent with Proceed to packing. For every item he picks the barcode (the item itself or a related one) and types packet size x packets, as many rows as needed. Save puts the packets into the godown stock of that barcode (a later change adds or takes only the difference); the difference to the Total of the item's sheet is shown with + / - and in %.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/mfg.php';
$me = require_login(['packer']); $pdo = db(); $ok = mfg_pack_item_ready();
$direct = !empty($direct); $self = $direct ? 'packing/direct.php' : 'packing/index.php'; $kind = $direct ? "o.kind = 'direct' AND o.status = 'packing'" : "o.kind = 'order' AND o.status = 'accepted'";   // packing/direct.php = the orders for items without a recipe
/** the saved rows as text, to see that nobody changed them in the meantime */
$sig = fn(array $rows) => implode('|', array_map(fn($r) => (int)$r['item_id'] . ':' . mfg_q($r['size']) . 'x' . (int)$r['packets'], $rows));
if ($ok && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify(); $id = (int)($_POST['id'] ?? 0); $new = $msg = $zero = $loose = []; $err = null;
    if ($direct && in_array($do = $_POST['do'] ?? '', ['accept', 'reject'], true)) {   // a new direct order: Accept opens its packing table, Reject sends it back to the Godown Admin
        $pdo->beginTransaction(); $q = $pdo->prepare('UPDATE mfg_orders o SET ' . ($do === 'accept' ? "status = 'packing', decided_by = ?, decided_at = NOW(), packing_at = NOW(), packing_by = decided_by" : "status = 'rejected', reject_by = ?, reject_at = NOW()") . ' WHERE o.id = ? AND o.event_id = ? AND ' . MFG_TO_PACK_D . ($do === 'accept' ? " AND o.status = 'waiting'" : ''));   /* Reject: also after Accept, as long as nothing is packed */ $q->execute([(int)$me['id'], $id, ev()]); $did = $q->rowCount() === 1; $bk = $did && $do === 'reject' ? mfg_out_back($pdo, $id) : 0; $pdo->commit();   // rejected: the packets of the Godown Admin are back in his stock
        flash(t($did ? ($do === 'accept' ? 'dpk.accepted' : 'mfg.rejected') : 'dpk.err_done', ['id' => $id]) . ($bk ? ' ' . t('dpk.out_back', ['n' => $bk]) : ''), $did ? 'success' : 'error');
        redirect($self . ($did && $do === 'accept' ? '#o' . $id : ''));
    }
    foreach ((array)($_POST['size'] ?? []) as $lid => $sizes) foreach (array_values((array)$sizes) as $k => $v) {
        $v = is_string($v) ? trim($v) : 'x'; $n = array_values((array)($_POST['packets'][$lid] ?? []))[$k] ?? ''; $n = is_string($n) ? trim($n) : 'x';
        $it = array_values((array)($_POST['item'][$lid] ?? []))[$k] ?? ''; $it = is_string($it) ? (int)$it : 0; if ($v === '' && $n === '' && !$it) continue;
        if (!is_numeric($v) || round((float)$v, 3) <= 0 || $v > 999999 || !preg_match('/^\d{1,7}$/', $n) || !$it) $err = t('pack.err_row'); elseif ((int)$n < 1) $zero[(int)$lid][] = $it;
        $new[(int)$lid][] = ['item_id' => $it, 'size' => $v, 'packets' => $n];
    }
    if ($direct) foreach ((array)($_POST['loose'] ?? []) as $lid => $v) {   // the loose quantity that came in for packing; it can be saved before anything is packed
        $v = is_string($v) ? trim($v) : 'x'; if ($v === '') { if (!empty($new[(int)$lid])) $err = $err ?? t('dpk.err_loose'); continue; }
        if (!is_numeric($v) || round((float)$v, 3) <= 0 || $v > 999999) $err = $err ?? t('dpk.err_loose'); $loose[(int)$lid] = $v;
    }
    $aj = mfg_pack_adj_ready(); $pdo->beginTransaction();
    try {
        $q = $pdo->prepare("SELECT o.id FROM mfg_orders o WHERE o.id = ? AND o.event_id = ? AND $kind AND o.packing_at IS NOT NULL FOR UPDATE"); $q->execute([$id, ev()]); if (!$q->fetch()) throw new RuntimeException(t('mfg.err_nf'));
        if ($err) throw new RuntimeException($err);
        $q = $pdo->prepare('SELECT id, item_id FROM mfg_order_items WHERE order_id = ?' . ($direct ? '' : ' AND qty > 0')); $q->execute([$id]); $own = array_map('intval', $q->fetchAll(PDO::FETCH_KEY_PAIR)); $lines = array_keys($own); if (array_diff(array_keys($new + $loose), $lines)) throw new RuntimeException(t('mfg.err_nf'));
        // first the items, then the packing rows: the same order as a stock update on the Items page, and the rows are read only after it is finished
        $q = $pdo->prepare('SELECT DISTINCT item_id FROM mfg_packs WHERE order_id = ? AND item_id IS NOT NULL'); $q->execute([$id]); $lk = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)); foreach ($new as $rows) foreach ($rows as $r) $lk[] = (int)$r['item_id'];
        if ($lk) { $lk = array_unique($lk); sort($lk); $pdo->query('SELECT id FROM items WHERE id IN (' . implode(',', $lk) . ') ORDER BY id FOR UPDATE')->fetchAll(); }
        $now = mfg_packs($pdo, [$id], true); $rel = mfg_pack_items($pdo, $own);
        foreach ($new as $l => $rows) foreach ($rows as $r) if (!isset($rel[$own[$l]][$r['item_id']]) && !in_array($r['item_id'], array_map('intval', array_column($now[$l] ?? [], 'item_id')), true)) throw new RuntimeException(t('pack.err_item'));
        $adj = []; foreach ($now as $l => $rows) foreach ($rows as $r) if ((int)($r['adj'] ?? 0) !== 0) $adj[$l][(int)$r['item_id']] = ($adj[$l][(int)$r['item_id']] ?? 0) + (int)$r['adj'];
        foreach ($zero as $l => $z) foreach ($z as $i) if (!isset($adj[$l][$i])) { $err = t('pack.err_row'); throw new RuntimeException($err); }   // 0 packets only where a stock update of the Super Admin made it 0
        $lq = []; if ($direct) { $q = $pdo->prepare('SELECT id, qty FROM mfg_order_items WHERE order_id = ?'); $q->execute([$id]); $lq = $q->fetchAll(PDO::FETCH_KEY_PAIR); foreach ($lines as $l) if (!empty($new[$l]) && !isset($loose[$l])) { $err = t('dpk.err_loose'); throw new RuntimeException($err); } }
        $a = $b = ''; foreach ($lines as $l) { $a .= $l . ':' . $sig($now[$l] ?? []) . ($direct ? '@' . mfg_q($lq[$l]) : '') . ';'; $b .= $l . ':' . $sig($new[$l] ?? []) . ($direct ? '@' . mfg_q($loose[$l] ?? 0) : '') . ';'; }
        if ($a !== $b) {   // the same again (double click) = nothing to do
            if (!$new && !$now && !$loose) throw new RuntimeException(t('pack.err_empty'));
            if (!hash_equals(md5($a), (string)($_POST['seen'] ?? ''))) throw new RuntimeException(t('pack.err_changed'));
            if ($direct) { $uq = $pdo->prepare('UPDATE mfg_order_items SET req_qty = ?, qty = ? WHERE id = ? AND order_id = ?'); foreach ($lines as $l) { $x = round((float)($loose[$l] ?? 0), 3); $uq->execute([$x, $x, $l, $id]); } }
            $pdo->prepare('DELETE FROM mfg_packs WHERE order_id = ?')->execute([$id]); $ins = $pdo->prepare('INSERT INTO mfg_packs (order_id, line_id, item_id, size, packets, user_id' . ($aj ? ', adj' : '') . ') VALUES (?,?,?,?,?,?' . ($aj ? ',?' : '') . ')');
            foreach ($new as $l => $rows) foreach ($rows as $r) { $i = $r['item_id']; $ins->execute(array_merge([$id, $l, $i, round((float)$r['size'], 3), (int)$r['packets'], (int)$me['id']], $aj ? [$adj[$l][$i] ?? 0] : [])); unset($adj[$l][$i]); }   // the update of the Super Admin stays with its barcode
            // godown stock: only the difference to what was saved before
            $d = []; foreach ($new as $rows) foreach ($rows as $r) $d[$r['item_id']] = ($d[$r['item_id']] ?? 0) + (int)$r['packets']; foreach ($now as $rows) foreach ($rows as $r) if ($r['item_id'] !== null) $d[(int)$r['item_id']] = ($d[(int)$r['item_id']] ?? 0) - (int)$r['packets'];
            $d = array_filter($d); ksort($d); $nmq = $pdo->prepare('SELECT name, barcode, warehouse_stock FROM items WHERE id = ? AND event_id = ? FOR UPDATE'); $up = $pdo->prepare('UPDATE items SET warehouse_stock = ? WHERE id = ? AND event_id = ?');
            foreach ($d as $i => $x) {
                $nmq->execute([$i, ev()]); $w = $nmq->fetch(); if (!$w) throw new RuntimeException(t('pack.err_item')); $c = trim((string)$w['barcode']) !== '' ? $w['barcode'] : $w['name'];
                if ((int)$w['warehouse_stock'] + $x < 0) throw new RuntimeException(t('pack.err_stock', ['c' => $c, 'n' => (int)$w['warehouse_stock'], 'x' => -$x]));   // these packets were already sent to a stall
                $up->execute([(int)$w['warehouse_stock'] + $x, $i, ev()]); wh_log($pdo, (int)$i, (int)$x, 'in'); $msg[] = $c . ' ' . ($x > 0 ? '+' : '−') . abs($x);
            }
        } elseif (!$new && !$loose) throw new RuntimeException(t('pack.err_empty'));
        $pdo->commit(); flash(t('pack.saved', ['id' => $id]) . ($msg ? ' ' . t('pack.stock', ['l' => implode(', ', $msg)]) : ''));
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack(); $own = $e instanceof RuntimeException && !($e instanceof PDOException); if (!$own) error_log('[OMS packing] ' . $e->getMessage()); flash($own ? $e->getMessage() : t('api.server'), 'error');
        if ($err) [$_SESSION['pk_keep'], $_SESSION['pk_loose']] = [[$id => $new], $loose];   // the typed rows stay in their boxes
    }
    redirect($self);
}
$keep = (array)($_SESSION['pk_keep'] ?? []); $keepL = (array)($_SESSION['pk_loose'] ?? []); unset($_SESSION['pk_keep'], $_SESSION['pk_loose']); $fresh = $open = $done = $packs = [];
if ($ok) { $open = mfg_orders($pdo, $direct ? MFG_TO_PACK_D . " AND o.status = 'packing'" : MFG_TO_PACK, [], 'o.packing_at, o.id', $direct ? 1000 : 100); $done = mfg_orders($pdo, $kind . ' AND o.packing_at IS NOT NULL AND EXISTS (SELECT 1 FROM mfg_packs p WHERE p.order_id = o.id)', [], 'o.packing_at DESC, o.id DESC', 50); $packs = mfg_packs($pdo, array_merge(array_keys($open), array_keys($done))); }
if ($ok && $direct) $fresh = mfg_orders($pdo, MFG_TO_PACK_D . " AND o.status = 'waiting'", [], 'o.id', 1000);
$li = []; foreach ($fresh + $open + $done as $o) foreach ($o['lines'] as $l) $li[] = (int)$l['item_id']; $rel = $ok ? mfg_pack_items($pdo, $li) : []; $gone = [];
$sv = []; foreach ($packs as $rows) foreach ($rows as $r) if ($r['item_id'] !== null) $sv[] = (int)$r['item_id'];   // a saved barcode that was switched off or renamed later stays in its list
if ($sv) foreach ($pdo->query('SELECT id, name, barcode, weight FROM items WHERE id IN (' . implode(',', array_unique($sv)) . ')')->fetchAll() as $r) $gone[(int)$r['id']] = $r;
$row = function (int $lid, int $own, string $name, string $u, bool $kg, string $size, string $n, int $it, int $adj = 0, bool $one = false) use ($rel, $gone): void { $opt = $rel[$own] ?? []; if ($it && !isset($opt[$it]) && isset($gone[$it])) $opt[$it] = $gone[$it]; ?><tr class="pk-row"><td><select name="item[<?= $lid ?>][]" class="pk-item" aria-label="<?= e($name . ' - ' . t('pack.barcode')) ?>"><option value=""><?= e(t('pack.pick')) ?></option><?php foreach ($opt as $k => $i): $c = trim((string)$i['barcode']); ?><option value="<?= $k ?>" data-w="<?= $kg && (float)$i['weight'] > 0 ? e(mfg_q($i['weight'])) : ($one ? '1' : '') ?>"<?= $k === $it ? ' selected' : '' ?>><?= e(($c !== '' ? $c : $i['name']) . ($c !== '' && $i['name'] !== $name ? ' · ' . $i['name'] : '') . ((float)$i['weight'] > 0 ? ' · ' . weight_fmt($i['weight']) : '')) ?></option><?php endforeach; ?></select></td><td><span class="mf-in"><input type="number" name="size[<?= $lid ?>][]" value="<?= e($size) ?>" min="0.001" max="999999" step="0.001" inputmode="decimal" placeholder="0" aria-label="<?= e($name . ' - ' . t('pack.size')) ?>"> <?= e($u) ?></span></td><td><input type="number" name="packets[<?= $lid ?>][]" value="<?= e($n) ?>" min="<?= $adj ? 0 : 1 ?>" max="9999999" step="1" inputmode="numeric" placeholder="0" aria-label="<?= e($name . ' - ' . t('pack.packets')) ?>"><?php if ($adj): ?><span class="pk-adj"><?= e(t('pack.packed_n', ['n' => number_format((int)$n - $adj)])) ?><br><?= e(t('role.super_admin')) ?> <b class="<?= $adj > 0 ? 'mf-plus' : 'mf-low' ?>"><?= $adj > 0 ? '+' : '−' ?><?= number_format(abs($adj)) ?></b></span><?php endif; ?></td><td class="pk-sum"></td><td><button type="button" class="btn btn-ghost btn-sm pk-del" title="<?= e(t('pack.remove')) ?>" aria-label="<?= e($name . ' - ' . t('pack.remove')) ?>">✕</button></td></tr><?php };
$card = function (array $o) use ($packs, $keep, $keepL, $sig, $row, $rel): void { $id = (int)$o['id']; $s = ''; $lines = array_filter($o['lines'], fn($l) => $o['kind'] === 'direct' || (float)$l['qty'] > 0);   /* a direct order has no quantity */ foreach ($lines as $l) $s .= (int)$l['id'] . ':' . $sig($packs[(int)$l['id']] ?? []) . ($o['kind'] === 'direct' ? '@' . mfg_q($l['qty']) : '') . ';'; ?>
<form method="post" class="mf-card pk-form" id="o<?= $id ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="seen" value="<?= e(md5($s)) ?>">
  <div class="mf-head"><b>#<?= $id ?></b> <span class="muted small"><?= e(($o['kind'] === 'direct' ? $o['by_name'] : $o['dec_name']) ?? '—') ?> · <?= e(fmt_dt(strtotime($o['kind'] === 'direct' ? $o['created_at'] : $o['packing_at']))) ?></span></div>
  <div class="rcp-sheets pk-sheets"><?php foreach ($lines as $l): $lid = (int)$l['id']; $l['item_name'] = $rel[(int)$l['item_id']][(int)$l['item_id']]['name'] ?? $l['item_name'];   /* the name as it is now on the Items page */ [$pu, $f] = mfg_pack_unit($l['unit']); $u = bom_unit($l['unit']); $rows = isset($keep[$id]) ? ($keep[$id][$lid] ?? []) : array_map(fn($r) => ['item_id' => (int)$r['item_id'], 'size' => mfg_q($r['size']), 'packets' => (string)(int)$r['packets'], 'adj' => (int)($r['adj'] ?? 0)], $packs[$lid] ?? []); ?>
  <?php ob_start(); if ($o['kind'] === 'direct'): $tot = (float)$l['qty']; $lv = isset($keep[$id]) ? (string)($keepL[$lid] ?? '') : ($tot > 0 ? mfg_q($tot) : (mfg_out_loose($l) > 0 && empty($packs[$lid]) ? mfg_q(mfg_out_loose($l)) : ''));   /* nothing saved yet: the count of the Godown Admin is the loose quantity */ ?><table class="rcp-sheet"><caption><?= e($l['item_name']) ?></caption><tbody><tr class="is-prod"><td><?= e(t('dpk.loose')) ?></td><td><span class="mf-in"><input type="number" class="pk-loose" name="loose[<?= $lid ?>]" value="<?= e($lv) ?>" min="0.001" max="999999" step="0.001" inputmode="decimal" placeholder="0" aria-label="<?= e($l['item_name'] . ' - ' . t('dpk.loose')) ?>"> <?= e($u) ?></span><?php if ($l['unit'] === 'kg'): ?><small class="muted mf-cv pk-lg"></small><?php endif; ?></td></tr></tbody></table><?= mfg_note_html($l) ?><?php else: $tot = mfg_line_sheet($o, $l); endif; $sheet = ob_get_clean(); ?><div class="pk-line" data-qty="<?= e(mfg_q($tot)) ?>" data-f="<?= $f ?>" data-unit="<?= e($u) ?>">
    <?= $sheet ?>
    <table class="pk-t"><thead><tr><th><?= e(t('pack.barcode')) ?></th><th><?= e(t('pack.size')) ?></th><th><?= e(t('pack.packets')) ?></th><th><?= e(t('common.total')) ?></th><th></th></tr></thead>
      <tbody><?php foreach ($rows ?: [['item_id' => 0, 'size' => '', 'packets' => '']] as $r) $row($lid, (int)$l['item_id'], $l['item_name'], $pu, $l['unit'] === 'kg', $r['size'], $r['packets'], (int)$r['item_id'], (int)($r['adj'] ?? 0), $l['unit'] === 'pcs' && is_book()); ?></tbody>
      <tfoot><tr><td colspan="3"><?= e(t('pack.packed')) ?></td><td class="pk-all"></td><td></td></tr><tr><td colspan="3"><?= e(t('pack.diff')) ?></td><td class="pk-diff"></td><td></td></tr></tfoot></table>
    <template><?php $row($lid, (int)$l['item_id'], $l['item_name'], $pu, $l['unit'] === 'kg', '', '', 0, 0, $l['unit'] === 'pcs' && is_book()); ?></template>
    <button type="button" class="btn btn-outline btn-sm pk-add">+ <?= e(t('pack.add')) ?></button>
  </div><?php endforeach; ?></div>
  <div class="field-actions mf-chg"><button class="btn btn-primary"><?= e(t('common.save')) ?></button><?php if ($o['kind'] === 'direct' && !array_filter($lines, fn($l) => !empty($packs[(int)$l['id']]))): ?> <button class="btn btn-danger" name="do" value="reject" formnovalidate onclick="return confirm(<?= e(json_encode(t('mfg.confirm_reject', ['id' => $id]), JSON_UNESCAPED_UNICODE)) ?>)"><?= e(t('mfg.reject')) ?></button><?php endif; ?></div></form>
<?php };
render_header(t($direct ? 'dpk.title' : 'pack.title'), $direct ? 'mfpd' : 'mfpk');
?>
<h1 class="page-title"><?= e(t($direct ? 'dpk.title' : 'pack.title')) ?></h1>
<?php if (!$ok): ?><div class="alert alert-error"><?= e(t(mfg_pack_ready() ? 'pack.err_sql97' : 'pack.err_sql')) ?></div><?php else: ?>
<?php if ($direct): ?><section class="card"><h2><?= e(t('dpk.new')) ?> <span class="muted">(<?= count($fresh) ?>)</span></h2>
  <?php if (!$fresh): ?><p class="empty"><?= e(t('mfg.none_wait')) ?></p><?php endif; foreach ($fresh as $o): $id = (int)$o['id']; ?>
  <form method="post" class="mf-card pk-new"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><div><?php foreach ($o['lines'] as $l): $it = $rel[(int)$l['item_id']][(int)$l['item_id']] ?? null; $bc = trim((string)($it['barcode'] ?? '')); if ($bc !== ''): ?><span class="badge b-blue mono"><?= e($bc) ?></span> <?php endif; ?><b><?= e($it['name'] ?? $l['item_name']) ?></b><br><?= mfg_note_html($l) ?><?php endforeach; ?><span class="muted small">#<?= $id ?> · <?= e($o['by_name'] ?? '—') ?> · <?= e(fmt_dt(strtotime($o['created_at']))) ?></span></div>
    <div class="pk-new-b"><button class="btn btn-primary" name="do" value="accept"><?= e(t('mfg.accept')) ?></button><button class="btn btn-danger" name="do" value="reject" onclick="return confirm(<?= e(json_encode(t('mfg.confirm_reject', ['id' => $id]), JSON_UNESCAPED_UNICODE)) ?>)"><?= e(t('mfg.reject')) ?></button></div></form>
  <?php endforeach; ?></section><?php endif; ?>
<section class="card"><h2><?= e(t('pack.todo')) ?> <span class="muted">(<?= count($open) ?>)</span></h2><p class="muted small"><?= e(t(($direct ? 'dpk.pack_note' : 'pack.note') . (is_book() ? '_book' : ''))) ?><?php if ($direct && mfg_out_ready()): ?> <?= e(t('dpk.count_pack')) ?><?php endif; ?></p>
  <?php if (!$open): ?><p class="empty"><?= e(t('pack.none')) ?></p><?php endif; foreach ($open as $o) $card($o); ?></section>
<section class="card"><h2><?= e(t('pack.done')) ?></h2><?php if (!$done): ?><p class="empty"><?= e(t('mfg.none')) ?></p><?php endif; foreach ($done as $o) $card($o); ?></section>
<?php endif; ?>
<?php render_footer(['mfg.js']); ?>
