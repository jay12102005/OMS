<?php
/** AUDIT: an Auditor counts the real stock of a stall and the system compares it with the stall stock (item wise, with the amount of the difference).
 *  Partial audit = any items he likes; Full audit = every item needs a number. Reports: auditor, super admin / stall admin stall report (at the end). */

function audit_ready(): bool {
    static $r = null;
    if ($r === null) {
        try {
            $r = (bool)db()->query("SHOW TABLES LIKE 'audits'")->fetchColumn() && (bool)db()->query("SHOW TABLES LIKE 'audit_items'")->fetchColumn() && (bool)db()->query("SHOW TABLES LIKE 'auditor_stalls'")->fetchColumn();
            if ($r) { $c = db()->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch(); $r = $c && strpos((string)$c['Type'], "'auditor'") !== false; }
        } catch (Throwable $e) { $r = false; }
    }
    return $r;
}
/** the stalls a super admin may give to an auditor: [id => ['id','name','sec' => food|book]] (Food stalls of the event + Stalls of its Book section) */
function audit_stall_choices(): array {
    $b = ev_base(); $evs = [$b => 'food'];
    if (section_ready() && ($t = book_twin_of($b)) > 0) $evs[$t] = 'book';
    $out = [];
    foreach ($evs as $eid => $sec) {
        $q = db()->prepare('SELECT id, name FROM stalls WHERE event_id = ? AND is_active = 1 ORDER BY name'); $q->execute([$eid]);
        foreach ($q->fetchAll() as $r) $out[(int)$r['id']] = ['id' => (int)$r['id'], 'name' => $r['name'], 'sec' => $sec];
    }
    return $out;
}
/** stalls of an auditor (active ones): list of stall rows */
function auditor_stalls(int $userId): array {
    $q = db()->prepare('SELECT s.* FROM auditor_stalls a JOIN stalls s ON s.id = a.stall_id WHERE a.user_id = ? AND s.is_active = 1 ORDER BY s.event_id, s.name'); $q->execute([$userId]);
    return $q->fetchAll();
}
function auditor_stall_ids(int $userId): array {
    $q = db()->prepare('SELECT stall_id FROM auditor_stalls WHERE user_id = ?'); $q->execute([$userId]);
    return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
}
/** replaces the stalls of an auditor with the picked ones (only the stalls of $allowed and of the picked section) */
function audit_set_stalls(PDO $pdo, int $userId, array $ids, string $sec): int {
    $allowed = audit_stall_choices(); $keep = [];
    foreach (array_unique(array_map('intval', $ids)) as $id) if (isset($allowed[$id]) && ($sec === 'both' || $allowed[$id]['sec'] === $sec)) $keep[] = $id;
    if (!$keep) return 0;
    $pdo->prepare('DELETE FROM auditor_stalls WHERE user_id = ?')->execute([$userId]);
    $ins = $pdo->prepare('INSERT INTO auditor_stalls (user_id, stall_id) VALUES (?,?)');
    foreach ($keep as $id) $ins->execute([$userId, $id]);
    return count($keep);
}
/** items of a stall with the stock it has now: [id, name, price, category, stock] */
function audit_items_for_stall(PDO $pdo, array $stall): array {
    $sid = (int)$stall['id'];
    $q = $pdo->prepare('SELECT i.id, i.name, i.price, i.category, si.stock FROM items i JOIN stall_items si ON si.item_id = i.id AND si.stall_id = ?
        WHERE i.event_id = ? AND i.is_active = 1 AND (i.stock_only = 0 OR i.stall_id = ?) ORDER BY i.name');
    $q->execute([$sid, (int)$stall['event_id'], $sid]);
    $rows = $q->fetchAll();
    try {   // only the categories this stall sells (compared in PHP: the collations of the two tables may differ)
        if ($pdo->query("SHOW TABLES LIKE 'stall_categories'")->fetchColumn()) {
            $c = $pdo->prepare('SELECT cat_key FROM stall_categories WHERE stall_id = ?'); $c->execute([$sid]); $cats = $c->fetchAll(PDO::FETCH_COLUMN);
            if ($cats) $rows = array_values(array_filter($rows, fn($r) => in_array($r['category'], $cats, true)));
        }
    } catch (Throwable $e) {}
    foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['price'] = (float)$r['price']; $r['stock'] = (int)$r['stock']; }
    return $rows;
}
/** stall picker (Food / Book / Both filter + one check box per stall). $sel = ticked stall ids */
function audit_stall_picker(string $domId, array $sel, string $sec = 'both'): string {
    $h = '<fieldset class="field aud-pick" id="' . e($domId) . '"><legend>' . e(t('au.pick_stalls')) . '</legend>'
       . '<select name="aud_sections" class="aud-sec" aria-label="' . e(t('au.sections')) . '"><option value="food"' . ($sec === 'food' ? ' selected' : '') . '>🍽 ' . e(t('msa.food')) . '</option><option value="book"' . ($sec === 'book' ? ' selected' : '') . '>📚 ' . e(t('msa.book')) . '</option><option value="both"' . ($sec === 'both' ? ' selected' : '') . '>🍽📚 ' . e(t('msa.both')) . '</option></select>'
       . '<div class="aud-list">';
    foreach (audit_stall_choices() as $s) $h .= '<label class="cat-chip mini" data-sec="' . e($s['sec']) . '"><input type="checkbox" name="aud_stalls[]" value="' . (int)$s['id'] . '"' . (in_array($s['id'], $sel, true) ? ' checked' : '') . '> ' . ($s['sec'] === 'book' ? '📚' : '🍽') . ' ' . e($s['name']) . '</label> ';
    return $h . '</div></fieldset><script>(function(){var f=document.getElementById(' . json_encode($domId) . '),s=f.querySelector(".aud-sec");function u(){f.querySelectorAll("label[data-sec]").forEach(function(l){var on=s.value==="both"||l.getAttribute("data-sec")===s.value;l.hidden=!on;var c=l.querySelector("input");c.disabled=!on;if(!on)c.checked=false;});}s.addEventListener("change",u);u();})();</script>';
}
/** audits of the given stalls in a date range (newest first), each with its items. $auditorId > 0: only his audits */
function audit_fetch(PDO $pdo, array $stallIds, string $from, string $to, int $auditorId = 0): array {
    $stallIds = array_values(array_filter(array_map('intval', $stallIds)));
    if (!audit_ready() || !$stallIds) return [];
    $q = $pdo->prepare('SELECT a.*, s.name AS stall_name FROM audits a JOIN stalls s ON s.id = a.stall_id WHERE a.stall_id IN (' . implode(',', $stallIds) . ') AND a.audit_date BETWEEN ? AND ?' . ($auditorId > 0 ? ' AND a.auditor_id = ' . $auditorId : '') . ' ORDER BY a.id DESC');
    $q->execute([$from, $to]); $audits = $q->fetchAll();
    if (!$audits) return [];
    $by = []; foreach ($audits as $i => $a) { $audits[$i]['items'] = []; $by[(int)$a['id']] = $i; }
    $it = $pdo->query('SELECT * FROM audit_items WHERE audit_id IN (' . implode(',', array_keys($by)) . ') ORDER BY audit_id, item_name');
    foreach ($it->fetchAll() as $r) $audits[$by[(int)$r['audit_id']]]['items'][] = $r;
    return $audits;
}
/** the audit report: totals of the period + one block per audit with the item wise difference and its amount */
function render_audit_report(array $audits, int $openId = 0, bool $title = true): void {
    $short = 0.0; $excess = 0.0; foreach ($audits as $a) { $short += (float)$a['short_amt']; $excess += (float)$a['excess_amt']; } ?>
<section class="card audit-rep">
  <?php if ($title): ?><h2>🔎 <?= e(t('au.report_title')) ?></h2><?php endif; ?>
  <?php if (!$audits): ?><p class="empty"><?= e(t('au.none')) ?></p><?php else: ?>
  <div class="stats">
    <div class="stat"><span><?= e(t('au.audits')) ?></span><b><?= count($audits) ?></b></div>
    <div class="stat"><span><?= e(t('au.short_amt')) ?></span><b class="neg"><?= e(money($short)) ?></b></div>
    <div class="stat"><span><?= e(t('au.excess_amt')) ?></span><b class="pos"><?= e(money($excess)) ?></b></div>
    <div class="stat stat-main"><span><?= e(t('au.net_amt')) ?></span><b><?= e(money($excess - $short)) ?></b></div>
  </div>
  <?php foreach ($audits as $a): $net = (float)$a['excess_amt'] - (float)$a['short_amt']; ?>
  <details class="card-lite so-cat" <?= (int)$a['id'] === $openId ? 'open' : '' ?>>
    <summary class="sub-title"><span>#<?= seq_no('audits', (int)$a['id']) ?> · <?= e(fmt_date(strtotime($a['audit_date']))) ?> <span class="muted small"><?= e(date('g:i A', strtotime($a['created_at']))) ?></span> · <b><?= e($a['stall_name']) ?></b> · <?= e($a['auditor_name']) ?></span>
      <span><span class="badge <?= $a['mode'] === 'full' ? 'b-blue' : 'b-amber' ?>"><?= e(t('au.' . $a['mode'])) ?></span> <span class="badge b-gray"><?= (int)$a['n_items'] ?> <?= e(t('au.items')) ?></span> <span class="badge <?= $net < 0 ? 'b-red' : ($net > 0 ? 'b-green' : 'b-gray') ?>"><?= e(money($net)) ?></span></span></summary>
    <div class="st-wrap"><table class="rtable">
      <thead><tr><th><?= e(t('th.item')) ?></th><th class="num"><?= e(t('th.price')) ?></th><th class="num"><?= e(t('au.system')) ?></th><th class="num"><?= e(t('au.counted')) ?></th><th class="num"><?= e(t('au.diff')) ?></th><th class="num"><?= e(t('au.diff_amt')) ?></th></tr></thead>
      <tbody>
      <?php foreach ($a['items'] as $r): $d = (int)$r['counted_qty'] - (int)$r['system_qty']; $amt = $d * (float)$r['price']; ?>
        <tr class="<?= $d < 0 ? 'row-short' : ($d > 0 ? 'row-excess' : '') ?>">
          <td data-label="<?= e(t('th.item')) ?>"><b><?= e($r['item_name']) ?></b></td>
          <td data-label="<?= e(t('th.price')) ?>" class="num"><?= e(money($r['price'])) ?></td>
          <td data-label="<?= e(t('au.system')) ?>" class="num"><?= (int)$r['system_qty'] ?></td>
          <td data-label="<?= e(t('au.counted')) ?>" class="num"><?= (int)$r['counted_qty'] ?></td>
          <td data-label="<?= e(t('au.diff')) ?>" class="num"><b class="<?= $d < 0 ? 'neg' : ($d > 0 ? 'pos' : '') ?>"><?= $d > 0 ? '+' : '' ?><?= $d ?></b></td>
          <td data-label="<?= e(t('au.diff_amt')) ?>" class="num"><b class="<?= $d < 0 ? 'neg' : ($d > 0 ? 'pos' : '') ?>"><?= $amt > 0 ? '+' : '' ?><?= e(money($amt)) ?></b></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr class="grand-row"><td colspan="4"><b><?= e(t('au.short_amt')) ?> / <?= e(t('au.excess_amt')) ?></b></td><td class="num"><b class="neg"><?= e(money($a['short_amt'])) ?></b></td><td class="num"><b class="pos"><?= e(money($a['excess_amt'])) ?></b></td></tr>
        <tr class="grand-row"><td colspan="5"><b><?= e(t('au.net_amt')) ?></b></td><td class="num"><b><?= e(money($net)) ?></b></td></tr></tfoot>
    </table></div>
  </details>
  <?php endforeach; ?>
  <?php endif; ?>
</section>
<?php }
