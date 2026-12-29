<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_login(['super_admin']);
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';
    if ($action === 'add') {
        $name = trim($_POST['name'] ?? ''); $type = $_POST['type'] ?? '';
        if (function_exists('is_book') && is_book()) $type = 'food';   // Book section: every stall works like a food stall (the full system)
        if ($name === '' || str_len($name) > 100) flash(t('stall.err_name'), 'error');
        elseif (!in_array($type, ['food', 'book'], true)) flash(t('stall.err_type'), 'error');
        else { $pdo->prepare('INSERT INTO stalls (event_id, name, type) VALUES (?,?,?)')->execute([ev(), $name, $type]); stall_rows_ensure((int)$pdo->lastInsertId()); flash(t('stall.added')); }
    } elseif ($action === 'cats_save') {   // which categories a stall works with
        $sid = (int)($_POST['id'] ?? 0);
        $st = $pdo->prepare("SELECT id, name FROM stalls WHERE id = ? AND event_id = ? AND type = 'food'"); $st->execute([$sid, ev()]); $stall = $st->fetch();
        if (!$stall) flash(t('err.access_denied'), 'error');
        elseif (!catdyn_ready()) flash(t('cat.not_ready'), 'error');
        else {
            $before = stall_cats($sid);
            $new = array_values(array_intersect(cat_all(), array_map('strval', (array)($_POST['cats'] ?? []))));
            $pdo->beginTransaction();
            try {
                $keep = array_values(array_intersect($before, $new));   // categories that stay keep their ON / OFF switches
                $del = array_diff($before, $new);
                $dq = $pdo->prepare('DELETE FROM stall_categories WHERE stall_id = ? AND cat_key = ?'); foreach ($del as $c) $dq->execute([$sid, $c]);
                $ins = $pdo->prepare('INSERT IGNORE INTO stall_categories (stall_id, cat_key) VALUES (?,?)'); foreach (array_diff($new, $keep) as $c) $ins->execute([$sid, $c]);
                $pdo->commit(); stall_rows_ensure($sid); flash(t('cat.stall_saved', ['stall' => $stall['name']]));
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS stall cats] ' . $e->getMessage()); flash(t('api.server'), 'error'); redirect('super/stalls.php'); }
            $gone = array_diff($before, $new);   // categories taken away: their users can no longer order
            if ($gone) {
                $q = $pdo->prepare("SELECT COUNT(*) FROM users WHERE stall_id = ? AND role = 'user' AND is_active = 1 AND category IN ('" . implode("','", array_map(fn($c) => str_replace("'", '', $c), $gone)) . "')"); $q->execute([$sid]);
                $nGone = (int)$q->fetchColumn();
                if ($nGone > 0) flash(t('cat.stall_removed_warn', ['n' => $nGone]), 'info');
            }
        }
    } elseif ($action === 'cashiers_flag') {   // ALL Coupon Cashiers of one stall ON / OFF with one button (an OFF cashier cannot log in and is logged out at the next page)
        $sid = (int)($_POST['id'] ?? 0);
        $st = $pdo->prepare("SELECT id, name FROM stalls WHERE id = ? AND event_id = ?"); $st->execute([$sid, ev()]); $stall = $st->fetch();
        if (!$stall) flash(t('err.access_denied'), 'error');
        else {
            $nq = $pdo->prepare("SELECT COUNT(*) FROM users WHERE stall_id = ? AND role = 'user' AND is_active = 1"); $nq->execute([$sid]); $anyOn = (int)$nq->fetchColumn() > 0;
            $u = $pdo->prepare("UPDATE users SET is_active = ? WHERE stall_id = ? AND role = 'user'"); $u->execute([$anyOn ? 0 : 1, $sid]);
            flash(t($anyOn ? 'scs.cash_off' : 'scs.cash_on', ['stall' => $stall['name'], 'n' => $u->rowCount()]));
        }
    } elseif ($action === 'cat_close') {   // the OFF that was waiting: only when today's cash of the stall is collected and tally
        $sid = (int)($_POST['id'] ?? 0); $c = (string)($_POST['cat'] ?? '');
        $st = $pdo->prepare("SELECT id, name FROM stalls WHERE id = ? AND event_id = ? AND type = 'food'"); $st->execute([$sid, ev()]); $stall = $st->fetch();
        if (!$stall || !scs_pending_ready() || !stall_cat_pending($sid, $c)) flash(t('err.access_denied'), 'error');
        else {
            require_once __DIR__ . '/../includes/tally_data.php';
            $diff = cat_close_diffs($pdo, $sid);
            if ($diff) flash(t('scs.close_mismatch', ['list' => implode(' · ', array_map(fn($d) => $d[0] . ': ' . money($d[1]) . ' / ' . money($d[2]), $diff))]), 'error');
            else {
                $pdo->prepare('UPDATE stall_categories SET cash_on = 0, serving_on = 0, off_pending = 0 WHERE stall_id = ? AND cat_key = ?')->execute([$sid, $c]);
                flash(t('scs.closed', ['stall' => $stall['name'], 'cat' => cat_name($c)]));
            }
        }
    } elseif ($action === 'cat_flag') {   // category ON / OFF and Serving ON / OFF of one stall + category
        $sid = (int)($_POST['id'] ?? 0); $c = (string)($_POST['cat'] ?? ''); $which = (string)($_POST['which'] ?? '');
        $st = $pdo->prepare("SELECT id, name FROM stalls WHERE id = ? AND event_id = ? AND type = 'food'"); $st->execute([$sid, ev()]); $stall = $st->fetch();
        if (!$stall || !cat_valid($c) || !in_array($which, ['cash', 'serving'], true)) flash(t('err.access_denied'), 'error');
        elseif (!scs_ready()) flash(t('cset.err_sql'), 'error');
        elseif ($which === 'serving' && cat_mode($c) === 'barcode') flash(t('err.access_denied'), 'error');   // Barcode system: the Coupon Cashier sells directly, there is no Serving
        elseif (!stall_cat_ok($sid, $c)) flash(t('cat.err_stall', ['cat' => cat_name($c), 'stall' => $stall['name']]), 'error');
        else {
            $fl = scs_flags(true)[$sid][$c] ?? ['cash' => true, 'serving' => true];
            $pdo->beginTransaction();
            try {
                if ($which === 'cash') {
                    $hadToday = false;
                    if ($fl['cash'] && empty($fl['pending']) && scs_pending_ready()) { $hq = $pdo->prepare('SELECT 1 FROM orders o WHERE o.stall_id = ? AND o.category = ? AND ' . biz_day_sql('o.created_at') . ' = ? LIMIT 1'); $hq->execute([$sid, $c, business_date()]); $hadToday = (bool)$hq->fetchColumn(); }
                    if ($fl['cash'] && !empty($fl['pending'])) {   // OFF was waiting for the tally: switched back, the category stays ON and Serving comes back ON with it
                        $pdo->prepare('UPDATE stall_categories SET off_pending = 0, serving_on = ? WHERE stall_id = ? AND cat_key = ?')->execute([cat_mode($c) === 'barcode' ? 0 : 1, $sid, $c]);
                        flash(t('scs.pend_cancel', ['stall' => $stall['name'], 'cat' => cat_name($c)]));
                    } elseif ($hadToday) {   // there is cash of today: first stop the orders, the cash side stays as it is until it is collected and tally (button "Close")
                        $pdo->prepare('UPDATE stall_categories SET off_pending = 1, serving_on = 0 WHERE stall_id = ? AND cat_key = ?')->execute([$sid, $c]);
                        $n = seller_off_finalize($pdo, $sid, $c);
                        flash(t('scs.pend_set', ['stall' => $stall['name'], 'cat' => cat_name($c), 'n' => $n]));
                    } elseif ($fl['cash']) {   // category OFF: Serving goes OFF with it, the lines still waiting for a seller are closed as delivered
                        $pdo->prepare('UPDATE stall_categories SET cash_on = 0, serving_on = 0' . (scs_pending_ready() ? ', off_pending = 0' : '') . ' WHERE stall_id = ? AND cat_key = ?')->execute([$sid, $c]);
                        $n = seller_off_finalize($pdo, $sid, $c);
                        flash(t('scs.cat_off', ['stall' => $stall['name'], 'cat' => cat_name($c), 'n' => $n]));
                    } else {
                        $pdo->prepare('UPDATE stall_categories SET cash_on = 1, serving_on = ? WHERE stall_id = ? AND cat_key = ?')->execute([cat_mode($c) === 'barcode' ? 0 : 1, $sid, $c]);   // Serving comes ON with the category (else every coupon would be closed as delivered at once)
                        flash(t('scs.cat_on', ['stall' => $stall['name'], 'cat' => cat_name($c)]));
                    }
                } elseif (!$fl['cash']) {
                    flash(t('scs.err_serving_cat'), 'error');
                } elseif ($fl['serving']) {
                    $pdo->prepare('UPDATE stall_categories SET serving_on = 0 WHERE stall_id = ? AND cat_key = ?')->execute([$sid, $c]);
                    $n = seller_off_finalize($pdo, $sid, $c);
                    flash(t('sro.now_off', ['n' => $n]));
                } else {
                    $pdo->prepare('UPDATE stall_categories SET serving_on = 1 WHERE stall_id = ? AND cat_key = ?')->execute([$sid, $c]);
                    flash(t('sro.now_on'));
                }
                $pdo->commit();
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS stall cat flag] ' . $e->getMessage()); flash(t('api.server'), 'error'); }
        }
    } elseif ($action === 'dmix_flag') {   // direct collection MIX ON / OFF of one stall admin (his categories that are OFF are collected as one amount)
        $sid = (int)($_POST['id'] ?? 0); $aid = (int)($_POST['admin'] ?? 0);
        $st = $pdo->prepare("SELECT id, name FROM stalls WHERE id = ? AND event_id = ? AND type = 'food'"); $st->execute([$sid, ev()]); $stall = $st->fetch();
        $adm = $stall ? (dmix_admins($sid)[$aid] ?? null) : null;
        if (!$stall || !$adm) flash(t('dmix.err_na'), 'error');
        else {
            $in = implode(',', array_map(fn($c) => $pdo->quote($c), $adm['cats']));
            $hq = $pdo->prepare("SELECT (SELECT COUNT(*) FROM cash_entries WHERE stall_id = ? AND entry_date = ? AND category IN ($in)) + (SELECT COUNT(*) FROM direct_collections WHERE stall_id = ? AND entry_date = ? AND category IN ($in))");
            try { $hq->execute([$sid, business_date(), $sid, business_date()]); $had = (int)$hq->fetchColumn(); } catch (Throwable $e) { $had = 0; }
            if ($had > 0) flash(t('dmix.err_today'), 'error');   // today's entries are already saved one by one: switching now would split / double them
            else {
                $pdo->prepare('UPDATE users SET direct_mix = ? WHERE id = ? AND stall_id = ? AND role = \'stall_admin\'')->execute([$adm['on'] ? 0 : 1, $aid, $sid]);
                flash(t($adm['on'] ? 'dmix.now_off' : 'dmix.now_on', ['stall' => $stall['name'], 'name' => $adm['name']]));
            }
        }
    } elseif ($action === 'delete') {   // only a stall that was never used (made by mistake); a stall with records can only be switched OFF
        require_once __DIR__ . '/../includes/stall_delete.php';
        [$ok, $msg] = stall_delete($pdo, (int)($_POST['id'] ?? 0)); flash($msg, $ok ? 'success' : 'error');
    } elseif ($action === 'toggle') {
        $sid = (int)($_POST['id'] ?? 0); $on = (string)($_POST['on'] ?? '') === '1' ? 1 : 0;   // the wanted state is sent, so a double click never switches it back. OFF: nobody of the stall can log in, logged-in people are out at their next page
        $st = $pdo->prepare('SELECT name FROM stalls WHERE id = ? AND event_id = ?'); $st->execute([$sid, ev()]); $nm = $st->fetchColumn();
        if ($nm === false) flash(t('err.access_denied'), 'error');
        else { $pdo->prepare('UPDATE stalls SET is_active = ? WHERE id = ? AND event_id = ?')->execute([$on, $sid, ev()]); flash(t($on ? 'stall.now_on' : 'stall.now_off', ['stall' => $nm])); }
    }
    redirect('super/stalls.php');
}

