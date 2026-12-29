<?php
function globe_svg(int $size = 20): string {
    return '<svg viewBox="0 0 24 24" width="' . $size . '" height="' . $size . '" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.8 3 2.8 15 0 18M12 3c-2.8 3-2.8 15 0 18"/></svg>';
}

/** Export buttons (Excel / PDF / print) of a page: always in the top right corner of the page, next to the title. $btns = [[label, url, newTab?], ...] */
/** <title> of a print page = the file name the browser gives to "Save as PDF". Every report has its own name (report, full / half, date or dates, stall, category ...) and the time at the end,
 *  taken again at each print, so saving a report again never makes a "(1)" copy. */
function pdf_title(string $base): string {
    $b = preg_replace('/(\d{4})-(\d{2})-(\d{2})/', '$3-$2-$1', $base);   // 2026-12-28 -> 28-12-2026
    $b = trim(preg_replace(['/[^\p{L}\p{M}\p{N}_.-]+/u', '/-{2,}/', '/[-_]*_[-_]*/'], ['-', '-', '_'], $b), '-_.'); $b = mb_substr($b, 0, 140);
    return '<title>' . e($b . '_' . date('H-i-s', now_ts())) . '</title><script>(function(){var b=' . json_encode($b, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . ';function p(n){return(n<10?"0":"")+n;}'
        . 'window.addEventListener("beforeprint",function(){var d=new Date();document.title=b+"_"+p(d.getHours())+"-"+p(d.getMinutes())+"-"+p(d.getSeconds());});})();</script>';
}
function export_bar(array $btns): string {
    if (!$btns) return '';
    $h = '<div class="export-btns page-tools">';
    foreach ($btns as $b) $h .= '<a class="btn btn-outline btn-sm" href="' . e($b[1]) . '"' . (!empty($b[2]) ? ' target="_blank" rel="noopener"' : '') . '>⬇ ' . e($b[0]) . '</a>';
    return $h . '</div>';
}

/** Menu link "Refund requests" with the number of waiting requests */
function rfq_nav(array $u): array {
    require_once __DIR__ . '/refund_req.php'; $n = rfq_pending_count($u);
    return ['rfreq', 'stall/refund_requests.php', t('rq.menu') . ($n > 0 ? ' (' . $n . ')' : '')];
}
/** Menu links of a role: [active key, path, label] */
function nav_icon(string $key): string {
    static $m = [
        'dash' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        'stalls' => '<path d="M4 10v10h16V10"/><path d="M3 10l2-6h14l2 6z"/><path d="M10 20v-5h4v5"/>',
        'box' => '<path d="M21 8l-9-5-9 5v8l9 5 9-5z"/><path d="M3 8l9 5 9-5M12 13v8"/>',
        'users' => '<circle cx="9" cy="8" r="4"/><path d="M2 21c0-4 3-6 7-6s7 2 7 6"/><path d="M17 4a4 4 0 0 1 0 8M22 21c0-3-2-5-4-5.6"/>',
        'cal' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
        'cash' => '<rect x="3" y="6" width="18" height="14" rx="2"/><path d="M16 14h2M3 10h18"/>',
        'book' => '<path d="M4 5a2 2 0 0 1 2-2h13v16H6a2 2 0 0 0-2 2z"/><path d="M4 21a2 2 0 0 1 2-2h13"/>',
        'reports' => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
        'settings' => '<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/>',
        'chat' => '<path d="M21 12a8 8 0 0 1-11.6 7.1L3 21l1.9-5.4A8 8 0 1 1 21 12z"/>',
        'dot' => '<circle cx="12" cy="12" r="4"/>',
    ];
    static $k = ['dash' => 'dash', 'stalls' => 'stalls', 'items' => 'box', 'stockitems' => 'box', 'users' => 'users', 'stock' => 'box', 'stockret' => 'box', 'smenu' => 'cal', 'menus' => 'cal', 'cash' => 'cash', 'usercash' => 'cash', 'tally' => 'cash', 'bhet' => 'book', 'gposrec' => 'cash', 'guserec' => 'box', 'gpos' => 'cash', 'guse' => 'box', 'gsr' => 'reports', 'mgr' => 'reports', 'rmu' => 'box', 'rmurec' => 'box', 'rmd' => 'box', 'recipe' => 'book', 'mfgo' => 'box', 'mfgq' => 'box', 'mfgs' => 'box', 'mfgi' => 'box', 'mfpk' => 'box', 'mfpd' => 'box', 'mfgd' => 'box', 'mgd' => 'box', 'rms' => 'box', 'rma' => 'cal', 'msr' => 'reports', 'dcr' => 'cash', 'orders' => 'reports', 'cashrep' => 'reports', 'fundrep' => 'reports', 'predrep' => 'reports', 'plrep' => 'reports', 'gdrrep' => 'reports', 'reports' => 'reports', 'settings' => 'settings', 'chat' => 'chat'];
    $d = $m[$k[$key] ?? 'dot'];
    return '<svg class="nav-ic" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
}

function nav_for(array $u): array {
    require_once __DIR__ . '/pl_report.php';
    if (in_array($u['role'], ['stock', 'maker', 'mgodown', 'packer', 'super_admin'], true)) require_once __DIR__ . '/mfg.php';
    switch ($u['role']) {
        case 'main': $n = [['events', 'main/index.php', t('main.events')]]; if (main_is_owner() && main_staff_ready()) $n[] = ['mainstaff', 'main/users.php', t('mp.menu')]; $n[] = ['mainmail', 'main/mail.php', t('mail.menu')]; $n[] = ['mainpw', 'main/password.php', t('main.password')]; return $n;
        case 'super_admin': return array_values(array_filter([['dash', 'super/index.php', t('nav.dashboard')], bom_ready() ? ['recipe', 'super/recipe.php', t('nav.recipe')] : null, ['stalls', 'super/stalls.php', t('nav.stalls')], ['items', 'stall/items.php', t('nav.items')], ['stockitems', 'super/stock_items.php', t('nav.stock_items')], dcr_ready() ? ['dcr', 'super/direct_approvals.php', t('dcr.menu') . (($dc = dcr_pending_count()) > 0 ? ' (' . $dc . ')' : '')] : null, dmg_ready() ? ['dmg', 'super/damage.php', t('dmg.menu') . (($dn = dmg_pending_count()) > 0 ? ' (' . $dn . ')' : '')] : null, bhet_ready() ? ['bhet', 'super/bhet.php', t('bhet.admin_menu')] : null, ['gposrec', 'super/pos_records.php', t('gs.pos')], ['guserec', 'super/use_records.php', t('gs.use')], mfg_stock_ready() ? ['rmurec', 'super/material_records.php', t('raw.use')] : null, ['users', 'super/users.php', t('nav.users')],
                                    ['orders', 'stall/orders.php', t('nav.stall_report')], cash_role_on() ? ['cashrep', 'cash/report.php', t('nav.cash_report')] : null, ['tally', 'super/tally.php', t('nav.tally')], ['fundrep', 'super/fund_report.php', t('nav.fund_report')], pred_ready() ? ['predrep', 'super/prediction_report.php', t('prd.menu')] : null, pl_ready() ? ['plrep', 'super/pl_report.php', t('pl.menu')] : null, gdr_ready() ? ['gdrrep', 'super/gdr_report.php', t('gdr.menu')] : null, mfg_stock_ready() ? ['stockan', 'super/stock_analysis.php', t('msr.menu_sa')] : null, ['chat', 'super/chat.php', '💬 ' . t('tc.menu')], ['settings', 'super/settings.php', t('nav.settings')]], fn($n) => $n !== null && page_can(in_array($n[0], ['gposrec', 'guserec', 'rmurec'], true) ? 'bhet' : $n[0])));
        case 'stall_admin':
            $st = db()->prepare('SELECT type FROM stalls WHERE id = ?'); $st->execute([(int)$u['stall_id']]);
            $nav = [['stock', 'stall/stock.php', t('nav.stock_order')], ['stockret', 'stall/stock_return.php', t('nav.stock_return')]];
            require_once __DIR__ . '/fund.php'; if (fund_ready()) $nav[] = ['funds', 'stall/funds.php', t('nav.take_funds')];
            require_once __DIR__ . '/cash.php'; require_once __DIR__ . '/direct.php';
            if ($st->fetchColumn() === 'food') {
                if (direct_only((int)$u['stall_id'])) $nav[] = ['usercash', 'stall/user_cash.php', t('nav.user_cash')];   // every category OFF: only Stock Order + User Cash (= direct collection)
                else { array_splice($nav, 2, 0, [['smenu', 'stall/menu.php', t('nav.stall_menu')]]); require_once __DIR__ . '/self_order.php'; if (so_ok((int)$u['stall_id'])) array_splice($nav, 3, 0, [['selforder', 'stall/self_order.php', t('nav.self_order')]]); if (bhet_ready()) $nav[] = ['bhet', 'stall/bhet.php', t('bhet.menu')]; $nav[] = ['usercash', 'stall/user_cash.php', t('nav.user_cash')]; $nav[] = ['users', 'stall/users.php', t('nav.users')]; $nav[] = ['orders', 'stall/orders.php', t('nav.orders_report')]; $nav[] = rfq_nav($u); require_once __DIR__ . '/suspect_refund.php'; if (spr_ok((int)$u['stall_id'])) $nav[] = ['susref', 'stall/suspected_refund.php', '⚠️ ' . t('nav.susp_refund')]; }
            }
            require_once __DIR__ . '/chat.php'; if (chat_ready() || kt_on((int)$u['stall_id']) || dn_bills_open((int)$u['stall_id'])) $nav[] = ['ssettings', 'stall/settings.php', t('nav.settings')];
            return $nav;
        case 'user':
            require_once __DIR__ . '/refund.php';
            $nav = [['order', 'user/index.php', t('nav.place_order')], ['my', 'user/orders.php', t('nav.my_orders')]];
            $du = dn_unpaid((int)$u['stall_id']); $da = dn_active((int)$u['stall_id']); $db = ['bills', 'user/bills.php', '🧾 ' . t('dn.bills') . ($du ? ' (' . $du . ')' : '')];   // a stall with an Order person: the completed tables; no menu for a normal cashier
            if ($da && !user_is_barcode((int)$u['id'], (int)$u['stall_id'])) $nav[0] = $db; elseif ($da || $du) array_splice($nav, 1, 0, [$db]);
            if (user_refund_ok((int)$u['id'])) $nav[] = ['refund', 'user/refund.php', t('nav.refund')];   // an online-only order taker has no refund page
            if (suspect_on() && !user_is_barcode((int)$u['id'], (int)$u['stall_id'])) { $sn = suspect_count(db(), $u); $nav[] = ['suspect', 'user/suspected.php', '⚠️ ' . t('nav.suspect') . ($sn ? ' (' . $sn . ')' : '')]; }   // Suspected coupons
            return $nav;
        case 'waiter': return [['wtables', 'waiter/index.php', t('dn.tables')], ['wcreate', 'waiter/tables.php', t('dn.create')]];
        case 'kitchen': return [['kitchen', 'kitchen/index.php', t('kt.title')]];
        case 'seller': return [['deliver', 'sales/index.php', t('nav.deliveries')]];
        case 'tech': return [['chat', 'tech/index.php', '💬 ' . t('tc.menu')]];
        case 'auditor': return [['audit', 'auditor/index.php', t('au.menu')], ['auditrep', 'auditor/report.php', t('au.report')]];
        case 'cash':  return [['cash', 'cash/index.php', t('nav.cash_collection')], ['cashrep', 'cash/report.php', t('nav.cash_report')]];
        case 'fund': return [['fundi', 'fund/index.php', t('nav.fund_issue')], ['fundc', 'fund/claim.php', t('nav.fund_claim')]];
        case 'stock': return [['stockq', 'stock/index.php', t('nav.stock_orders')], ['stockret', 'stock/returns.php', t('nav.stock_return')], ['stockfa', 'stock/assign.php', t('nav.first_assign')], ['stockwh', 'stock/items.php', t('nav.stock_items_wh')], ['gpos', 'stock/pos.php', t('gs.pos')], ['guse', 'stock/use.php', t('gs.use')]] + [7 => ['gsr', 'stock/report.php', t('gsr.menu')]] + (gbhet_ready() ? [8 => ['gbhet', 'stock/bhet.php', t('gbhet.menu')]] : []) + (mfg_on() ? [5 => ['mfgo', 'stock/mfg.php', t('mfg.menu')]] + (mfg_pack_item_ready() ? [6 => ['mfgd', 'stock/direct.php', t('dpk.title')]] : []) : []);
        case 'packer': $n = mfg_pack_ready() ? mfg_pack_count() : 0; return [['mfpk', 'packing/index.php', t('pack.title') . ($n ? ' (' . $n . ')' : '')]] + (mfg_pack_item_ready() ? [1 => ['mfpd', 'packing/direct.php', t('dpk.title') . (($dn = mfg_pack_count(true)) ? ' (' . $dn . ')' : '')]] : []);
        case 'maker': $n = mfg_ready() ? mfg_count('maker') : 0; return [['mfgq', 'maker/index.php', t('mfg.orders') . ($n ? ' (' . $n . ')' : '')], ['mfgs', 'maker/separate.php', t('mfg.separate')]] + (mfg_part_ready() ? [2 => ['mfgi', 'maker/internal.php', t('mfg.int')]] : []);
        case 'mgodown': $n = mfg_ready() ? mfg_count('mgodown', (int)$u['id']) : 0; return [['mgd', 'mgodown/index.php', t('mfg.combined') . ($n ? ' (' . $n . ')' : '')]] + (mfg_stock_ready() ? [1 => ['rms', 'mgodown/stock.php', t('rms.menu')], 2 => ['rma', 'mgodown/arrival.php', t('rms.arrival') . (($lw = mfg_low_count()) ? ' (' . $lw . ')' : '')], 3 => ['msr', 'mgodown/report.php', t('msr.menu')], 5 => ['rmu', 'mgodown/use.php', t('raw.use')], 6 => ['rmd', 'mgodown/damage.php', t('raw.damage')], 4 => ['mgr', 'mgodown/reports.php', t('gsr.menu')]] : []);
    }
    return [];
}

/** Stall bar for stall pages: a stall chooser for the super admin, the stall name for a stall admin */
function render_stall_bar(array $me, array $stall, string $page, bool $withAll = false, bool $allSelected = false): void {
    if ($me['role'] === 'super_admin') {
        $all = db()->query('SELECT id, name, type FROM stalls WHERE event_id = ' . ev() . ' ORDER BY type, name')->fetchAll();
        echo '<form method="get" class="stall-bar"><label>' . e(t('common.stall')) . ': <select name="stall" onchange="this.form.submit()">';
        if ($withAll) echo '<option value="all"' . ($allSelected ? ' selected' : '') . '>' . e(t('mx.all_stalls')) . '</option>';
        foreach ($all as $a) echo '<option value="' . (int)$a['id'] . '"' . (!$allSelected && (int)$a['id'] === (int)$stall['id'] ? ' selected' : '') . '>' . e($a['name']) . ' (' . e(stall_type_t($a['type'])) . ')</option>';
        echo '</select></label></form>';
    } else {
        echo '<div class="stall-bar"><span class="badge b-blue">' . e($stall['name']) . '</span></div>';
    }
}

function render_header(string $title, string $active = ''): void {
    $u = current_user();
    if (!$u && is_main_admin()) $u = ['id' => 0, 'role' => 'main', 'name' => $_SESSION['main']['name'] ?? 'Main Admin', 'username' => $_SESSION['main']['username'] ?? ''];   // main admin outside an event
    $nav = $u ? nav_for($u) : [];
    csrf_token(); gz_start();
    ?><!DOCTYPE html>
<html lang="<?= e(current_lang()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="icon" type="image/png" href="<?= e(url('assets/favicon.png')) ?>">
<link rel="preconnect" href="https://cdnjs.cloudflare.com">
<meta name="csrf" content="<?= e(csrf_token()) ?>">
<title><?= e($title) ?> · <?= e(t('app.name')) ?></title>
<link rel="stylesheet" href="<?= e(url('assets/style.css')) ?>?v=<?= (int)@filemtime(__DIR__ . '/../assets/style.css') ?>">
<?php $__ab = ctry_theme($u); if ($__ab): ?><link rel="stylesheet" href="<?= e(url('assets/abroad.css')) ?>?v=<?= (int)@filemtime(__DIR__ . '/../assets/abroad.css') ?>">
<?php endif; ?></head>
<body class="<?= ($u && section_ready() && is_book()) ? 'sec-book' : '' ?><?= $__ab ? ' abroad role-' . e($u['role']) : '' ?>">
<?php if ($u): ?>
<header class="topbar">
  <?php if ($u && section_ready() && ((($u['role'] === 'super_admin') && sa_sections() === 'both') || (in_array($u['role'], ['cash', 'fund', 'stock'], true) && sa_sections() === 'both' && book_twin_of(ev_base()) > 0))): $__bk = is_book(); $__sw = ['super_admin' => 'super/section.php', 'cash' => 'cash/section.php', 'fund' => 'fund/section.php', 'stock' => 'stock/section.php'][$u['role']]; ?>
  <div class="sec-bar"><span class="sec-label"><?= e(t('sec.section')) ?>:</span>
    <a href="<?= e(url($__sw . '?to=food')) ?>" class="<?= $__bk ? '' : 'on' ?>"><span class="sec-emo">🍽 </span><svg class="sec-ic" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 3v8a3 3 0 0 0 6 0V3M7 3v18M17 3c-2 2-3 5-3 8h3v10"/></svg><?= e(t('sec.food')) ?></a>
    <a href="<?= e(url($__sw . '?to=book')) ?>" class="<?= $__bk ? 'on' : '' ?>"><span class="sec-emo">📚 </span><svg class="sec-ic" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 5a2 2 0 0 1 2-2h13v16H6a2 2 0 0 0-2 2z"/><path d="M4 21a2 2 0 0 1 2-2h13"/></svg><?= e(t('sec.book')) ?></a>
  </div>
  <?php endif; ?>
  <div class="topbar-in">
    <a class="brand" href="<?= e(url(home_for($u['role']))) ?>"><?php $__bkh = ($u && section_ready() && is_book()); ?><span class="brand-mark"><img src="<?= e(url($__bkh ? 'assets/brand-smvs.png' : 'assets/brand.png')) ?>" alt=""></span><span class="brand-txt"><span class="brand-name"><?= e($__bkh ? t('sec.book') : t('app.brand')) ?></span><?php if ($u['role'] !== 'main' && ev_name() !== ''): ?><span class="ev-name" title="<?= e(ev_name()) ?>"><?= e(ev_name()) ?></span><?php endif; ?></span></a>
    <nav class="nav">
      <?php
      $__rk = $u['role'] === 'super_admin' ? ['orders', 'cashrep', 'tally', 'fundrep', 'predrep', 'plrep', 'gdrrep', 'stockan'] : [];   // reports: ONE "Reports" menu on a PC (hover = list); a phone shows them as before
      $__rc = $u['role'] === 'super_admin' ? ['bhet', 'gposrec', 'guserec', 'rmurec'] : [];   // the same for "Records": Bhet, POS, Use for godown
      $__ca = in_array($active, $__rc, true); $__cn = count(array_filter($nav, fn($n) => in_array($n[0], $__rc, true))); $__ci = 0;
      $__rd = false; $__ra = false; foreach ($nav as $__n) if (in_array($__n[0], $__rk, true)) { $__ra = $__ra || $active === $__n[0]; }
      foreach ($nav as [$key, $path, $label]):
        $__isr = in_array($key, $__rk, true); $__isc = in_array($key, $__rc, true); if ($__isc) $__ci++;
        if ($__isc && $__ci === 1): ?>
        <div class="nav-grp<?= $__ca ? ' has-active' : '' ?>"><a href="#" class="nav-grp-t<?= $__ca ? ' active' : '' ?>" onclick="return false" aria-haspopup="true"><?= nav_icon('bhet') ?><?= e(t('gs.records')) ?> <span class="nav-caret">▾</span></a><div class="nav-grp-pop">
        <?php endif;
        if ($__isr && !$__rd): $__rd = true; ?>
        <div class="nav-grp<?= $__ra ? ' has-active' : '' ?>"><a href="#" class="nav-grp-t<?= $__ra ? ' active' : '' ?>" onclick="return false" aria-haspopup="true"><?= nav_icon('reports') ?><?= e(t('nav.reports_menu')) ?> <span class="nav-caret">▾</span></a><div class="nav-grp-pop">
        <?php endif;
        $__cls = trim(($active === $key ? 'active' : '') . ((($u['role'] === 'stall_admin' && $key === 'orders') || $__isr) ? ' nav-neon' : '')); ?>
        <a href="<?= e(url($path)) ?>" class="<?= $__cls ?>"<?= $key === 'rfreq' ? ' data-rfreq' : '' ?>><?= nav_icon($key) ?><span><?= e($label) ?></span></a>
        <?php
        $__more = false; if ($__isr) { $__after = false; foreach ($nav as $__n2) { if ($__after && in_array($__n2[0], $__rk, true)) { $__more = true; break; } if ($__n2[0] === $key) $__after = true; } }
        if (($__isr && !$__more) || ($__isc && $__ci === $__cn)): ?></div></div><?php endif;
      endforeach; ?>
    </nav>
    <?php if (count($nav) > 1): ?><div class="nav-hint" aria-hidden="true"><?= e(t('nav.scroll_hint')) ?> <span class="nav-arrow">➜</span></div>
    <script>(function(){var n=document.querySelector('.topbar .nav'),h=document.querySelector('.nav-hint');if(!n||!h)return;var c=function(){var more=n.scrollWidth-n.clientWidth-n.scrollLeft>6;h.style.visibility=(n.scrollWidth-n.clientWidth>6)?'visible':'hidden';h.classList.toggle('end',!more);};n.addEventListener('scroll',c,{passive:true});window.addEventListener('resize',c);c();var a=n.querySelector('a.active');if(a&&n.scrollWidth>n.clientWidth)n.scrollLeft=Math.max(0,a.offsetLeft-20);})();</script><?php endif; ?>
    <script>(function(){var n=document.querySelector('.topbar .nav');if(!n)return;var a=n.querySelector('a.active');if(!a||n.scrollWidth<=n.clientWidth+4)return;   // phone/tablet: keep the open page's tab in view (the menu row used to jump back to the first tab)
    var go=function(){var nr=n.getBoundingClientRect(),ar=a.getBoundingClientRect();n.scrollLeft+=ar.left-nr.left-(nr.width-ar.width)/2;n.dispatchEvent(new Event('scroll'));};go();window.addEventListener('load',go);})();</script>
    <div class="who">
      <details class="lang-menu">
        <summary title="<?= e(t('common.language')) ?>" aria-label="<?= e(t('common.language')) ?>"><?= globe_svg(20) ?></summary>
        <div class="lang-pop">
          <?php foreach (LANGS as $code => $name): ?>
            <a href="<?= e(lang_url($code)) ?>" class="<?= $code === current_lang() ? 'active' : '' ?>" hreflang="<?= e($code) ?>" lang="<?= e($code) ?>"><?= e($name) ?><?= $code === current_lang() ? ' ✓' : '' ?></a>
          <?php endforeach; ?>
        </div>
      </details>
      <span class="who-name"><?= e($u['name']) ?><?php $__un = (string)($u['username'] ?? ''); if ($__un !== '' && strcasecmp($__un, (string)$u['name']) !== 0): ?> <b class="who-un"><?= e($__un) ?></b><?php endif; ?> <em><?= e(t('role.' . $u['role'])) ?></em></span>
      <a class="btn btn-ghost btn-sm logout-btn" href="<?= e(url('logout.php')) ?>"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 4h4v16h-4M10 16l-4-4 4-4M6 12h11"/></svg><span><?= e(t('common.logout')) ?></span></a>
    </div>
  </div>
<?php $__wn = trim((string)$u['name']); $__wp = preg_split('/\s+/u', $__wn, -1, PREG_SPLIT_NO_EMPTY) ?: []; $__wi = mb_strtoupper(count($__wp) > 1 ? mb_substr($__wp[0], 0, 1) . mb_substr($__wp[count($__wp) - 1], 0, 1) : mb_substr($__wn !== '' ? $__wn : (string)($u['username'] ?? '?'), 0, 2)); $__wu = (string)($u['username'] ?? ''); ?>
  <div class="who-card" id="whoCard" hidden role="status"><div class="wc-head"><span class="wc-av"><?= e($__wi) ?></span><div class="wc-names"><b><?= e($__wu !== '' ? $__wu : $__wn) ?></b><?php if ($__wu !== '' && strcasecmp($__wu, $__wn) !== 0): ?><span><?= e($__wn) ?></span><?php endif; ?></div></div><div class="wc-row"><span><?= e(t('who.role')) ?></span><b><?= e(t('role.' . $u['role'])) ?></b></div></div>
  <script>(function(){var c=document.getElementById('whoCard');if(!c)return;var t=null,mq=window.matchMedia('(max-width:700px)');   // phone: tap the logo = a small card (name, username, role) that hides after 15 s or on any tap
    function hide(){c.hidden=true;clearTimeout(t);}
    document.addEventListener('click',function(e){var m=e.target.closest&&e.target.closest('.topbar .brand-mark');
      if(!c.hidden){hide();if(m)e.preventDefault();return;}
      if(m&&mq.matches){e.preventDefault();c.hidden=false;clearTimeout(t);t=setTimeout(hide,15000);}},true);})();</script>
</header>
<?php if (!empty($u['via_main'])): ?><div class="main-banner">🏛 <?= e(t('ev.viewing', ['name' => ev_name()])) ?> <a href="<?= e(url('main/index.php')) ?>">← <?= e(t('ev.back_main')) ?></a></div><?php endif; ?>
<?php endif; ?>
<main class="container">
<?php if ($u && cur_mixed()): ?><div class="alert alert-info">🌍 <?= e(t('cp.mixed')) ?></div><?php endif; ?>
<?php $__fl = take_flash(); if ($__fl): ?>
<div class="flash-float" id="flashFloat" role="status" aria-live="polite">
<?php foreach ($__fl as [$type, $msg]): ?>
  <div class="alert alert-<?= e($type) ?> flash-item"><span><?= e($msg) ?></span><button type="button" class="flash-x" aria-label="×">×</button></div>
<?php endforeach; ?>
</div>
<script>(function(){var f=document.getElementById('flashFloat');if(!f)return;   // the message floats on the top of the screen: nothing scrolls, wherever the page is
  function kill(el){el.classList.add('out');setTimeout(function(){if(el.parentNode)el.parentNode.removeChild(el);},300);}
  Array.prototype.forEach.call(f.querySelectorAll('.flash-item'),function(el){
    var keep=/pass|પાસવર્ડ|पासवर्ड/i.test(el.textContent),t=null;   // a new password stays until it is closed
    function arm(){if(keep)return;clearTimeout(t);t=setTimeout(function(){kill(el);},10000);}
    el.querySelector('.flash-x').addEventListener('click',function(){kill(el);});
    el.addEventListener('mouseenter',function(){clearTimeout(t);});el.addEventListener('mouseleave',arm);
    el.addEventListener('touchstart',function(){clearTimeout(t);},{passive:true});arm();
  });})();</script>
<?php endif;
}

/**
 * @param string[] $scripts  JS files inside assets/
 * @param array    $data     available in JS as window.PAGE
 * @param bool     $scanner  whether to load the html5-qrcode library
 */
function render_footer(array $scripts = [], array $data = [], bool $scanner = false): void {
    $data['base'] = BASE; $data['cur'] = cur_pre(cur_sym()); $data['exact'] = (int)cur_page_country() > 0;   // exact: no rounding to a full rupee in a stall of another country
    ?>
</main>
<p class="app-ver">v366 · 2026-12-23</p>
<div id="toasts" class="toasts" aria-live="polite"></div>
<div id="receipt" class="receipt"></div>
<script async data-lib="QRCode" src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<?php if ($scanner): ?><script async data-lib="Html5Qrcode" src="https://cdnjs.cloudflare.com/ajax/libs/html5-qrcode/2.3.8/html5-qrcode.min.js"></script><?php endif; ?>
<script>window.PAGE = <?= json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>; window.APP_NAME = <?= json_encode(t('app.name'), JSON_UNESCAPED_UNICODE) ?>; window.LANG = <?= json_encode(current_lang()) ?>; window.I18N = <?= json_encode(lang_js(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<?php $__u = current_user(); if ($__u && in_array($__u['role'], ['stall_admin', 'stock', 'super_admin', 'tech'], true)) { require_once __DIR__ . '/push.php'; if (push_ready() && ($__v = push_vapid())): ?>
<script>window.PUSH = <?= json_encode(['key' => $__v['public'], 'api' => url('push_api.php'), 'sw' => url('sw.js'), 'scope' => rtrim(url(''), '/') . '/', 'poll' => url('stall/refund_requests.php?poll=1')]) ?>; window.I18N_PUSH = <?= json_encode(['ask' => t('push.ask'), 'on' => t('rq.push_on'), 'fail' => t('rq.push_fail'), 'ios' => t('rq.push_ios')], JSON_UNESCAPED_UNICODE) ?>;</script>
<script src="<?= e(url('assets/push.js')) ?>?v=<?= (int)@filemtime(__DIR__ . '/../assets/push.js') ?>"></script>
<?php endif; } ?>
<?php if ($__u) { require_once __DIR__ . '/chat.php'; echo chat_footer_html($__u, !empty($GLOBALS['CHAT_PAGE']) ? 'chat' : null); } ?>
<script src="<?= e(url('assets/app.js')) ?>?v=<?= (int)@filemtime(__DIR__ . '/../assets/app.js') ?>"></script>
<?php foreach ($scripts as $s): ?><script src="<?= e(url('assets/' . $s)) ?>?v=<?= (int)@filemtime(__DIR__ . '/../assets/' . $s) ?>"></script><?php endforeach; ?>
</body>
</html>
<?php
}
