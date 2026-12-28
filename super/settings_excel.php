<?php
// Super admin Settings > Excel operations: all items in a table that looks and works like Excel (assets/grid.js). GET ?data=1 = the sheets as JSON, POST (JSON) = save.
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/settings_ui.php';
require_once __DIR__ . '/../includes/item_grid.php';
require_login(['super_admin']);
$pdo = db(); $events = xg_events();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify(); $in = json_input(); $rid = preg_replace('/[^a-z0-9]/', '', (string)($in['rid'] ?? '')); $sheets = (array)($in['sheets'] ?? []);
    if ($rid !== '' && isset($_SESSION['xg_done'][$rid])) json_out($_SESSION['xg_done'][$rid]);   // the answer got lost on the way: it was saved already
    $pdo->beginTransaction();
    try {
        $plan = $err = $moved = []; $a = $c = 0;
        foreach ($sheets as $eid => $s) { $eid = (int)$eid; if (!isset($events[$eid]) || !is_array($s)) { $pdo->rollBack(); json_out(['ok' => false, 'error' => t('err.access_denied')], 403); } $P = xg_in($eid, fn() => xg_plan($s)); $plan[$eid] = $P; if ($P['err']) $err[$eid] = $P['err']; if ($P['moved']) $moved[$eid] = $P['moved']; $a += count($P['new']); $c += count($P['change']); }
        if ($err || $moved) { $pdo->rollBack(); json_out(['ok' => false, 'err' => (object)$err, 'moved' => (object)$moved]); }
        xg_save($pdo, $plan); $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('[OMS item grid] ' . $e->getMessage()); json_out(['ok' => false, 'error' => t('api.server')], 500); }
    $out = ['ok' => true, 'a' => $a, 'c' => $c, 'msg' => t('xg.saved', ['a' => $a, 'c' => $c])];
    if ($rid !== '') $_SESSION['xg_done'] = array_slice(($_SESSION['xg_done'] ?? []) + [$rid => $out], -10, null, true);
    json_out($out);
}
if (isset($_GET['data'])) {
    session_release_read(); header('Cache-Control: no-store'); $out = [];
    foreach ($events as $eid => $title) { $s = xg_sheet($eid, $title); $out[] = $s['sig'] === (string)($_GET['s' . $eid] ?? '') ? ['eid' => $eid, 'same' => 1] : $s; }
    json_out(['ok' => true, 'sheets' => $out]);
}
$data = ['sheets' => [], 'open' => ev(), 'url' => url('super/settings_excel.php'), 'csrf' => csrf_token(), 'L' => []]; foreach ($events as $eid => $title) $data['sheets'][] = xg_sheet($eid, $title);
foreach (['ready', 'edit', 'changed', 'saving', 'sum', 'avg', 'count', 'net', 'login', 'err_n', 'e_num', 'e_yn', 'e_cat', 'e_cat_fix', 'moved', 'moved_n', 'fresh', 'clip', 'extend', 'end', 'ants', 'filter', 'e_formula', 'e_multi_copy', 'e_ref', 'cut', 'copy', 'paste', 'paste_v', 'ins', 'del', 'no_del', 'clear', 'clear_f', 'az', 'za', 'f_this', 'f_off', 'f_all', 'f_blank', 'f_none', 'f_done', 'find', 'hide_r', 'show_r', 'hide_c', 'show_c'] as $k) $data['L'][$k] = t('xg.' . $k);
$data['L']['yes'] = t('common.yes'); $data['L']['no'] = t('common.no');
render_header(t('set.excel'), 'settings');
$btn = fn(string $id, string $ic, string $k, string $tip = '') => '<button type="button" class="xg-b" id="' . $id . '" title="' . e(t('xg.' . $k) . ($tip ? ' (' . $tip . ')' : '')) . '"><span aria-hidden="true">' . $ic . '</span>' . e(t('xg.' . $k)) . '</button>'; ?>
<?php if (!$events): ?><p class="alert alert-error"><?= e(t('err.access_denied')) ?></p><?php render_footer(); return; endif; ?>
<p class="xg-back"><a class="btn btn-ghost" href="<?= e(url('super/settings.php')) ?>">← <?= e(t('common.back')) ?></a></p>
<section class="xg" id="xg">
  <div class="xg-title"><b class="xg-logo" aria-hidden="true">X</b><h1><?= e(t('set.excel')) ?></h1><input type="search" id="xgQ" placeholder="<?= e(t('items.search_ph')) ?>" aria-label="<?= e(t('items.search_ph')) ?>" autocomplete="off"><span id="xgN" aria-live="polite"></span><label><?= e(t('cat.category')) ?> <select id="xgK"></select></label></div>
  <div class="xg-rib"><button type="button" class="xg-b xg-save" id="xgSave" title="Ctrl+S" disabled><span aria-hidden="true">💾</span><?= e(t('common.save')) ?></button>
    <i></i><?= $btn('xgU', '↶', 'undo', 'Ctrl+Z') . $btn('xgY', '↷', 'redo', 'Ctrl+Y') ?>
    <i></i><?= $btn('xgV', '📋', 'paste', 'Ctrl+V') . $btn('xgCut', '✂', 'cut', 'Ctrl+X') . $btn('xgC', '⧉', 'copy', 'Ctrl+C') ?>
    <i></i><?php foreach (['xgBo' => ['b', 'bold', 'Ctrl+B'], 'xgIt' => ['i', 'italic', 'Ctrl+I'], 'xgUn' => ['u', 'under', 'Ctrl+U']] as $id => [$tag, $k, $key]): ?><button type="button" class="xg-b xg-sm" id="<?= $id ?>" title="<?= e(t('xg.' . $k)) ?> (<?= $key ?>)" aria-label="<?= e(t('xg.' . $k)) ?>"><<?= $tag ?>><?= strtoupper($tag) ?></<?= $tag ?>></button><?php endforeach; ?>
    <label class="xg-b xg-col"><input type="color" id="xgCb" value="#ffff00"><?= e(t('xg.col_b')) ?></label><label class="xg-b xg-col"><input type="color" id="xgCt" value="#c00000"><?= e(t('xg.col_t')) ?></label>
    <i></i><?= $btn('xgSu', 'Σ', 'sum', 'Alt+=') . $btn('xgF', '⬇', 'fill', 'Ctrl+D') . $btn('xgD', '⌫', 'clear', 'Delete') ?>
    <i></i><?= $btn('xgAz', 'A↓', 'az') . $btn('xgZa', 'Z↓', 'za') . $btn('xgFil', '▽', 'filter', 'Ctrl+Shift+L') . $btn('xgFi', '⌕', 'find', 'Ctrl+F / Ctrl+H') ?>
    <i></i><?= $btn('xgA', '＋', 'add') . $btn('xgR', '⟳', 'refresh') . $btn('xgX', '⛶', 'full', 'F11') ?></div>
  <div class="xg-fx"><input id="xgAt" value="A2" autocomplete="off" aria-label="<?= e(t('xg.cell')) ?>"><em aria-hidden="true">fx</em><input id="xgFx" autocomplete="off" spellcheck="false" aria-label="<?= e(t('xg.cell')) ?>"></div>
  <div class="xg-find" id="xgFd" hidden><input id="xgFq" placeholder="<?= e(t('xg.find')) ?>" aria-label="<?= e(t('xg.find')) ?>" autocomplete="off"><button type="button" id="xgFp" aria-label="<?= e(t('xg.f_prev')) ?>" title="Shift+Enter">↑</button><button type="button" id="xgFn" aria-label="<?= e(t('xg.f_next')) ?>" title="Enter">↓</button>
    <span class="xg-rep"><input id="xgFr" placeholder="<?= e(t('xg.f_with')) ?>" aria-label="<?= e(t('xg.f_with')) ?>" autocomplete="off"><button type="button" id="xgF1"><?= e(t('xg.f_rep')) ?></button><button type="button" id="xgFa"><?= e(t('xg.f_repall')) ?></button></span>
    <label><input type="checkbox" id="xgFw"> <?= e(t('xg.f_whole')) ?></label><label><input type="checkbox" id="xgFm"> <?= e(t('xg.f_case')) ?></label><span id="xgFs" aria-live="polite"></span><button type="button" id="xgFx1" aria-label="<?= e(t('common.close')) ?>">✕</button></div>
  <div class="xg-err" id="xgE" hidden role="alert"></div>
  <div class="xg-wrap" id="xgW"><table id="xgT" class="xg-t"></table><div class="xg-ant" id="xgB" hidden></div><input id="xgI" class="xg-in" autocomplete="off" autocapitalize="off" spellcheck="false" aria-label="<?= e(t('xg.cell')) ?>"><button type="button" class="xg-dd" id="xgL" tabindex="-1" hidden aria-label="<?= e(t('xg.list')) ?>">▾</button><ul class="xg-pop" id="xgP" hidden></ul></div>
  <div class="xg-foot"><div class="xg-tabs" id="xgS" role="tablist"></div><div class="xg-stat"><span id="xgM"></span><span id="xgZ"></span></div></div>
  <div class="xg-menu" id="xgMn" hidden></div>
