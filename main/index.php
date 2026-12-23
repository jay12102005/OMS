<?php
// Main admin panel: create / rename / activate events, open any event as its super admin
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/main_ui.php';
require_once __DIR__ . '/../includes/splash.php';
$me = require_main();
unset($_SESSION['main_ev']);
$pdo = db();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0'); header('Pragma: no-cache');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) { flash(t('main.splash_err_big'), 'error'); redirect('main/index.php'); }   // a file bigger than the server's upload limit empties the whole form
    csrf_verify();
    $a = $_POST['action'] ?? ''; $id = (int)($_POST['id'] ?? 0);
    if (!main_has('ev_manage')) { flash(t('mp.denied'), 'error'); redirect('main/index.php'); }   // staff without the "events" right can only open events
    $spErr = fn(string $k) => t('main.splash_err_' . $k);
    $spDone = function (int $eid, array $file) use ($spErr) {   // saves the picture; returns a flash message (and its kind)
        if ($k = splash_save($eid, $file)) return [$spErr($k), 'error'];
        return [splash_transparency($eid) < 0.02 ? t('main.splash_warn_bg') : t('main.splash_saved'), splash_transparency($eid) < 0.02 ? 'error' : 'ok'];
    };
    $spColours = function (int $eid) {   // the colours picked by hand (only when the admin really touched a picker); returns a warning message or null
        if (($_POST['colors_touched'] ?? '0') !== '1') return null;
        $r = splash_set_colours($eid, $_POST['splash_left'] ?? '', $_POST['splash_right'] ?? '');
        return $r === null ? t('main.splash_err_colour') : ($r ? t('main.splash_colors_fixed') : null);
    };
    if ($a === 'create') {
        $name = trim($_POST['name'] ?? ''); $an = trim($_POST['admin_name'] ?? ''); $au = trim($_POST['admin_user'] ?? ''); $ap = (string)($_POST['admin_pass'] ?? '');
        if ($name === '' || str_len($name) > 100) flash(t('main.err_name'), 'error');
        elseif ($an === '' || str_len($an) > 100) flash(t('users.err_name'), 'error');
        elseif (!preg_match('/^[A-Za-z0-9_.]{3,30}$/', $au)) flash(t('users.err_username'), 'error');
        elseif (strlen($ap) < 6) flash(t('users.err_password'), 'error');
        elseif (($oe = $pdo->prepare('SELECT e.name FROM users u JOIN events e ON e.id = u.event_id WHERE UPPER(u.username) = UPPER(?) LIMIT 1')) && $oe->execute([$au]) && ($oen = $oe->fetchColumn()) !== false) flash(t('users.err_other_ev', ['event' => $oen]), 'error');
        elseif (($spk = splash_check($_FILES['splash'] ?? null)) && $spk !== 'none') flash($spErr($spk), 'error');   // a wrong picture stops the creation: nothing is half-made
        else {
            $pdo->beginTransaction();
            try {
                $pdo->prepare('INSERT INTO events (name, is_active) VALUES (?, 0)')->execute([$name]);
                $eid = (int)$pdo->lastInsertId();
                $sec0 = in_array($_POST['sections'] ?? 'both', ['food', 'book'], true) && sa_sections_ready() ? $_POST['sections'] : 'both';
                $pdo->prepare("INSERT INTO users (event_id, name, username, password, role" . (sa_sections_ready() ? ', sections' : '') . ") VALUES (?,?,?,?, 'super_admin'" . (sa_sections_ready() ? ',?' : '') . ")")
                    ->execute(array_merge([$eid, $an, $au, password_hash($ap, PASSWORD_DEFAULT)], sa_sections_ready() ? [$sec0] : []));
                if (event_admin_ready()) $pdo->prepare('UPDATE events SET admin_name = ?, admin_username = ?, admin_password = ? WHERE id = ?')->execute([$an, $au, $ap, $eid]);   // only to SHOW it on this page (what was typed when the event was made)
                $ins = $pdo->prepare('INSERT INTO event_rounds (event_id, round_no, start_time, time_lock, is_active) VALUES (?,?,?,1,1)');
                foreach ([1 => '17:00:00', 2 => '19:00:00', 3 => '21:00:00'] as $no => $tm) { try { $ins->execute([$eid, $no, $tm]); } catch (Throwable $e) {} }
                if (catdyn_ready()) { $ci = $pdo->prepare('INSERT INTO categories (event_id, cat_key, sort_order) VALUES (?,?,?)'); foreach (['nasta', 'namkeen', 'ice'] as $i => $ck) $ci->execute([$eid, $ck, $i + 1]); }   // the 3 built-in categories of the new event
                $pdo->commit(); if ($sec0 !== 'food') book_twin_ensure($eid); flash(t('main.created'));
                if (!empty($_FILES['splash']) && ($_FILES['splash']['error'] ?? 4) !== UPLOAD_ERR_NO_FILE) {
                    [$m, $kind] = $spDone($eid, $_FILES['splash']); flash($m, $kind === 'error' ? 'error' : 'success');
                    if (splash_has($eid) && ($cm = $spColours($eid))) flash($cm, 'error');
                }
            } catch (Throwable $e) { $pdo->rollBack(); flash(t('main.err_create'), 'error'); }
        }
    } elseif ($a === 'splash' && event_row($id)) {
        if (($spk = splash_check($_FILES['splash'] ?? null)) !== null) flash($spk === 'none' ? t('main.splash_choose') : $spErr($spk), 'error');
        else {
            [$m, $kind] = $spDone($id, $_FILES['splash']); flash($m, $kind === 'error' ? 'error' : 'success');
            if (splash_has($id) && ($cm = $spColours($id))) flash($cm, 'error');
        }
    } elseif ($a === 'splash_colors' && event_row($id)) {   // colours only, the picture stays
        if (!splash_has($id)) flash(t('main.splash_none'), 'error');
        else { $r = splash_set_colours($id, $_POST['splash_left'] ?? '', $_POST['splash_right'] ?? ''); flash($r === null ? t('main.splash_err_colour') : t('main.splash_colors_saved') . ($r ? ' ' . t('main.splash_colors_fixed') : ''), $r === null ? 'error' : 'success'); }
    } elseif ($a === 'splash_del' && event_row($id)) {
        splash_delete($id); flash(t('main.splash_removed'));
    } elseif ($a === 'sa_pass' && event_row($id)) {   // the main admin changes the password of the event's super admin BY HAND (nothing changes it automatically)
        $np = (string)($_POST['new_pass'] ?? '');
        $sa = $pdo->prepare("SELECT id FROM users WHERE event_id = ? AND role = 'super_admin' ORDER BY id LIMIT 1"); $sa->execute([$id]); $sid = (int)$sa->fetchColumn();
        if (!$sid) flash(t('main.sa_none'), 'error');
        elseif (strlen($np) < 6) flash(t('users.err_password'), 'error');
        else {
            $pdo->prepare('UPDATE users SET password = ?, pw_plain = NULL WHERE id = ?')->execute([password_hash($np, PASSWORD_DEFAULT), $sid]);
            if (event_admin_ready()) $pdo->prepare('UPDATE events SET admin_password = ? WHERE id = ?')->execute([$np, $id]);
            flash(t('main.sa_pass_saved'));
        }
    } elseif (in_array($a, ['sa_add', 'sa_sec', 'sa_pw', 'sa_tog', 'sa_del'], true) && event_row($id)) {   // several super admins per event; each is limited to Food, Book or both
        $secOf = fn($v) => in_array($v, ['food', 'book', 'both'], true) ? $v : 'both';
        $uid = (int)($_POST['uid'] ?? 0); $sec = $secOf((string)($_POST['sections'] ?? 'both'));
        $cnt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE event_id = ? AND role = 'super_admin'"); $cnt->execute([$id]); $nSa = (int)$cnt->fetchColumn();
        $cntA = $pdo->prepare("SELECT COUNT(*) FROM users WHERE event_id = ? AND role = 'super_admin' AND is_active = 1"); $cntA->execute([$id]); $nActive = (int)$cntA->fetchColumn();
        $own = $pdo->prepare("SELECT id, is_active FROM users WHERE id = ? AND event_id = ? AND role = 'super_admin'"); $own->execute([$uid, $id]); $target = $own->fetch() ?: null;
        if (!sa_sections_ready()) flash(t('msa.sql'), 'error');
        elseif ($a === 'sa_add') {
            $an = trim($_POST['admin_name'] ?? ''); $au = trim($_POST['admin_user'] ?? ''); $ap = (string)($_POST['admin_pass'] ?? '');
            if ($an === '' || str_len($an) > 100) flash(t('users.err_name'), 'error');
            elseif (!preg_match('/^[A-Za-z0-9_.]{3,30}$/', $au)) flash(t('users.err_username'), 'error');
            elseif (strlen($ap) < 6) flash(t('users.err_password'), 'error');
            elseif (($oe = $pdo->prepare('SELECT e.name FROM users u JOIN events e ON e.id = u.event_id WHERE UPPER(u.username) = UPPER(?) LIMIT 1')) && $oe->execute([$au]) && ($oen = $oe->fetchColumn()) !== false) flash(t('users.err_other_ev', ['event' => $oen]), 'error');
            else {
                $pdo->prepare("INSERT INTO users (event_id, name, username, password, role, sections) VALUES (?,?,?,?, 'super_admin', ?)")->execute([$id, $an, $au, password_hash($ap, PASSWORD_DEFAULT), $sec]);
                if ($sec !== 'food') book_twin_ensure($id);
                flash(t('msa.added'));
            }
        }
        elseif (!$target) flash(t('main.sa_none'), 'error');
        elseif ($a === 'sa_sec') { $pdo->prepare('UPDATE users SET sections = ? WHERE id = ?')->execute([$sec, $uid]); if ($sec !== 'food') book_twin_ensure($id); flash(t('main.saved')); }
        elseif ($a === 'sa_pw') {
            $np = (string)($_POST['new_pass'] ?? '');
            if (strlen($np) < 6) flash(t('users.err_password'), 'error');
            else { $pdo->prepare('UPDATE users SET password = ?, pw_plain = NULL WHERE id = ?')->execute([password_hash($np, PASSWORD_DEFAULT), $uid]); flash(t('main.sa_pass_saved')); }
        }
        elseif ($a === 'sa_tog') {
            if ((int)$target['is_active'] === 1 && $nActive <= 1) flash(t('msa.err_last'), 'error');
            else { $pdo->prepare('UPDATE users SET is_active = 1 - is_active WHERE id = ?')->execute([$uid]); flash(t('main.saved')); }
        }
        elseif ($a === 'sa_del') {
            if ($nSa <= 1 || ((int)$target['is_active'] === 1 && $nActive <= 1)) flash(t('msa.err_last'), 'error');
            else { try { $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]); flash(t('main.saved')); } catch (Throwable $e) { flash(t('msa.err_del'), 'error'); } }
        }
    } elseif ($a === 'rename' && event_row($id)) {
        $name = trim($_POST['name'] ?? '');
        if ($name === '' || str_len($name) > 100) flash(t('main.err_name'), 'error');
        else { $pdo->prepare('UPDATE events SET name = ? WHERE id = ?')->execute([$name, $id]); flash(t('main.saved')); }
    } elseif ($a === 'activate' && event_row($id)) {
        $pdo->prepare('UPDATE events SET is_active = 1 WHERE id = ?')->execute([$id]);
        if (section_ready()) $pdo->prepare('UPDATE events SET is_active = 1 WHERE parent_id = ?')->execute([$id]);   // its Book twin follows   // other active events stay active (several events can run together)
    } elseif ($a === 'deactivate' && event_row($id)) {
        $pdo->prepare('UPDATE events SET is_active = 0 WHERE id = ?')->execute([$id]);
        if (section_ready()) $pdo->prepare('UPDATE events SET is_active = 0 WHERE parent_id = ?')->execute([$id]);
    }
    if ($a === 'activate' || $a === 'deactivate') {   // tell what is really active now (read back from the DB)
        $act = $pdo->query('SELECT name FROM events WHERE is_active = 1')->fetchAll(PDO::FETCH_COLUMN);
        flash(t('main.saved') . ' — ' . ($act ? implode(', ', $act) : '0 active'));
    }
    redirect('main/index.php');
}
$rows = $pdo->query('SELECT e.*, (SELECT COUNT(*) FROM stalls s WHERE s.event_id = e.id) n_stalls,
    (SELECT COUNT(*) FROM users u WHERE u.event_id = e.id) n_users,
    (SELECT u.name FROM users u WHERE u.event_id = e.id AND u.role = \'super_admin\' ORDER BY u.id LIMIT 1) sa_name,
    (SELECT u.username FROM users u WHERE u.event_id = e.id AND u.role = \'super_admin\' ORDER BY u.id LIMIT 1) sa_user,
    (SELECT COUNT(*) FROM orders o JOIN stalls s ON s.id = o.stall_id WHERE s.event_id = e.id) n_orders
    FROM events e ' . (section_ready() ? "WHERE e.section = 'food' " : '') . 'ORDER BY e.id DESC')->fetchAll();
$saBy = [];   // all super admins of every event
foreach ($pdo->query("SELECT id, event_id, name, username, is_active" . (sa_sections_ready() ? ', sections' : ", 'both' AS sections") . " FROM users WHERE role = 'super_admin' ORDER BY id")->fetchAll() as $__x) $saBy[(int)$__x['event_id']][] = $__x;
$spField = function (string $l, string $r) {   // two colour pickers (left / right of the splash background) + live preview and logo warning
    return '<span class="sp-col" data-logo="' . e(sp_hex(sp_logo_blue())) . '" style="display:inline-flex;flex-wrap:wrap;gap:8px;align-items:center">'
        . '<label class="field" style="margin:0;flex:0 0 auto;width:auto"><span>' . e(t('main.splash_left')) . '</span><input type="color" name="splash_left" value="' . e($l) . '" style="width:56px;height:40px;padding:2px"></label>'
        . '<label class="field" style="margin:0;flex:0 0 auto;width:auto"><span>' . e(t('main.splash_right')) . '</span><input type="color" name="splash_right" value="' . e($r) . '" style="width:56px;height:40px;padding:2px"></label>'
        . '<input type="hidden" name="colors_touched" value="0">'
        . '<i class="sp-prev" style="display:inline-block;width:90px;height:40px;border-radius:8px;border:1px solid rgba(0,0,0,.12);background:linear-gradient(90deg,' . e($l) . ',' . e($r) . ')"></i>'
        . '<small class="sp-warn alert alert-error" hidden style="margin:0;padding:4px 8px">' . e(t('main.splash_warn_dark')) . '</small></span>';
};
render_header(t('main.events'), 'events');
?>
<h1 class="page-title"><?= e(t('main.events')) ?></h1>
<?php if (main_has('ev_manage')): ?>
<section class="card">
  <h2><?= e(t('main.new_event')) ?></h2>
  <form method="post" class="form-row" enctype="multipart/form-data">
    <?= csrf_field() ?><input type="hidden" name="action" value="create">
    <label class="field"><span><?= e(t('main.event_name')) ?></span><input name="name" required maxlength="100"></label>
    <label class="field"><span><?= e(t('main.admin_name')) ?></span><input name="admin_name" required maxlength="100"></label>
    <label class="field"><span><?= e(t('login.username')) ?></span><input name="admin_user" required pattern="[A-Za-z0-9_.]{3,30}" autocapitalize="none"></label>
    <label class="field"><span><?= e(t('login.password')) ?></span><input name="admin_pass" required minlength="6"></label>
    <label class="field"><span><?= e(t('msa.access')) ?></span><select name="sections"><option value="both">🍽📚 <?= e(t('msa.both')) ?></option><option value="food">🍽 <?= e(t('msa.food')) ?></option><option value="book">📚 <?= e(t('msa.book')) ?></option></select></label>
    <label class="field"><span><?= e(t('main.splash_label')) ?></span><input type="file" name="splash" accept="image/png"></label>
    <?= $spField('#e9f6f0', '#c3ead6') ?>
    <div class="field-actions"><button class="btn btn-primary"><?= e(t('main.create')) ?></button></div>
  </form>
  <p class="muted"><?= e(t('main.splash_hint')) ?></p>
  <p class="muted"><?= e(t('main.one_active')) ?></p>
</section>
<?php endif; ?>
<?php foreach ($rows as $r): ?>
<section class="card">
  <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;justify-content:space-between">
    <h2 style="margin:0"><?= e($r['name']) ?> <span class="badge <?= $r['is_active'] ? 'b-green' : 'b-gray' ?>"><?= e(t($r['is_active'] ? 'main.active' : 'main.inactive')) ?></span></h2>
    <span class="muted"><?= e(t('main.counts', ['s' => (int)$r['n_stalls'], 'u' => (int)$r['n_users'], 'o' => (int)$r['n_orders']])) ?></span>
  </div>
  <div class="evc-sec evc-act"><div class="evc-t"><?= e(t('evc.actions')) ?></div><div class="evc-row">
    <form method="post"><?= csrf_field() ?><input type="hidden" name="event" value="<?= (int)$r['id'] ?>"><button class="btn btn-primary" formaction="<?= e(url('main/enter.php')) ?>"><?= e(t('main.open')) ?></button></form>
    <?php if (main_has('ev_manage')): ?>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
      <?php if ($r['is_active']): ?><input type="hidden" name="action" value="deactivate"><button class="btn"><?= e(t('main.deactivate')) ?></button>
      <?php else: ?><input type="hidden" name="action" value="activate"><button class="btn"><?= e(t('main.activate')) ?></button><?php endif; ?></form>
    <form method="post" style="display:flex;gap:6px"><?= csrf_field() ?><input type="hidden" name="action" value="rename"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
      <input name="name" value="<?= e($r['name']) ?>" maxlength="100" required><button class="btn"><?= e(t('main.rename')) ?></button></form>
    <?php if (main_is_owner()): ?><button type="button" class="btn btn-danger evdel-btn" data-id="<?= (int)$r['id'] ?>" data-name="<?= e($r['name']) ?>" data-active="<?= (int)$r['is_active'] ?>">🗑 <?= e(t('evdel.btn')) ?></button><?php endif; ?>
    <?php endif; ?>
  </div></div>
  <?php $__an = (string)($r['admin_name'] ?? '') !== '' ? $r['admin_name'] : (string)$r['sa_name']; $__au = (string)($r['admin_username'] ?? '') !== '' ? $r['admin_username'] : (string)$r['sa_user']; $__ap = (string)($r['admin_password'] ?? ''); ?>
  <?php if ($__au !== ''): ?><div class="ev-sa evc-sec"><div class="evc-t"><?= e(t('evc.login')) ?></div><b><?= e(t('main.sa_label')) ?></b>
    <span class="evc-kv"><small><?= e(t('main.sa_name')) ?></small><b><?= e($__an) ?></b></span>
    <span class="evc-kv"><small><?= e(t('main.sa_user')) ?></small><b class="mono"><?= e($__au) ?></b></span>
    <span class="evc-kv"><small><?= e(t('main.sa_pass')) ?></small><span class="evc-pwv"><?php if ($__ap !== ''): ?><b class="mono evc-pw" data-ev="<?= (int)$r['id'] ?>">••••••••</b> <button type="button" class="btn btn-sm evc-pwbtn" data-ev="<?= (int)$r['id'] ?>">👁 <span><?= e(t('evc.show')) ?></span></button><?php else: ?><i class="muted"><?= e(t('main.sa_pass_none')) ?></i><?php endif; ?></span></span>
    <?php if (main_has('ev_manage')): ?><details class="ev-sa-ch"><summary><?= e(t('main.sa_change')) ?></summary>
      <form method="post" style="display:flex;gap:6px;flex-wrap:wrap;margin-top:6px"><?= csrf_field() ?><input type="hidden" name="action" value="sa_pass"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
        <input name="new_pass" required minlength="6" maxlength="100" autocomplete="off" placeholder="<?= e(t('main.sa_new_pass')) ?>"><button class="btn"><?= e(t('main.sa_change_btn')) ?></button></form>
    </details><?php endif; ?>
  </div><?php endif; ?>
  <?php $__list = $saBy[(int)$r['id']] ?? []; $__secL = ['food' => '🍽 ' . t('msa.food'), 'book' => '📚 ' . t('msa.book'), 'both' => '🍽📚 ' . t('msa.both')]; ?>
  <details class="ev-sa-list evc-sec" open><summary><b>👥 <?= e(t('msa.title')) ?> (<?= count($__list) ?>)</b> <?php foreach ($__list as $x0) { $k0 = in_array($x0['sections'], ['food', 'book'], true) ? $x0['sections'] : 'both'; echo '<span class="badge b-green" style="margin-left:4px">' . e($x0['username']) . ' · ' . e($__secL[$k0]) . '</span>'; } ?></summary>
    <p class="muted small"><?= e(t('msa.hint')) ?></p>
    <?php foreach ($__list as $x): $xs = in_array($x['sections'], ['food', 'book'], true) ? $x['sections'] : 'both'; ?>
    <div class="evc-sarow">
      <span class="evc-who"><b><?= e($x['name']) ?></b> <span class="mono muted"><?= e($x['username']) ?></span> <?= (int)$x['is_active'] ? '' : '<span class="badge b-gray">' . e(t('msa.inactive')) . '</span>' ?></span>
      <?php if (main_has('ev_manage')): ?>
      <form method="post" style="display:flex;gap:6px"><?= csrf_field() ?><input type="hidden" name="action" value="sa_sec"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="uid" value="<?= (int)$x['id'] ?>">
        <select name="sections"><?php foreach ($__secL as $k => $lb): ?><option value="<?= $k ?>" <?= $xs === $k ? 'selected' : '' ?>><?= e($lb) ?></option><?php endforeach; ?></select><button class="btn"><?= e(t('common.save')) ?></button></form>
      <form method="post" style="display:flex;gap:6px"><?= csrf_field() ?><input type="hidden" name="action" value="sa_pw"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="uid" value="<?= (int)$x['id'] ?>">
        <input name="new_pass" required minlength="6" maxlength="100" autocomplete="off" placeholder="<?= e(t('main.sa_new_pass')) ?>"><button class="btn"><?= e(t('main.sa_change_btn')) ?></button></form>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="sa_tog"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="uid" value="<?= (int)$x['id'] ?>"><button class="btn btn-ghost"><?= e(t((int)$x['is_active'] ? 'msa.deactivate' : 'msa.activate')) ?></button></form>
      <?php if (count($__list) > 1): ?><form method="post" onsubmit="return confirm(<?= e(json_encode(t('msa.del_confirm'), JSON_UNESCAPED_UNICODE)) ?>)"><?= csrf_field() ?><input type="hidden" name="action" value="sa_del"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="uid" value="<?= (int)$x['id'] ?>"><button class="btn btn-danger">🗑</button></form><?php endif; ?>
      <?php else: ?><span><?= e($__secL[$xs]) ?></span><?php endif; ?>
    </div>
    <?php endforeach; ?>
    <?php if (main_has('ev_manage')): ?>
    <details class="evc-add"><summary><?= e(t('evc.add_sa')) ?></summary><form method="post" class="form-row" style="margin-top:10px"><?= csrf_field() ?><input type="hidden" name="action" value="sa_add"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
      <label class="field"><span><?= e(t('main.admin_name')) ?></span><input name="admin_name" required maxlength="100"></label>
      <label class="field"><span><?= e(t('login.username')) ?></span><input name="admin_user" required pattern="[A-Za-z0-9_.]{3,30}" autocapitalize="none"></label>
      <label class="field"><span><?= e(t('login.password')) ?></span><input name="admin_pass" required minlength="6" autocomplete="off"></label>
      <label class="field"><span><?= e(t('msa.access')) ?></span><select name="sections"><?php foreach ($__secL as $k => $lb): ?><option value="<?= $k ?>" <?= $k === 'both' ? 'selected' : '' ?>><?= e($lb) ?></option><?php endforeach; ?></select></label>
      <div class="field-actions"><button class="btn btn-primary"><?= e(t('msa.add_btn')) ?></button></div>
    </form></details>
    <?php endif; ?>
  </details>
  <?php $__th = splash_theme((int)$r['id']); ?>
  <div class="evc-sec"><div class="evc-t"><?= e(t('evc.splash')) ?></div><div class="evc-row" style="gap:12px">
    <?php if ($__th): ?>
      <div style="width:150px;height:92px;border-radius:10px;display:flex;align-items:center;justify-content:center;background:linear-gradient(90deg,<?= e($__th['bg1']) ?>,<?= e($__th['bg2']) ?>);border:1px solid rgba(0,0,0,.08)"><img src="<?= e(splash_url((int)$r['id'])) ?>" alt="" style="max-width:92%;max-height:84%;object-fit:contain"></div>
    <?php else: ?><span class="muted"><?= e(t('main.splash_none')) ?></span><?php endif; ?>
    <?php if (main_has('ev_manage')): ?>
    <form method="post" enctype="multipart/form-data" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
      <input type="file" name="splash" accept="image/png"><?= $spField($__th ? $__th['bg1'] : '#e9f6f0', $__th ? $__th['bg2'] : '#c3ead6') ?>
      <button class="btn" name="action" value="splash"><?= e(t('main.splash_upload')) ?></button>
      <?php if ($__th): ?><button class="btn" name="action" value="splash_colors"><?= e(t('main.splash_save_colors')) ?></button><?php endif; ?></form>
    <?php if ($__th): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="splash_del"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn btn-ghost"><?= e(t('main.splash_remove')) ?></button></form><?php endif; ?>
    <?php endif; ?>
  </div></div>
</section>
<?php endforeach; ?>
<?php if (main_is_owner()): ?>
<div class="modal" id="evdel" hidden role="dialog" aria-modal="true" aria-labelledby="evdelT">
  <div class="modal-box">
    <h2 id="evdelT" class="danger-t">🗑 <?= e(t('evdel.btn')) ?>: <span id="evdelName"></span></h2>
    <p class="alert alert-error" id="evdelErr" hidden></p>
    <div id="evdelS1">
      <p><?= e(t('evdel.warn')) ?></p>
      <label class="field"><span><?= e(t('evdel.pw1')) ?></span><input type="password" id="evdelPw1" autocomplete="current-password" spellcheck="false"></label>
      <label class="field"><span><?= e(t('evdel.pw2')) ?></span><input type="password" id="evdelPw2" autocomplete="off" spellcheck="false"></label>
      <p class="muted small" id="evdelMis" hidden><?= e(t('evdel.err_mismatch')) ?></p>
      <div class="modal-actions"><button type="button" class="btn" data-close><?= e(t('common.cancel')) ?></button><button type="button" class="btn btn-primary" id="evdelNext" hidden><?= e(t('evdel.next')) ?></button></div>
    </div>
    <div id="evdelS2" hidden><p class="center"><span class="spinner"></span> <?= e(t('evdel.sending')) ?></p></div>
    <div id="evdelS3" hidden>
      <p><?= e(t('evdel.sent')) ?> <b id="evdelMail"></b></p>
      <label class="field"><span><?= e(t('evdel.code')) ?></span><input id="evdelCode" maxlength="8" autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false" class="mono" style="letter-spacing:.2em;font-size:1.2rem"></label>
      <p class="muted small" id="evdelOk" hidden>✔ <?= e(t('evdel.code_ok')) ?></p>
      <div class="modal-actions"><button type="button" class="btn" data-close><?= e(t('common.cancel')) ?></button><button type="button" class="btn btn-ghost" id="evdelResend"><?= e(t('evdel.resend')) ?></button><button type="button" class="btn btn-danger" id="evdelGo" hidden>🗑 <?= e(t('evdel.confirm')) ?></button></div>
    </div>
  </div>
</div>
<script>
(function () {
  var URL_ = <?= json_encode(url('main/event_delete.php')) ?>, CSRF = <?= json_encode(csrf_token()) ?>, id = 0;
  var $ = function (i) { return document.getElementById(i); };
  function post(data) { var b = new URLSearchParams(Object.assign({ csrf: CSRF, event: id }, data)); return fetch(URL_, { method: 'POST', credentials: 'same-origin', body: b }).then(function (r) { return r.json(); }); }
  function err(m) { $('evdelErr').textContent = m || ''; $('evdelErr').hidden = !m; }
  function show(n) { ['evdelS1', 'evdelS2', 'evdelS3'].forEach(function (s) { $(s).hidden = s !== 'evdelS' + n; }); }
  function close() { $('evdel').hidden = true; $('evdelPw1').value = $('evdelPw2').value = $('evdelCode').value = ''; id = 0; }
  function chk() { var a = $('evdelPw1').value, b = $('evdelPw2').value; $('evdelNext').hidden = !(a !== '' && a === b); $('evdelMis').hidden = !(b !== '' && a !== b); }
  document.querySelectorAll('.evdel-btn').forEach(function (btn) { btn.addEventListener('click', function () {
    id = btn.dataset.id; err(''); $('evdelName').textContent = btn.dataset.name;
    post({ action: 'start' }).then(function (r) { if (!r.ok) { alert(r.error); return; } show(1); chk(); $('evdel').hidden = false; $('evdelPw1').focus(); }); }); });
  document.querySelectorAll('#evdel [data-close]').forEach(function (b) { b.addEventListener('click', close); });
  $('evdelPw1').addEventListener('input', chk); $('evdelPw2').addEventListener('input', chk);
  $('evdelNext').addEventListener('click', function () {
    err(''); show(2);
    post({ action: 'next', pw1: $('evdelPw1').value, pw2: $('evdelPw2').value }).then(function (r) {
      if (!r.ok) { err(r.error); show(1); return; }
      $('evdelMail').textContent = r.email; $('evdelPw1').value = $('evdelPw2').value = ''; show(3); $('evdelCode').focus();
    }).catch(function () { err(<?= json_encode(t('api.server')) ?>); show(1); });
  });
  $('evdelCode').addEventListener('input', function () {
    $('evdelGo').hidden = true; $('evdelOk').hidden = true; err('');
    if (this.value.length !== 8) return;
    post({ action: 'verify', code: this.value }).then(function (r) { if (r.ok) { $('evdelGo').hidden = false; $('evdelOk').hidden = false; } else { err(r.error); } });
  });
  $('evdelResend').addEventListener('click', function () { err(''); post({ action: 'resend' }).then(function (r) { if (!r.ok) err(r.error); else { $('evdelCode').value = ''; $('evdelGo').hidden = true; $('evdelOk').hidden = true; } }); });
  $('evdelGo').addEventListener('click', function () { $('evdelGo').disabled = true; post({ action: 'delete' }).then(function (r) { if (r.ok) location.href = r.redirect; else { err(r.error); $('evdelGo').disabled = false; } }); });
})();
</script>
<?php endif; ?>
<script>
(function(){
  function lin(c){c/=255;return c<=0.03928?c/12.92:Math.pow((c+0.055)/1.055,2.4)}
  function lum(h){var n=parseInt(h.slice(1),16);return 0.2126*lin(n>>16&255)+0.7152*lin(n>>8&255)+0.0722*lin(n&255)}
  function con(a,b){var x=lum(a),y=lum(b);if(x<y){var t=x;x=y;y=t}return (x+0.05)/(y+0.05)}
  var MIN=<?= json_encode(SPLASH_LOGO_MIN) ?>;
  document.querySelectorAll('.sp-col').forEach(function(box){
    var l=box.querySelector('[name=splash_left]'),r=box.querySelector('[name=splash_right]'),t=box.querySelector('[name=colors_touched]'),pv=box.querySelector('.sp-prev'),w=box.querySelector('.sp-warn'),logo=box.getAttribute('data-logo');
    function upd(){pv.style.background='linear-gradient(90deg,'+l.value+','+r.value+')';w.hidden=!(con(l.value,logo)<MIN||con(r.value,logo)<MIN)}
    [l,r].forEach(function(i){i.addEventListener('input',function(){t.value='1';upd()})});
    upd();
  });
})();
</script>
<div class="modal" id="pwrev" hidden role="dialog" aria-modal="true"><div class="modal-box" style="max-width:380px">
  <h2 style="margin-top:0">🔒 <?= e(t('evc.pw_title')) ?></h2><p class="muted"><?= e(t('evc.pw_ask')) ?></p>
  <p class="alert alert-error" id="pwrevErr" hidden></p>
  <input type="password" id="pwrevIn" autocomplete="current-password" spellcheck="false" style="width:100%">
  <div class="modal-actions"><button type="button" class="btn" id="pwrevNo"><?= e(t('common.cancel')) ?></button><button type="button" class="btn btn-primary" id="pwrevOk">OK</button></div></div></div>
<script>
(function(){var M=document.getElementById('pwrev');if(!M)return;var cur=null,T=null,URL_=<?= json_encode(url('main/reveal.php')) ?>,CSRF=<?= json_encode(csrf_token()) ?>;
  var $=function(i){return document.getElementById(i)},SH=<?= json_encode(t('evc.show')) ?>,HI=<?= json_encode(t('evc.hide')) ?>;
  function mask(b){var w=document.querySelector('.evc-pw[data-ev="'+b.dataset.ev+'"]');w.textContent='••••••••';b.querySelector('span').textContent=SH;b.dataset.on=''}
  function go(){var f=new URLSearchParams({csrf:CSRF,event:cur.dataset.ev,pw:$('pwrevIn').value});$('pwrevErr').hidden=true;
    fetch(URL_,{method:'POST',credentials:'same-origin',body:f}).then(function(r){return r.json()}).then(function(r){
      if(!r.ok){$('pwrevErr').textContent=r.error||'';$('pwrevErr').hidden=false;return}
      var b=cur,w=document.querySelector('.evc-pw[data-ev="'+b.dataset.ev+'"]');w.textContent=r.pw;b.querySelector('span').textContent=HI;b.dataset.on='1';M.hidden=true;$('pwrevIn').value='';
      clearTimeout(T);T=setTimeout(function(){mask(b)},30000)});}
  document.querySelectorAll('.evc-pwbtn').forEach(function(b){b.addEventListener('click',function(){if(b.dataset.on){mask(b);return}cur=b;$('pwrevErr').hidden=true;$('pwrevIn').value='';M.hidden=false;$('pwrevIn').focus()})});
  $('pwrevNo').addEventListener('click',function(){M.hidden=true});$('pwrevOk').addEventListener('click',go);
  $('pwrevIn').addEventListener('keydown',function(e){if(e.key==='Enter'){e.preventDefault();go()}});})();
</script>
<?php render_footer(); ?>
