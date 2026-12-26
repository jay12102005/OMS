<?php
// Super admin: Categories of this event - ON / OFF, create a new one, rename (Garam / Namkeen / Ice are there from the start).
// ON  = users, sellers and menus can be created; the category is in the stall report, tally and user cash.
// OFF = only items can be added; nothing of it is counted in reports, tally or user cash.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/settings_ui.php';
require_login(['super_admin']);
$setReady = app_settings_ready();
$dynReady = catdyn_ready();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? 'toggle';
    $c = $_POST['cat'] ?? '';
    $pdo = db();
    $cleanName = function (string $n): string { return trim(preg_replace('/\s+/u', ' ', $n)); };
    $modeIn = (string)($_POST['mode'] ?? 'scan') === 'barcode' ? 'barcode' : 'scan';   // order system of the category
    $bomNew = $action === 'create' && (string)($_POST['mode'] ?? '') === 'bom';   // BOM (raw materials for recipes): only when a category is created, it cannot be changed later
    $isBom = isset(bom_cats()[$c]);
    $cleanIcon = function (string $i): string { $i = trim($i); return mb_strlen($i) > 8 ? mb_substr($i, 0, 8) : $i; };
    $dupName = function (string $n, string $exceptKey = '') { foreach (array_merge(cat_all(), array_keys(bom_cats())) as $k) if ($k !== $exceptKey && mb_strtolower(cat_name($k)) === mb_strtolower($n)) return true; return false; };
    try {
        if ($action === 'create') {
            $name = $cleanName((string)($_POST['name'] ?? '')); $icon = $cleanIcon((string)($_POST['icon'] ?? ''));
            if (!$dynReady) flash(t('cat.not_ready'), 'error');
            elseif ($name === '' || mb_strlen($name) > 40) flash(t('cset.err_name'), 'error');
            elseif ($dupName($name)) flash(t('cset.err_dup'), 'error');
            elseif ($bomNew && !bom_ready()) flash(t('bom.err_sql'), 'error');
            elseif (count(cat_all()) + count(bom_cats()) >= 12) flash(t('cat.err_max'), 'error');
            else {
                $pdo->beginTransaction();
                try {
                    $so = (int)$pdo->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM categories WHERE event_id = ' . (int)ev())->fetchColumn();
                    $pdo->prepare('INSERT INTO categories (event_id, cat_key, name, icon, sort_order) VALUES (?,?,?,?,?)')->execute([ev(), 'x' . bin2hex(random_bytes(4)), $name, $icon !== '' ? $icon : null, $so]);
                    $nid = (int)$pdo->lastInsertId();
                    if (catmode_ready()) $pdo->prepare('UPDATE categories SET order_mode = ? WHERE id = ?')->execute([$bomNew ? 'bom' : $modeIn, $nid]);
                    $pdo->prepare('UPDATE categories SET cat_key = ? WHERE id = ?')->execute(['c' . $nid, $nid]);
                    $pdo->commit(); flash(t('cset.created', ['name' => $name]));
                } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
            }
        } elseif ($action === 'rename') {
            $name = $cleanName((string)($_POST['name'] ?? '')); $icon = $cleanIcon((string)($_POST['icon'] ?? ''));
            $builtin = isset(CAT_DEFAULTS[$c]);
            if (!$dynReady) flash(t('cat.not_ready'), 'error');
            elseif (!cat_valid($c) && !$isBom) flash(t('cset.err_cat'), 'error');
            elseif (mb_strlen($name) > 40 || ($name === '' && !$builtin)) flash(t('cset.err_name'), 'error');
            elseif ($name !== '' && $dupName($name, $c)) flash(t('cset.err_dup'), 'error');
            else {
                $pdo->prepare('UPDATE categories SET name = ?, icon = ? WHERE event_id = ? AND cat_key = ?')->execute([$name !== '' ? $name : null, $icon !== '' ? $icon : null, ev(), $c]);
                $wasBar = cat_mode($c) === 'barcode';
                if (catmode_ready() && !$isBom) $pdo->prepare('UPDATE categories SET order_mode = ? WHERE event_id = ? AND cat_key = ?')->execute([$modeIn, ev(), $c]);
                // Barcode has no Serving (its switch is OFF). Back to Scan & Delivery: Serving comes ON again, else every new coupon would be closed as delivered at once
                if ($wasBar && $modeIn === 'scan' && scs_ready()) $pdo->prepare('UPDATE stall_categories sc JOIN stalls s ON s.id = sc.stall_id SET sc.serving_on = 1 WHERE s.event_id = ? AND sc.cat_key = ? AND sc.cash_on = 1' . (scs_pending_ready() ? ' AND sc.off_pending = 0' : ''))->execute([ev(), $c]);
                flash(t('cset.renamed'));
            }
        }
    } catch (PDOException $e) { flash(t('cset.err_sql'), 'error'); }
    redirect('super/settings_cats.php');
}
render_header(t('set.cats'), 'settings');
settings_tabs('cats');
?>
<h1 class="page-title"><?= e(t('set.cats')) ?></h1>
<?php if (!$setReady): ?><div class="alert alert-error"><?= e(t('cset.err_sql')) ?></div><?php endif; ?>
<?php if (!$dynReady): ?><div class="alert alert-error"><?= e(t('cat.not_ready')) ?></div><?php endif; ?>
<section class="card">
  <p class="muted small"><?= e(t('cat.set_note')) ?></p>
  <div class="set-list">
  <?php foreach (array_merge(cat_all(), array_keys(bom_cats())) as $c): $isB = isset(bom_cats()[$c]); ?>
    <form method="post" class="set-row">
      <?= csrf_field() ?><input type="hidden" name="cat" value="<?= e($c) ?>">
      <b class="set-name"><?= e(cat_icon($c)) ?> <?= e(cat_name($c)) ?> <?php if (catmode_ready()): ?><span class="badge <?= $isB ? 'b-green' : (cat_mode($c) === 'barcode' ? 'b-blue' : 'b-grey') ?>"><?= e(t('cmode.' . ($isB ? 'bom' : cat_mode($c)))) ?></span><?php endif; ?></b>
    </form>
    <?php if ($dynReady): $rw = cat_rows()[$c] ?? bom_cats()[$c]; ?>
    <details class="cat-edit"><summary><?= e(t('cset.rename')) ?></summary>
      <form method="post" class="form-row">
        <?= csrf_field() ?><input type="hidden" name="action" value="rename"><input type="hidden" name="cat" value="<?= e($c) ?>">
        <label class="field grow"><span><?= e(t('cset.f_name')) ?></span><input name="name" maxlength="40" value="<?= e((string)($rw['name'] ?? '')) ?>" placeholder="<?= e(cat_name($c)) ?>"></label>
        <label class="field"><span><?= e(t('cset.f_icon')) ?></span><input name="icon" maxlength="8" size="4" value="<?= e((string)($rw['icon'] ?? '')) ?>" placeholder="<?= e(cat_icon($c)) ?>"></label>
        <?php if (catmode_ready() && !$isB): ?><label class="field"><span><?= e(t('cmode.label')) ?></span><select name="mode"><option value="scan" <?= cat_mode($c) === 'scan' ? 'selected' : '' ?>><?= e(t('cmode.scan')) ?></option><option value="barcode" <?= cat_mode($c) === 'barcode' ? 'selected' : '' ?>><?= e(t('cmode.barcode')) ?></option></select></label><?php endif; ?>
        <div class="field-actions"><button class="btn btn-sm"><?= e(t('common.save')) ?></button></div>
      </form>
    </details>
    <?php endif; ?>
  <?php endforeach; ?>
  </div>
  <p class="muted small">ℹ️ <?= e(t('cset.cats_where')) ?></p>