$stalls = $pdo->query('SELECT s.*, (SELECT COUNT(*) FROM users u WHERE u.stall_id = s.id AND u.role = "stall_admin") admins,
                              (SELECT COUNT(*) FROM users u WHERE u.stall_id = s.id AND u.role = "user") takers,
                              (SELECT COUNT(*) FROM users u WHERE u.stall_id = s.id AND u.role = "seller") sellers,
                              (SELECT COUNT(*) FROM users u WHERE u.stall_id = s.id) people,
                              (SELECT COUNT(*) FROM stall_items si WHERE si.stall_id = s.id) items
                       FROM stalls s WHERE s.event_id = ' . ev() . ' ORDER BY s.type, s.name')->fetchAll();
$cnt = [];   // stall => category => [users, sellers, items]
foreach ($pdo->query('SELECT u.stall_id, u.category, u.role, COUNT(*) n FROM users u JOIN stalls s ON s.id = u.stall_id WHERE s.event_id = ' . ev() . ' AND u.role IN ("user","seller") AND u.category IS NOT NULL GROUP BY u.stall_id, u.category, u.role')->fetchAll() as $r)
    $cnt[(int)$r['stall_id']][$r['category']][$r['role'] === 'user' ? 0 : 1] = (int)$r['n'];
foreach ($pdo->query('SELECT si.stall_id, i.category, COUNT(*) n FROM stall_items si JOIN items i ON i.id = si.item_id JOIN stalls s ON s.id = si.stall_id WHERE s.event_id = ' . ev() . ' GROUP BY si.stall_id, i.category')->fetchAll() as $r)
    $cnt[(int)$r['stall_id']][$r['category']][2] = (int)$r['n'];
render_header(t('nav.stalls'), 'stalls');
?>
<h1 class="page-title"><?= e(t('nav.stalls')) ?></h1>

<section class="card">
  <h2><?= e(t('stall.add_title')) ?></h2>
  <form method="post" class="form-row">
    <?= csrf_field() ?><input type="hidden" name="action" value="add">
    <label class="field grow"><span><?= e(t('stall.f_name')) ?></span><input name="name" required maxlength="100" placeholder="<?= e(t('stall.ph_name')) ?>"></label>
    <?php if (!is_book()): ?><label class="field"><span><?= e(t('stall.f_type')) ?></span>
      <select name="type"><option value="food"><?= e(t('stall.type_food')) ?></option></select></label><?php endif; ?>
    <div class="field-actions"><button class="btn btn-primary"><?= e(t('stall.btn_add')) ?></button></div>
  </form>
  <?php if (!is_book()): ?><p class="muted small"><?= e(t('stall.type_note')) ?></p><?php endif; ?>
</section>

<section class="card">
  <h2><?= e(t('stall.all_title')) ?> <span class="muted">(<?= count($stalls) ?>)</span></h2>
  <?php if (!$stalls): ?><p class="empty"><?= e(t('stall.empty')) ?></p><?php else: ?>
  <table class="rtable">
    <thead><tr><th><?= e(t('common.stall')) ?></th><th><?= e(t('stall.f_type')) ?></th><th class="num"><?= e(t('role.stall_admin')) ?></th><th class="num"><?= e(t('stall.takers')) ?></th><th class="num"><?= e(t('stall.sellers')) ?></th><th class="num"><?= e(t('th.items')) ?></th><th><?= e(t('th.status')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($stalls as $s): $q = '?stall=' . (int)$s['id']; ?>
      <tr class="stl-row <?= $s['is_active'] ? '' : 'row-off' ?>">
        <td data-label="<?= e(t('common.stall')) ?>"><b><?= e($s['name']) ?></b>
          </td>
        <td data-label="<?= e(t('stall.f_type')) ?>"><span class="badge <?= $s['type'] === 'food' ? 'b-amber' : 'b-blue' ?>"><?= e(stall_type_t($s['type'])) ?></span></td>
        <td data-label="<?= e(t('role.stall_admin')) ?>" class="num"><?= (int)$s['admins'] ?></td>
        <td data-label="<?= e(t('stall.takers')) ?>" class="num"><?= (int)$s['takers'] ?></td>
        <td data-label="<?= e(t('stall.sellers')) ?>" class="num"><?= (int)$s['sellers'] ?></td>
        <td data-label="<?= e(t('th.items')) ?>" class="num"><?= (int)$s['items'] ?></td>
        <td data-label="<?= e(t('th.status')) ?>"><span class="badge <?= $s['is_active'] ? 'b-green' : 'b-grey' ?>"><?= e($s['is_active'] ? t('common.active') : t('users.disabled')) ?></span></td>
        <td class="actions">
          <?php if ($s['type'] === 'food' && page_can('items')): ?><a class="btn btn-outline btn-sm" href="<?= e(url('stall/items.php' . $q)) ?>"><?= e(t('nav.items')) ?></a><?php endif; ?>
          <?php if (page_can('stock')): ?><a class="btn btn-outline btn-sm" href="<?= e(url('stall/stock.php' . $q)) ?>"><?= e(t('nav.stock_order')) ?></a><?php endif; ?>
          <?php if ($s['type'] === 'food'): ?>
          <?php if (page_can('stallusers')): ?><a class="btn btn-outline btn-sm" href="<?= e(url('stall/users.php' . $q)) ?>"><?= e(t('nav.users')) ?></a><?php endif; ?>
          <?php if (page_can('orders')): ?><a class="btn btn-outline btn-sm" href="<?= e(url('stall/orders.php' . $q)) ?>"><?= e(t('nav.orders_report')) ?></a><?php endif; ?>
          <?php endif; ?>
          <form method="post" class="inline stl-sw"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><input type="hidden" name="on" value="<?= $s['is_active'] ? 0 : 1 ?>">
            <button class="sw <?= $s['is_active'] ? 'sw-on' : 'sw-off' ?>" onclick="return confirm(<?= e(json_encode(t($s['is_active'] ? 'stall.confirm_off' : 'stall.confirm_on', ['stall' => $s['name']]), JSON_UNESCAPED_UNICODE)) ?>)"><i></i><span><?= e($s['is_active'] ? t('cset.on') : t('cset.off')) ?></span></button></form>
          <form method="post" class="inline stl-sw"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
            <button class="btn btn-danger btn-sm" onclick="return confirm(<?= e(json_encode(t('stall.confirm_delete', ['stall' => $s['name'], 'n' => (int)$s['people']]), JSON_UNESCAPED_UNICODE)) ?>)"><?= e(t('menu.delete')) ?></button></form>
        </td>
      </tr>
      <?php if ($s['type'] === 'food'): ?>
      <tr class="catpick-row <?= $s['is_active'] ? '' : 'row-off' ?>"><td colspan="8">
          <?php $have = stall_cats((int)$s['id']); ?>
          <form method="post" class="cat-pick"><?= csrf_field() ?><input type="hidden" name="action" value="cats_save"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
            <div class="muted small"><?= e(t('cat.stall_hint')) ?></div>
            <div class="cat-box"><?php foreach (cat_all() as $c): $k = $cnt[(int)$s['id']][$c] ?? []; ?>
              <label class="cat-chip <?= cat_is_on($c) ? '' : 'off' ?>"><input type="checkbox" name="cats[]" value="<?= e($c) ?>" <?= in_array($c, $have, true) ? 'checked' : '' ?>> <?= e(cat_icon($c)) ?> <b><?= e(cat_name($c)) ?></b> <small><?= e(t('cat.counts', ['u' => (int)($k[0] ?? 0), 's' => (int)($k[1] ?? 0), 'i' => (int)($k[2] ?? 0)])) ?></small></label>
            <?php endforeach; ?></div>
            <?php if (!$have): ?><div class="cat-warn">⚠️ <?= e(t('cat.stall_none')) ?></div><?php endif; ?>
            <button class="btn btn-primary btn-sm"><?= e(t('cat.stall_save')) ?></button>
          </form>
          <?php $cq = $pdo->prepare("SELECT COUNT(*) n, COALESCE(SUM(is_active), 0) a FROM users WHERE stall_id = ? AND role = 'user'"); $cq->execute([(int)$s['id']]); $cr = $cq->fetch(); if ((int)$cr['n'] > 0): $cOn = (int)$cr['a'] > 0; ?>
          <div class="scs-box"><div class="scs-row"><b class="scs-name">🎟 <?= e(t('scs.cashiers')) ?> <small class="muted">(<?= (int)$cr['a'] ?>/<?= (int)$cr['n'] ?>)</small></b>
            <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="cashiers_flag"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
              <button class="sw <?= $cOn ? 'sw-on' : 'sw-off' ?>" onclick="return confirm(<?= e(json_encode(t($cOn ? 'scs.confirm_cash_off' : 'scs.confirm_cash_on'), JSON_UNESCAPED_UNICODE)) ?>)"><i></i><span><?= e($cOn ? t('cset.on') : t('cset.off')) ?></span></button></form></div></div>
          <?php endif; ?>
          <?php if ($have && scs_ready()): ?>
          <div class="scs-box"><div class="muted small"><?= e(t('scs.hint')) ?></div>
            <?php foreach ($have as $c): $fl = scs_flags()[(int)$s['id']][$c] ?? ['cash' => true, 'serving' => true]; ?>
            <div class="scs-row"><b class="scs-name"><?= e(cat_icon($c)) ?> <?= e(cat_name($c)) ?></b>
              <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="cat_flag"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><input type="hidden" name="cat" value="<?= e($c) ?>"><input type="hidden" name="which" value="cash">
                <span class="scs-lbl"><?= e(t('scs.cat')) ?></span>
                <button class="sw <?= $fl['cash'] ? 'sw-on' : 'sw-off' ?>" onclick="return confirm(<?= e(json_encode(t($fl['cash'] ? 'scs.confirm_cat_off' : 'scs.confirm_cat_on'), JSON_UNESCAPED_UNICODE)) ?>)"><i></i><span><?= e($fl['cash'] ? t('cset.on') : t('cset.off')) ?></span></button></form>
              <?php if (!empty($fl['pending'])): ?><span class="badge warn"><?= e(t('scs.pending')) ?></span>
              <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="cat_close"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><input type="hidden" name="cat" value="<?= e($c) ?>"><button class="btn sm" onclick="return confirm(<?= e(json_encode(t('scs.confirm_close'), JSON_UNESCAPED_UNICODE)) ?>)"><?= e(t('scs.close_btn')) ?></button></form><?php endif; ?>
              <?php if (cat_mode($c) !== 'barcode'): ?><form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="cat_flag"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><input type="hidden" name="cat" value="<?= e($c) ?>"><input type="hidden" name="which" value="serving">
                <span class="scs-lbl"><?= e(t('scs.serving')) ?></span>
                <button class="sw <?= $fl['serving'] ? 'sw-on' : 'sw-off' ?>" <?= $fl['cash'] ? '' : 'disabled title="' . e(t('scs.err_serving_cat')) . '"' ?> onclick="return confirm(<?= e(json_encode(t($fl['serving'] ? 'sro.confirm_off' : 'sro.confirm_on'), JSON_UNESCAPED_UNICODE)) ?>)"><i></i><span><?= e($fl['serving'] ? t('cset.on') : t('cset.off')) ?></span></button></form><?php endif; ?>
              <?php if ($fl['cash'] && !$fl['serving'] && cat_mode($c) !== 'barcode'): ?><span class="badge warn" style="white-space:normal"><?= e(t('sro.warn_off')) ?></span><?php endif; ?>
              <?php if (!$fl['cash']): ?><span class="muted small">➜ <?= e(t('scs.direct_note')) ?></span><?php endif; ?>
            </div>
            <?php endforeach; ?>
            <?php foreach (dmix_admins((int)$s['id']) as $aid => $a): ?>
            <div class="scs-row"><b class="scs-name">🔗 <?= e(t('dmix.label')) ?> <small class="muted">(<?= e($a['name']) ?> · <?= e(implode(' + ', array_map('cat_name', $a['cats']))) ?>)</small></b>
              <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="dmix_flag"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><input type="hidden" name="admin" value="<?= (int)$aid ?>">
                <button class="sw <?= $a['on'] ? 'sw-on' : 'sw-off' ?>" onclick="return confirm(<?= e(json_encode(t($a['on'] ? 'dmix.confirm_off' : 'dmix.confirm_on'), JSON_UNESCAPED_UNICODE)) ?>)"><i></i><span><?= e($a['on'] ? t('cset.on') : t('cset.off')) ?></span></button></form>
              <span class="muted small">➜ <?= e(t('dmix.note')) ?></span></div>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
      </td></tr>
      <?php endif; ?>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</section>
<?php render_footer(); ?>