</section>
<details class="card xg-help" id="xgHelp"><summary><b><?= e(t('xg.help')) ?></b></summary><ul><?php for ($i = 1; $i <= 8; $i++): ?><li><?= e(t('xg.h' . $i)) ?></li><?php endfor; ?></ul>
  <h3><?= e(t('xg.keys')) ?></h3><dl class="xg-keys"><?php foreach (['Ctrl+C  Ctrl+X  Ctrl+V', 'Ctrl+Shift+V', 'Ctrl+Z  Ctrl+Y', 'F4', 'F2', 'Esc', 'Delete  Backspace', 'Enter  Tab  Shift', 'Ctrl+Enter', 'Ctrl+D  Ctrl+R', 'Ctrl+\'', 'Ctrl+←↑→↓', 'Shift+←↑→↓', 'Ctrl+Home  Ctrl+End', 'Ctrl+A', 'Ctrl+Space  Shift+Space', 'Ctrl+Click', 'F8', 'Ctrl+F  Ctrl+H', 'Ctrl+G  F5', 'Ctrl+Shift+L', 'Alt+=', 'Alt+↓', 'Ctrl++  Ctrl+−', 'Ctrl+9  Ctrl+0', 'Ctrl+B  Ctrl+I  Ctrl+U  Ctrl+5', 'Ctrl+;', 'Ctrl+`', 'Ctrl+S  F12', 'F11', 'Ctrl+PageUp  Ctrl+PageDown'] as $i => $k): ?><div><dt><kbd><?= e($k) ?></kbd></dt><dd><?= e(t('xg.k' . ($i + 1))) ?></dd></div><?php endforeach; ?></dl></details>
<script>window.XG=<?= json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<?php render_footer(['gridcalc.js', 'grid.js']); ?>