</section>
<section class="card">
  <h2><?= e(t('cset.new_title')) ?></h2>
  <form method="post" class="form-row">
    <?= csrf_field() ?><input type="hidden" name="action" value="create">
    <label class="field grow"><span><?= e(t('cset.f_name')) ?></span><input name="name" required maxlength="40" <?= $dynReady ? '' : 'disabled' ?> placeholder="<?= e(t('cset.ph_name')) ?>"></label>
    <label class="field"><span><?= e(t('cset.f_icon')) ?></span><input name="icon" maxlength="8" size="4" <?= $dynReady ? '' : 'disabled' ?> placeholder="🍰"></label>
    <?php if (catmode_ready()): ?><label class="field"><span><?= e(t('cmode.label')) ?></span><select name="mode"><option value="scan"><?= e(t('cmode.scan')) ?></option><option value="barcode"><?= e(t('cmode.barcode')) ?></option><option value="bom"><?= e(t('cmode.bom')) ?></option></select></label><?php endif; ?>
    <div class="field-actions"><button class="btn btn-primary" <?= $dynReady ? '' : 'disabled' ?>><?= e(t('cset.btn_create')) ?></button></div>
  </form>
  <p class="muted small"><?= e(t('cset.new_note')) ?></p>
  <?php if (catmode_ready()): ?><p class="muted small">ℹ️ <?= e(t('cmode.note')) ?></p><p class="muted small">ℹ️ <?= e(t('cmode.note_bom')) ?></p><?php endif; ?>
</section>
<?php render_footer(); ?>
