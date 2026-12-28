/* Settings > Excel operations: a table that works like Excel. Data: window.XG (super/settings_excel.php), formulas: gridcalc.js.
   The input #xgI always sits on the active cell and has the focus: like this Gujarati / Hindi typing, copy and paste work as in Excel. */
(function () {
  'use strict';
  var X = window.XG, C = window.XGCalc, $ = function (i) { return document.getElementById(i); }; if (!X || !C || !$('xg')) return;
  var L = X.L, W = $('xgW'), T = $('xgT'), I = $('xgI'), FX = $('xgFx'), NB = $('xgAt'), P = $('xgP'), DD = $('xgL'), Q = $('xgQ'), K = $('xgK'), box = $('xg'), ANT = $('xgB'), MN = $('xgMn'), FD = $('xgFd');
  var touch = matchMedia('(pointer:coarse)').matches, saving = false, leaving = false, seq = 0, S = null, sheets = [], EXTRA = 15, HEAD = 1;   // HEAD: row 1 is the heading, the items start in row 2 as in Excel
  var CP = null, again = null, extend = false, endMode = false, showF = false, letter = C.letter;
  var tr = function (s, o) { return s.replace(/\{(\w+)\}/g, function (m, k) { return k in o ? o[k] : m; }); };
  var digits = function (s) { return s.replace(/[\u0AE6-\u0AEF]/g, function (c) { return c.charCodeAt(0) - 0x0AE6; }).replace(/[\u0966-\u096F]/g, function (c) { return c.charCodeAt(0) - 0x0966; }); };
  var isNum = function (c) { return /^(num|opt|price)$/.test(c.kind); }, el = function (t, cls, tx) { var e = document.createElement(t); if (cls) e.className = cls; if (tx !== undefined) e.textContent = tx; return e; };

  /* ---------- values: v = the plain text the server knows (Yes / No = 1 / 0, category = its key), f = formula, fm = format ---------- */
  function num(s) {
    s = digits(s).replace(/[\s\u00a0]/g, '').replace(/^[^\d.,-]+/, ''); if (/^\d{1,3}(,\d{2,3})*,\d{3}(\.\d+)?$/.test(s)) s = s.replace(/,/g, ''); else if (/^\d+,\d{1,2}$/.test(s)) s = s.replace(',', '.');
    return /^\d{1,8}(\.\d*)?$|^\.\d+$/.test(s) ? Math.round(parseFloat(s) * 100 + 1e-7) / 100 : null;
  }
  function opts(c) { return c.kind === 'yn' ? [['1', L.yes], ['0', L.no]] : S.cats.filter(function (x) { return !x[2]; }); }
  /** typed text -> [value, error] */
  function norm(c, s) {
    s = String(s).replace(/[\s\u00a0]+/g, ' ').trim(); if (s === '') return [c.kind === 'yn' ? '0' : '', ''];
    if (c.kind === 'text') return [s, ''];
    if (c.kind === 'yn' || c.kind === 'cat') {
      var l = s.toLowerCase(), o = opts(c), hit = o.filter(function (x) { return x[1].toLowerCase() === l || (c.kind === 'yn' && x[0] === l); }); if (!hit.length) hit = o.filter(function (x) { return x[1].toLowerCase().indexOf(l) === 0; });
      if (!hit.length && c.kind === 'yn') { if (/^(y|yes|true|હા|हाँ|हां)$/.test(l)) return ['1', '']; if (/^(n|no|false|ના|नहीं)$/.test(l)) return ['0', '']; }
      return hit.length ? [hit[0][0], ''] : [s, c.kind === 'yn' ? L.e_yn : tr(L.e_cat, {v: s})];
    }
    if (c.kind === 'price') { var out = [], bad = false; s.split(/[;\/|]/).forEach(function (x) { if (!x.trim()) return; var n = num(x); if (n === null) bad = true; else if (n > 0 && out.indexOf(String(n)) < 0) out.push(String(n)); }); return bad ? [s, L.e_num] : [out.join('; '), '']; }
    var n = num(c.k === 'discount_pct' ? s.replace(/%$/, '') : s); if (n === null) return [s, L.e_num]; return [c.kind === 'opt' || n > 0 ? String(n) : '', ''];
  }
  function show(c, v) { if (c.kind === 'yn') return v === '1' ? L.yes : v === '0' ? L.no : v; if (c.kind === 'cat') { for (var i = 0; i < S.cats.length; i++) if (S.cats[i][0] === v) return S.cats[i][1]; } return v; }
  function fOf(r, c) { return r.f && r.f[c.k] || ''; }
  function src(r, c) { return fOf(r, c) || show(c, r.v[c.k]); }   // what is typed in the cell

  /* ---------- sheets: row = {id, key, o: values on the web, v: values on the screen, bad: {}, mv: {}, i: place in the sheet, y: place on the screen or -1} ---------- */
  function mkRow(sh, id, l) { var o = {}; sh.all.forEach(function (c, i) { o[c.k] = l ? l[i + 1] : ''; }); return {id: id, key: id ? String(id) : 'n' + (++seq), o: o, v: Object.assign({}, o), bad: {}, mv: {}, f: null, fm: id && sh.fm[id] || null, y: -1}; }
  function mkCols(d, old) { return d.cols.map(function (c, i) { var x = old && old.filter(function (y) { return y.k === c[0]; })[0] || {k: c[0], w: c[2], hid: false, fl: null}; x.t = c[1]; x.kind = c[3]; x.n = i; return x; }); }
  function mkSheet(d) { var sh = {eid: d.eid, title: d.title, sig: d.sig, cats: d.cats, undo: [], redo: [], a: [0, 0], b: [0, 0], more: [], fix: null, ar: 0, q: '', cat: '', top: 0, left: 0, fbar: false, fm: {}}; try { sh.fm = JSON.parse(localStorage.getItem('xgf' + d.eid)) || {}; } catch (e) { sh.fm = {}; } sh.all = mkCols(d); sh.cols = sh.all; sh.rows = d.rows.map(function (r) { return mkRow(sh, r[0], r); }); blanks(sh, EXTRA); return sh; }
  function renum(sh) { sh.rows.forEach(function (r, i) { r.i = i; }); }
  function blanks(sh, n) { for (; n > 0; n--) sh.rows.push(mkRow(sh, 0, null)); renum(sh); }
  function dirty(r, k) { return r.v[k] !== r.o[k]; }
  function used(r, sh) { return sh.all.some(function (c) { return c.kind !== 'yn' && r.v[c.k] !== '' || c.kind === 'yn' && r.v[c.k] === '1' || r.f && r.f[c.k]; }); }   // a new row with something in it
  function changes(sh) { var n = 0; sh.rows.forEach(function (r) { if (r.id) sh.all.forEach(function (c) { if (dirty(r, c.k)) n++; }); else if (used(r, sh)) n++; }); return n; }
  function total() { return sheets.reduce(function (a, s) { return a + changes(s); }, 0); }
  function locked(r, c) { return !!r.id && c.k === 'category'; }
  function within(sh, f) { var o = S; S = sh; try { return f(); } finally { S = o; } }

  /* ---------- drawing ---------- */
  function filter() {
    var q = S.q.trim().toLowerCase(), cf = S.all.filter(function (c) { return c.fl; }); S.on = !!(q || S.cat || cf.length);
    S.rows.forEach(function (r) { r.y = -1; });
    S.vis = S.rows.filter(function (r) { if (r.hid) return false; if (!r.id && !used(r, S)) return !S.on; if (!r.id) return true; if (S.cat && r.v.category !== S.cat) return false; if (cf.some(function (c) { return !c.fl[show(c, r.v[c.k])]; })) return false; return !q || (((r.v.barcode || '') + ' ' + r.v.name + ' ' + (r.v.isbn || '')).toLowerCase().indexOf(q) > -1); });
    if (!S.vis.length) S.vis = S.rows.filter(function (r) { return !r.id && !r.hid; }).slice(0, 1); S.vis.forEach(function (r, y) { r.y = y; });
    $('xgN').textContent = S.on ? S.vis.filter(function (r) { return r.id; }).length : '';
  }
  function draw() {
    S.cols = S.all.filter(function (c) { return !c.hid; }); S.all.forEach(function (c) { c.x = -1; }); S.cols.forEach(function (c, i) { c.x = i; }); filter();
    var cg = el('colgroup'), th = el('thead'), r1 = th.insertRow(), r2 = th.insertRow(), tb = el('tbody'), x = 46, wide = innerWidth > 760, w = 46, frozen = true, c0 = el('col'); T.textContent = ''; c0.style.width = '46px'; cg.appendChild(c0);
    S.cols.forEach(function (c) { var e = el('col'); e.style.width = c.w + 'px'; cg.appendChild(e); c.left = wide && frozen ? x : null; x += c.w; w += c.w; if (c.k === 'name') frozen = false; });
    T.style.width = w + 'px'; var hc = function (tr, tx, cls) { var e = el('th', cls, tx); tr.appendChild(e); return e; };
    hc(r1, '', 'xg-all'); hc(r2, '1', 'xg-n');
    S.cols.forEach(function (c, i) {
      var a = hc(r1, letter(c.n), 'xg-l' + (c.n && S.all[c.n - 1].hid ? ' xg-hid' : '')), b = hc(r2, c.t, 'xg-h' + (/^[pk]\d/.test(c.k) ? ' xg-hp' : '')); a.dataset.c = b.dataset.c = i; b.title = c.t; a.appendChild(el('span', 'xg-rs'));
      if (S.fbar || c.fl) { var g = el('button', 'xg-fb' + (c.fl ? ' on' : ''), c.fl ? '▼' : '▾'); g.type = 'button'; g.tabIndex = -1; g.title = L.filter; g.addEventListener('pointerdown', function (e) { e.preventDefault(); e.stopPropagation(); }); g.addEventListener('click', function (e) { e.stopPropagation(); commit(); fMenu(c, g.getBoundingClientRect()); }); b.appendChild(g); }
      [a, b].forEach(function (e) { if (c.left !== null) { e.classList.add('xg-fz'); e.style.left = c.left + 'px'; } });
    });
    S.vis.forEach(function (r) { var t = tb.insertRow(), n = el('th', 'xg-n' + (S.on ? ' xg-fl' : '') + (r.i && S.rows[r.i - 1].hid ? ' xg-hid' : ''), r.i + 1 + HEAD); t.appendChild(n); S.cols.forEach(function (c) { var d = t.insertCell(); if (c.left !== null) { d.className = 'xg-fz'; d.style.left = c.left + 'px'; } paint(d, r, c); }); });
    T.appendChild(cg); T.appendChild(th); T.appendChild(tb); lit = []; S.a = clamp(S.a); S.b = clamp(S.b); if (S.fix || S.more.length) { S.fix = null; S.more = []; } select(); tabs(); stat();
  }
  function paint(d, r, c) {
    if (!d) return; var f = fOf(r, c), s = showF && f ? f : show(c, r.v[c.k]), m = r.fm && r.fm[c.k]; if (d.textContent !== s) d.textContent = s; var fz = d.classList.contains('xg-fz'), dt = r.id ? dirty(r, c.k) : false;
    d.className = (fz ? 'xg-fz ' : '') + (c.kind === 'text' || c.kind === 'cat' ? '' : c.kind === 'yn' ? 'xg-c ' : 'xg-r ') + (dt ? 'xg-ch ' : '') + (r.bad[c.k] ? 'xg-bad ' : r.mv[c.k] !== undefined ? 'xg-mv ' : '') + (locked(r, c) ? 'xg-lk ' : '');
    d.style.fontWeight = m && m.b ? '700' : ''; d.style.fontStyle = m && m.i ? 'italic' : ''; d.style.textDecoration = m && (m.u || m.s) ? (m.u ? 'underline ' : '') + (m.s ? 'line-through' : '') : ''; d.style.color = m && m.c && !r.bad[c.k] ? m.c : ''; d.style.backgroundColor = m && m.f && !r.bad[c.k] && r.mv[c.k] === undefined ? m.f : '';
    if (r.bad[c.k]) d.title = r.bad[c.k]; else if (r.mv[c.k] !== undefined) d.title = tr(L.moved, {v: show(c, r.mv[c.k]) || '—'}); else d.removeAttribute('title');
  }
  function cell(y, x) { var t = T.tBodies[0] && T.tBodies[0].rows[y]; return t ? t.cells[x + 1] : null; }
  function dot(r, c) { if (r.y > -1 && c.x > -1) paint(cell(r.y, c.x), r, c); }
  function clamp(p) { return [Math.max(0, Math.min(p[0], S.vis.length - 1)), Math.max(0, Math.min(p[1], S.cols.length - 1))]; }
  function rect(a, b) { return {y0: Math.min(a[0], b[0]), y1: Math.max(a[0], b[0]), x0: Math.min(a[1], b[1]), x1: Math.max(a[1], b[1])}; }
  /** the selected areas; fix = they stay while Enter / Tab walks through them */
  function ranges() { return S.fix || S.more.concat([rect(S.a, S.b)]); }
  function range() { return S.fix ? S.fix[S.ar] : rect(S.a, S.b); }
  function multi() { var g = ranges(); return g.length > 1 || g[0].y0 !== g[0].y1 || g[0].x0 !== g[0].x1; }
  function free() { S.more = []; S.fix = null; }
  var lit = [], CL = ['xg-s', 'xg-st', 'xg-sr', 'xg-sb', 'xg-sl', 'xg-a', 'xg-hl', 'xg-hd'];
  function select(ext) {
    lit.forEach(function (d) { d.classList.remove.apply(d.classList, CL); }); lit = []; var gs = ext ? [ext] : ranges(), mu = ext ? true : multi(), hs = T.tHead.rows[0].cells, bs = T.tBodies[0].rows;
    gs.forEach(function (g) {
      for (var y = g.y0; y <= g.y1; y++) { var row = bs[y]; if (!row) continue; for (var x = g.x0; x <= g.x1; x++) { var d = row.cells[x + 1]; if (!d) continue; lit.push(d); if (mu) d.classList.add('xg-s'); if (y === g.y0) d.classList.add('xg-st'); if (y === g.y1) d.classList.add('xg-sb'); if (x === g.x0) d.classList.add('xg-sl'); if (x === g.x1) d.classList.add('xg-sr'); if (gs.length === 1 && y === g.y1 && x === g.x1) d.classList.add('xg-hd'); } lit.push(row.cells[0]); row.cells[0].classList.add('xg-hl'); }
      for (x = g.x0; x <= g.x1; x++) if (hs[x + 1]) { lit.push(hs[x + 1]); hs[x + 1].classList.add('xg-hl'); }
    });
    var a = cell(S.a[0], S.a[1]); if (a) { a.classList.add('xg-a'); lit.push(a); }
    var r = S.vis[S.a[0]], c1 = S.cols[S.a[1]]; if (document.activeElement !== NB) NB.value = r ? letter(c1.n) + (r.i + 1 + HEAD) : ''; if (document.activeElement !== FX && !ed) FX.value = r ? src(r, c1) : ''; FX.readOnly = !r || locked(r, c1);
    place(); sums(gs, mu);
  }
  function sums(gs, mu) {
    var n = 0, a = 0, f = 0, seen = {}; gs.forEach(function (g) { for (var y = g.y0; y <= g.y1; y++) for (var x = g.x0; x <= g.x1; x++) { var r = S.vis[y], c = S.cols[x]; if (!r || r.v[c.k] === '' || (!r.id && c.kind === 'yn')) continue; if (gs.length > 1) { if (seen[y + '.' + x]) continue; seen[y + '.' + x] = 1; } f++; if (isNum(c) && r.v[c.k].indexOf(';') < 0 && !r.bad[c.k]) { n++; a += parseFloat(r.v[c.k]) || 0; } } });
    var t = function (v) { return String(Math.round(v * 100) / 100); }; $('xgZ').textContent = !mu || !f ? '' : (n ? L.avg + ': ' + t(a / n) + '   ' : '') + L.count + ': ' + f + (n ? '   ' + L.sum + ': ' + t(a) : '');
  }
  function spot(d) { var w = W.getBoundingClientRect(), b = d.getBoundingClientRect(); return {l: b.left - w.left + W.scrollLeft - W.clientLeft, t: b.top - w.top + W.scrollTop - W.clientTop, w: b.width, h: b.height}; }
  function place() {   // the input, the arrow button and the dashed frame of the copied cells
    var g = pt ? rect(pt.a, pt.b) : CP && CP.on && CP.sh === S && CP.rows[0].y > -1 && CP.cols[0].x > -1 ? {y0: CP.rows[0].y, y1: Math.max(CP.rows[CP.rows.length - 1].y, CP.rows[0].y), x0: CP.cols[0].x, x1: Math.max(CP.cols[CP.cols.length - 1].x, CP.cols[0].x)} : null, p = g && cell(g.y0, g.x0), q = g && cell(g.y1, g.x1); ANT.hidden = !(p && q); if (p && q) { p = spot(p); q = spot(q); ANT.style.left = p.l + 'px'; ANT.style.top = p.t + 'px'; ANT.style.width = q.l + q.w - p.l + 'px'; ANT.style.height = q.t + q.h - p.t + 'px'; }
    var d = cell(S.a[0], S.a[1]); if (!d) { DD.hidden = true; return; } var s = spot(d);
    I.style.left = s.l + 'px'; I.style.top = s.t + 'px'; I.style.width = Math.max(s.w, ed ? Math.min(I.value.length * 8 + 24, 420) : 0) + 'px'; I.style.height = s.h + 'px';
    var c = S.cols[S.a[1]], r = S.vis[S.a[0]], lst = (c.kind === 'yn' || c.kind === 'cat') && r && !locked(r, c); DD.hidden = !lst; if (lst) { DD.style.left = s.l + s.w + 1 + 'px'; DD.style.top = s.t + 'px'; DD.style.height = s.h + 'px'; if (s.l + s.w + 24 > W.scrollLeft + W.clientWidth) DD.style.left = s.l + s.w - 20 + 'px'; }
    if (!P.hidden) { P.style.left = s.l + 'px'; P.style.minWidth = s.w + 'px'; P.style.top = s.t + s.h + 'px'; if (s.t + s.h + P.offsetHeight > W.scrollTop + W.clientHeight) P.style.top = Math.max(W.scrollTop, s.t - P.offsetHeight) + 'px'; }
  }
  function reveal(y, x) {
    var d = cell(y, x); if (!d) return; var hh = T.tHead.offsetHeight, fw = 46; S.cols.forEach(function (c) { if (c.left !== null) fw = c.left + c.w; }); var top = d.parentNode.offsetTop, h = d.offsetHeight, l = 46, i; for (i = 0; i < x; i++) l += S.cols[i].w;
    if (top - hh < W.scrollTop) W.scrollTop = top - hh; else if (top + h > W.scrollTop + W.clientHeight) W.scrollTop = top + h - W.clientHeight;
    if (S.cols[x].left === null) { if (l - fw < W.scrollLeft) W.scrollLeft = l - fw; else if (l + S.cols[x].w > W.scrollLeft + W.clientWidth) W.scrollLeft = l + S.cols[x].w - W.clientWidth; }
  }
  function go(y, x, ext) { var p = clamp([y, x]); if (!ext) { free(); S.a = p; } else if (S.fix) { free(); } S.b = p; reveal(p[0], p[1]); select(); hold(); }
  function area(g) { free(); S.a = [g.y0, g.x0]; S.b = [g.y1, g.x1]; select(); }
  /** Enter / Tab inside a selection: the next cell of the selection */
  function walk(d, byCol) {
    if (!S.fix) { S.fix = ranges(); S.ar = S.fix.length - 1; } var g = S.fix[S.ar], y = S.a[0], x = S.a[1];
    if (byCol) { y += d; if (y > g.y1) { y = g.y0; x++; } else if (y < g.y0) { y = g.y1; x--; } } else { x += d; if (x > g.x1) { x = g.x0; y++; } else if (x < g.x0) { x = g.x1; y--; } }
    if (y > g.y1 || x > g.x1) { S.ar = (S.ar + 1) % S.fix.length; g = S.fix[S.ar]; y = g.y0; x = g.x0; } else if (y < g.y0 || x < g.x0) { S.ar = (S.ar - 1 + S.fix.length) % S.fix.length; g = S.fix[S.ar]; y = g.y1; x = g.x1; }
    S.a = [y, x]; reveal(y, x); select(); hold();
  }
  function hold() { if (!touch && document.activeElement !== I) I.focus({preventScroll: true}); if (!ed) I.value = ''; }
  function tabs() {
    var t = $('xgS'); t.textContent = ''; sheets.forEach(function (s) { var b = el('button', s === S ? 'on' : '', s.title + (changes(s) ? ' •' : '')); b.type = 'button'; b.setAttribute('role', 'tab'); b.setAttribute('aria-selected', s === S); b.onclick = function () { if (s === S) return; commit(); open(s); }; t.appendChild(b); });
    K.textContent = ''; [['', '—']].concat(S.cats).forEach(function (c) { var o = el('option', '', c[1]); o.value = c[0]; K.appendChild(o); }); K.value = S.cat;
  }
  function stat(m) { var n = total(); $('xgSave').disabled = !n || saving; $('xgU').disabled = !S.undo.length; $('xgY').disabled = !S.redo.length; $('xgFil').classList.toggle('on', S.fbar); $('xgM').textContent = m || (saving ? L.saving : ed ? L.edit : extend ? L.extend : endMode ? L.end : CP && CP.on ? L.ants : n ? tr(L.changed, {n: n}) : L.ready); [].forEach.call($('xgS').children, function (b, i) { b.textContent = sheets[i].title + (changes(sheets[i]) ? ' •' : ''); }); }
  function open(s) { if (S) { S.top = W.scrollTop; S.left = W.scrollLeft; } S = s; Q.value = s.q; draw(); W.scrollTop = s.top; W.scrollLeft = s.left; place(); hold(); }

  /* ---------- formulas ---------- */
  function val(c, v) { if (v === '') return null; if (c.kind === 'yn' || c.kind === 'cat') return show(c, v); return isNum(c) && /^\d+(\.\d+)?$/.test(v) ? parseFloat(v) : v; }
  function calc(r0, c0, f0) {   // -> [text, error]
    var memo = {}, at = function (row, n) { var c = S.all[n]; if (row === 1) return c.t; var r = S.rows[row - 2]; if (!r) return null; var f = r === r0 && c === c0 ? f0 : fOf(r, c); if (!f) return val(c, r.v[c.k]); var k = row + '.' + n; if (memo[k] === 'busy') throw new C.Err('#CIRC!'); if (k in memo) return memo[k]; memo[k] = 'busy'; return (memo[k] = C.run(f, at, S.rows.length + 1, S.all.length)); }, v;
    try { v = at(r0.i + 2, c0.n); } catch (e) { var t = e instanceof C.Err ? e.e : '#VALUE!'; return [t, tr(L.e_formula, {v: t})]; }
    if (v === null) v = isNum(c0) ? 0 : ''; return norm(c0, typeof v === 'number' ? (isNum(c0) ? (Math.round(parseFloat(v.toPrecision(14)) * 100) / 100).toFixed(2).replace(/\.?0+$/, '') : C.out(v)) : typeof v === 'boolean' ? (c0.kind === 'yn' ? (v ? '1' : '0') : v ? 'TRUE' : 'FALSE') : String(v));
  }
  function recalc() { S.rows.forEach(function (r) { if (r.f) S.all.forEach(function (c) { var f = r.f[c.k]; if (!f) return; var n = calc(r, c, f); if (!r.id && c.kind === 'yn' && n[0] === '0') n[0] = ''; if (r.v[c.k] !== n[0] || (r.bad[c.k] || '') !== n[1]) { r.v[c.k] = n[0]; if (n[1]) r.bad[c.k] = n[1]; else delete r.bad[c.k]; dot(r, c); } }); }); }
  function setF(r, k, f) { if (f) { if (!r.f) r.f = {}; r.f[k] = f; } else if (r.f) { delete r.f[k]; if (!Object.keys(r.f).length) r.f = null; } }

  /* ---------- changing cells: one call = one step for Undo ---------- */
  /** l = [[row, column, typed text]], fl = [[row, column key, format or null]] */
  function put(l, fl) {
    var c = [], m = [], lk = false; l.forEach(function (e) {
      var r = e[0], c1 = e[1], s = String(e[2]); if (!r || !c1) return; if (locked(r, c1)) { if (s !== show(c1, r.v[c1.k])) lk = true; return; } var f = '', n;
      if (/^\+[\w$(]/.test(s) && isNum(c1) && num(s.slice(1)) === null) s = '=' + s.slice(1); if (/^=./.test(s)) { f = C.refs(s, function (a, b) { return [a, b]; }); n = calc(r, c1, f); } else n = norm(c1, s.replace(/^'/, ''));
      if (c1.kind === 'yn') { if (!r.id && n[0] === '0') n[0] = ''; else if (r.id && n[0] === '') n[0] = '0'; } if (r.v[c1.k] === n[0] && (r.bad[c1.k] || '') === n[1] && fOf(r, c1) === f) return; c.push([r, c1.k, r.v[c1.k], n[0], r.bad[c1.k] || '', n[1], fOf(r, c1), f]);
    });
    (fl || []).forEach(function (e) { var o = e[0].fm && e[0].fm[e[1]] || null; if (JSON.stringify(o) !== JSON.stringify(e[2] || null)) m.push([e[0], e[1], o, e[2] || null]); });
    if (!c.length && !m.length) { if (lk) say(L.e_cat_fix); return 0; } keep({c: c, m: m}); apply({c: c, m: m}, true); if (lk) say(L.e_cat_fix); return c.length + m.length;
  }
  function keep(step) { S.undo.push(step); if (S.undo.length > 200) S.undo.shift(); S.redo = []; }
  function apply(st, fw, back) {
    if (st.s) { var p = fw ? st.s.b : st.s.a; S.rows = p.rows.slice(); S.rows.forEach(function (r, i) { r.f = p.f[i] ? Object.assign({}, p.f[i]) : null; }); renum(S); }
    var by = {}; S.all.forEach(function (c) { by[c.k] = c; }); (st.c || []).forEach(function (s) { var r = s[0], v = fw ? s[3] : s[2], b = fw ? s[5] : s[4]; if (locked(r, by[s[1]])) return; r.v[s[1]] = v; if (b) r.bad[s[1]] = b; else delete r.bad[s[1]]; setF(r, s[1], fw ? s[7] : s[6]); dot(r, by[s[1]]); });
    if (st.m && st.m.length) { st.m.forEach(function (s) { var v = fw ? s[3] : s[2]; if (!s[0].fm) s[0].fm = {}; if (v) s[0].fm[s[1]] = v; else delete s[0].fm[s[1]]; dot(s[0], by[s[1]]); }); fmSave(S); }
    recalc(); var n = S.rows.length; if (st.s || used(S.rows[n - 1], S) || used(S.rows[n - 2], S)) { if (used(S.rows[n - 1], S) || used(S.rows[n - 2], S)) blanks(S, EXTRA); if (st.s || !S.on) draw(); }
    if (back) { var ys = [], xs = []; (st.c || []).concat(st.m || []).forEach(function (s) { if (s[0].y > -1 && by[s[1]].x > -1) { ys.push(s[0].y); xs.push(by[s[1]].x); } }); if (ys.length) { area({y0: Math.min.apply(null, ys), y1: Math.max.apply(null, ys), x0: Math.min.apply(null, xs), x1: Math.max.apply(null, xs)}); reveal(S.a[0], S.a[1]); } }
    problems(); select(); stat();
  }
  function fmSave(sh) { sh.rows.forEach(function (r) { if (!r.id) return; if (r.fm && Object.keys(r.fm).length) sh.fm[r.id] = r.fm; else delete sh.fm[r.id]; }); try { localStorage.setItem('xgf' + sh.eid, JSON.stringify(sh.fm)); } catch (e) { /* no room: the colours stay until the page is closed */ } }
  /** changes the order or number of rows */
  function struct(f) { var snap = function () { return {rows: S.rows.slice(), f: S.rows.map(function (r) { return r.f ? Object.assign({}, r.f) : null; })}; }, a = snap(); f(); renum(S); var st = {s: {a: a, b: snap()}}; keep(st); apply(st, true); }
  function undo() { commit(); var s = S.undo.pop(); if (!s) return; S.redo.push(s); apply(s, false, true); }
  function redo() { commit(); var s = S.redo.pop(); if (!s) { if (again) again(); return; } S.undo.push(s); apply(s, true, true); }
  function act(f) { again = f; f(); }   // F4 / Ctrl+Y do it again
  function each(f) { var l = []; ranges().forEach(function (g) { for (var y = g.y0; y <= g.y1; y++) for (var x = g.x0; x <= g.x1; x++) if (S.vis[y]) l.push(f(S.vis[y], S.cols[x], y, x, g)); }); return l; }
  function clear() { put(each(function (r, c) { return [r, c, '']; })); }
  function take(r0, c0, r, c) { var f = fOf(r0, c0); return f ? C.shift(f, r.i - r0.i, c.n - c0.n) : show(c0, r0.v[c0.k]); }
  function fmOf(r, c) { return r.fm && r.fm[c.k] || null; }
  function fill(right) {
    var l = [], m = []; ranges().forEach(function (g) { var sy = g.y0, sx = g.x0; if (!right && g.y0 === g.y1) sy--; if (right && g.x0 === g.x1) sx--; if (sy < 0 || sx < 0) return; for (var y = g.y0; y <= g.y1; y++) for (var x = g.x0; x <= g.x1; x++) { var a = S.vis[right ? y : sy], c = S.cols[right ? sx : x]; if (S.vis[y] === a && S.cols[x] === c) continue; l.push([S.vis[y], S.cols[x], take(a, c, S.vis[y], S.cols[x])]); m.push([S.vis[y], S.cols[x].k, fmOf(a, c)]); } }); put(l, m);
  }
  /** the next values when the green square is pulled: 1, 2 -> 3, 4 ... ; AB1 -> AB2 ; one number is copied. Ctrl turns it round */
  function series(tx, c, ctrl) {
    var n = tx.length, at = function (i) { return tx[((i % n) + n) % n]; }, fmt = function (v) { return String(Math.round(Math.abs(v) * 1e6) / 1e6); };
    if (tx.every(function (t) { return /^\d{1,15}(\.\d+)?$/.test(t); })) { var v = tx.map(Number), d = n > 1 ? (v[n - 1] - v[0]) / (n - 1) : 1; if ((n > 1) === !ctrl) { var len = c.kind === 'text' && /^0/.test(tx[0]) ? tx[0].length : 0; return function (i) { var s = fmt(v[0] + d * i); while (s.length < len) s = '0' + s; return s; }; } return at; }
    if (ctrl || c.kind !== 'text') return at; var m = tx.map(function (t) { return /^([\s\S]*?)(\d{1,12})$/.exec(t); }); if (!m.every(function (x) { return x && x[1] === m[0][1]; })) return at; var s = n > 1 ? (m[n - 1][2] - m[0][2]) / (n - 1) : 1; return function (i) { var x = fmt(+m[0][2] + s * i); while (x.length < m[0][2].length) x = '0' + x; return m[0][1] + x; };
  }
  function fillTo(g, n, ctrl) {
    var l = [], m = [], down = n.y1 > g.y1 || n.y0 < g.y0, h = down ? g.y1 - g.y0 + 1 : g.x1 - g.x0 + 1, line = function (rs, cs, from, to, base) { var tx = []; for (var i = 0; i < h; i++) tx.push(show(cs(i), rs(i).v[cs(i).k])); var next = series(tx, cs(0), ctrl); for (i = from; i <= to; i++) { if (i >= base && i < base + h) continue; var o = i - base, k = ((o % h) + h) % h, r = down ? S.vis[i] : rs(0), c = down ? cs(0) : S.cols[i], sr = rs(k), sc = cs(k); l.push([r, c, fOf(sr, sc) ? take(sr, sc, r, c) : next(o)]); m.push([r, c.k, fmOf(sr, sc)]); } }, z;
    if (down) for (z = g.x0; z <= g.x1; z++) (function (x) { line(function (i) { return S.vis[g.y0 + i]; }, function () { return S.cols[x]; }, n.y0, n.y1, g.y0); })(z); else for (z = g.y0; z <= g.y1; z++) (function (y) { line(function () { return S.vis[y]; }, function (i) { return S.cols[g.x0 + i]; }, n.x0, n.x1, g.x0); })(z);
    put(l, m); area(n);
  }
  function style(k, v) { act(function () { var a = S.vis[S.a[0]], c0 = S.cols[S.a[1]], on = v === undefined ? !(fmOf(a, c0) || {})[k] : v; put([], each(function (r, c) { var m = Object.assign({}, fmOf(r, c)); if (on) m[k] = on === true ? 1 : on; else delete m[k]; return [r, c.k, Object.keys(m).length ? m : null]; })); }); }

  /* ---------- copy, cut, paste ---------- */
  function grab() {
    var gs = ranges(), y0 = gs[0].y0, y1 = gs[0].y1, xs = [], ys = [], y, x; if (gs.length > 1) { if (gs.every(function (g) { return g.y0 === y0 && g.y1 === y1; })) gs.slice().sort(function (a, b) { return a.x0 - b.x0; }).forEach(function (g) { for (var i = g.x0; i <= g.x1; i++) if (xs.indexOf(i) < 0) xs.push(i); }); else if (gs.every(function (g) { return g.x0 === gs[0].x0 && g.x1 === gs[0].x1; })) gs.slice().sort(function (a, b) { return a.y0 - b.y0; }).forEach(function (g) { for (var i = g.y0; i <= g.y1; i++) if (ys.indexOf(i) < 0) ys.push(i); }); else { say(L.e_multi_copy); return null; } }
    if (!xs.length) for (x = gs[0].x0; x <= gs[0].x1; x++) xs.push(x); if (!ys.length) for (y = y0; y <= y1; y++) ys.push(y); var last = edge(); if (ys.length > last + 1 + EXTRA || ys.length === S.vis.length) ys = ys.filter(function (v, i) { return !i || v <= last; });
    var rows = ys.map(function (v) { return S.vis[v]; }), cols = xs.map(function (v) { return S.cols[v]; }), d = rows.map(function (r) { return cols.map(function (c) { return {t: show(c, r.v[c.k]), f: fOf(r, c), r: r, c: c, m: fmOf(r, c)}; }); });
    return {sh: S, rows: rows, cols: cols, d: d, txt: d.map(function (l) { return l.map(function (e) { return /["\t\n]/.test(e.t) ? '"' + e.t.replace(/"/g, '""') + '"' : e.t; }).join('\t'); }).join('\n')};
  }
  function copy(cut) { var g = grab(); if (!g) return null; if (cut && ranges().length > 1) { say(L.e_multi_copy); return null; } g.cut = !!cut; g.on = true; CP = g; place(); stat(); return g.txt; }
  function ants(off) { if (CP && CP.on) { CP.on = false; if (off) CP = CP.cut ? null : CP; place(); stat(); } }
  function parse(s) { var o = [[]], c = '', q = false; s = s.replace(/\r\n?/g, '\n'); if (s.slice(-1) === '\n') s = s.slice(0, -1); for (var i = 0; i < s.length; i++) { var h = s[i]; if (q) { if (h === '"') { if (s[i + 1] === '"') { c += '"'; i++; } else q = false; } else c += h; } else if (h === '"' && c === '') q = true; else if (h === '\t') { o[o.length - 1].push(c); c = ''; } else if (h === '\n') { o[o.length - 1].push(c); c = ''; o.push([]); } else c += h; } o[o.length - 1].push(c); return o; }
  function paste(s, plain) {
    var own = CP && (s === null || s.replace(/\r\n?/g, '\n').replace(/\n$/, '') === CP.txt.replace(/\n$/, '')) ? CP : null; if (!own && !s) return; if (own && own.cut) { move(own, S.vis[range().y0], S.cols[range().x0], false); CP = null; place(); stat(); return; }
    var d = own ? own.d : parse(s).map(function (l) { return l.map(function (t) { return {t: t}; }); }), f = function () { lay(d, plain); }; again = f; f();
  }
  function lay(d, plain) {
    var g = range(), l = [], m = [], h = d.length, w = Math.max.apply(null, d.map(function (r) { return r.length; })); if (!S.on && g.y0 + h > S.vis.length - 2) { var a = S.a, b = S.b; blanks(S, g.y0 + h - S.vis.length + EXTRA); draw(); S.a = a; S.b = b; }
    var gh = g.y1 - g.y0 + 1, gw = g.x1 - g.x0 + 1, ny = gh % h === 0 ? gh : h, nx = gw % w === 0 ? gw : w;   // a bigger selection is filled with copies, as in Excel
    for (var y = 0; y < ny; y++) for (var x = 0; x < nx; x++) { var r = S.vis[g.y0 + y], c = S.cols[g.x0 + x], e = d[y % h][x % w] || {t: ''}; if (!r || !c) continue; l.push([r, c, e.f && !plain ? C.shift(e.f, r.i - e.r.i, c.n - e.c.n) : e.r && /^[=+']/.test(e.t) ? "'" + e.t : e.t]); if (e.r && !plain) m.push([r, c.k, e.m]); }
    put(l, m); area({y0: g.y0, x0: g.x0, y1: Math.min(g.y0 + ny, S.vis.length) - 1, x1: Math.min(g.x0 + nx, S.cols.length) - 1}); hold();
  }
  /** cut + paste, or the frame of the selection pulled to another place (Ctrl = copy) */
  function move(g, r0, c0, dup) {
    var mr = {}, mc = {}, go2 = function (f) { return dup || g.sh !== S ? f : C.follow(f, function (y, x) { return mr[y] !== undefined && mc[x] !== undefined ? [mr[y], mc[x]] : null; }); }; g.rows.forEach(function (r, i) { var t = S.vis[r0.y + i]; if (t) mr[r.i + 2] = t.i + 2; }); g.cols.forEach(function (c, i) { var t = S.cols[c0.x + i]; if (t) mc[c.n] = t.n; });
    var l = [], m = [], to = {}, y, x, out = [], om = []; for (y = 0; y < g.d.length; y++) for (x = 0; x < g.d[y].length; x++) { var r = S.vis[r0.y + y], c = S.cols[c0.x + x], e = g.d[y][x]; if (!r || !c) continue; to[r.key + '.' + c.k] = 1; l.push([r, c, e.f ? (dup ? C.shift(e.f, r.i - e.r.i, c.n - e.c.n) : go2(e.f)) : /^[=+']/.test(e.t) ? "'" + e.t : e.t]); m.push([r, c.k, e.m]); }
    if (!dup) g.d.forEach(function (q) { q.forEach(function (e) { if (g.sh !== S || !to[e.r.key + '.' + e.c.k]) { out.push([e.r, e.c, '']); om.push([e.r, e.c.k, null]); } }); }); if (g.sh === S) { if (!dup) { out.forEach(function (e) { to[e[0].key + '.' + e[1].k] = 1; }); S.rows.forEach(function (r) { if (r.f) S.all.forEach(function (c) { var f = r.f[c.k]; if (f && !to[r.key + '.' + c.k] && go2(f) !== f) l.push([r, c, go2(f)]); }); }); } l = out.concat(l); m = om.concat(m); }
    var y0 = r0.y, x0 = c0.x; put(l, m); if (g.sh !== S && out.length) { var here = S; S = g.sh; out.forEach(function (e) { var r = e[0], k = e[1]; if (locked(r, k)) return; var nv = k.kind === 'yn' && r.id ? '0' : ''; if (r.v[k.k] !== nv || fOf(r, k)) { var st = {c: [[r, k.k, r.v[k.k], nv, r.bad[k.k] || '', '', fOf(r, k), '']], m: []}; S.undo.push(st); r.v[k.k] = nv; delete r.bad[k.k]; setF(r, k.k, ''); } }); recalc(); S = here; problems(); stat(); }
    area({y0: y0, x0: x0, y1: Math.min(y0 + g.d.length, S.vis.length) - 1, x1: Math.min(x0 + g.d[0].length, S.cols.length) - 1}); hold();
  }
  function fire(cut) { var t = copy(cut); if (t === null) return; clip(function () { return navigator.clipboard.writeText(t); }, true); }

  /* ---------- rows, columns, sort, filter ---------- */
  function adjust(at, n) { S.rows.forEach(function (r) { if (r.f) Object.keys(r.f).forEach(function (k) { r.f[k] = C.refs(r.f[k], function (y, x) { if (n < 0 && y >= at && y < at - n) return null; return [y >= at ? y + n : y, x]; }); }); }); }   // formulas follow when rows are put in or taken out
  function insRow() { act(function () { var g = range(), n = Math.min(g.y1 - g.y0 + 1, 200), i = S.vis[g.y0].i; struct(function () { adjust(i + 2, n); var l = []; for (var k = 0; k < n; k++) l.push(mkRow(S, 0, null)); S.rows = S.rows.slice(0, i).concat(l, S.rows.slice(i)); }); }); }
  function delRow() { var l = [], old = false; ranges().forEach(function (g) { for (var y = g.y0; y <= g.y1; y++) { var r = S.vis[y]; if (r.id) old = true; else if (l.indexOf(r) < 0) l.push(r); } }); if (old) { say(L.no_del); return; } if (!l.length) return; again = delRow; struct(function () { l.map(function (r) { return r.i; }).sort(function (a, b) { return b - a; }).forEach(function (i) { adjust(i + 2, -1); S.rows.splice(i, 1); }); if (S.rows.length < 3 || used(S.rows[S.rows.length - 1], S)) blanks(S, EXTRA); }); }
  function sort(c, d) {
    commit(); struct(function () {
      var a = S.rows.filter(function (r) { return r.id || used(r, S); }), b = S.rows.filter(function (r) { return !(r.id || used(r, S)); }), key = function (r) { var v = r.v[c.k]; return isNum(c) ? (v === '' || isNaN(parseFloat(v)) ? null : parseFloat(v)) : v === '' ? null : show(c, v); };
      a = a.map(function (r) { return [key(r), r]; }).sort(function (p, q) { if (p[0] === null || q[0] === null) return p[0] === q[0] ? p[1].i - q[1].i : p[0] === null ? 1 : -1; return (isNum(c) ? p[0] - q[0] : p[0].localeCompare(q[0], undefined, {numeric: true, sensitivity: 'base'})) * d || p[1].i - q[1].i; }).map(function (p) { return p[1]; });
      S.rows = a.concat(b); S.rows.forEach(function (r, i) { if (r.f && r.i !== i) Object.keys(r.f).forEach(function (k) { r.f[k] = C.shift(r.f[k], i - r.i, 0); }); });
    }); hold();
  }
  function fbar() { S.fbar = !S.fbar; if (!S.fbar) S.all.forEach(function (c) { c.fl = null; }); draw(); hold(); }
  function hide(rows, on) { var g = ranges(); if (on) { if (rows) g.forEach(function (z) { for (var y = z.y0; y <= z.y1; y++) S.vis[y].hid = true; }); else { var n = {}; g.forEach(function (z) { for (var x = z.x0; x <= z.x1; x++) n[x] = 1; }); if (Object.keys(n).length >= S.cols.length) return; S.cols.forEach(function (c, i) { if (n[i]) c.hid = true; }); } } else if (rows) S.rows.forEach(function (r) { r.hid = false; }); else S.all.forEach(function (c) { c.hid = false; }); draw(); hold(); }
  function autofit(x) { var c = S.cols[x], k = document.createElement('canvas').getContext('2d'), w = 40; k.font = getComputedStyle(T.querySelector('tbody td')).font; S.vis.forEach(function (r) { w = Math.max(w, k.measureText(show(c, r.v[c.k])).width + 16); }); c.w = Math.min(600, Math.ceil(w)); }
  /** menu = [[text, keys, function] or null for a line] */
  function menu(l, x, y) { MN.textContent = ''; l.forEach(function (m) { if (!m) { MN.appendChild(el('hr')); return; } var b = el('button', '', m[0]); b.type = 'button'; if (m[1]) b.appendChild(el('kbd', '', m[1])); b.onclick = function () { MN.hidden = true; hold(); m[2](); }; MN.appendChild(b); }); float(x, y); var f = MN.querySelector('button'); if (f) f.focus({preventScroll: true}); }
  function float(x, y) { MN.hidden = false; MN.style.left = Math.max(4, Math.min(x, innerWidth - MN.offsetWidth - 6)) + 'px'; MN.style.top = Math.max(4, Math.min(y, innerHeight - MN.offsetHeight - 6)) + 'px'; }
  function ctx(x, y) {
    var c = S.cols[S.a[1]], r = S.vis[S.a[0]]; menu([[L.cut, 'Ctrl+X', function () { fire(true); }], [L.copy, 'Ctrl+C', function () { fire(false); }], [L.paste, 'Ctrl+V', function () { pasteBtn(false); }], [L.paste_v, 'Ctrl+Shift+V', function () { pasteBtn(true); }], null, [L.ins, 'Ctrl++', insRow], [L.del, 'Ctrl+−', delRow], [L.clear, 'Delete', clear], [L.clear_f, '', function () { put([], each(function (r, c) { return [r, c.k, null]; })); }], null,
      [L.az, '', function () { sort(c, 1); }], [L.za, '', function () { sort(c, -1); }], [L.f_this, '', function () { S.fbar = true; c.fl = {}; c.fl[show(c, r.v[c.k])] = 1; draw(); hold(); }], null, [L.hide_r, 'Ctrl+9', function () { hide(true, true); }], [L.show_r, 'Ctrl+Shift+9', function () { hide(true, false); }], [L.hide_c, 'Ctrl+0', function () { hide(false, true); }], [L.show_c, '', function () { hide(false, false); }]], x, y);
  }
  function fMenu(c, b) {
    var seen = {}, vals = []; S.rows.forEach(function (r) { if (!r.id && !used(r, S)) return; var s = show(c, r.v[c.k]); if (!seen[s]) { seen[s] = 1; vals.push(s); } }); vals.sort(function (p, q) { return p === '' ? 1 : q === '' ? -1 : p.localeCompare(q, undefined, {numeric: true}); });
    var done = function (f) { return function () { MN.hidden = true; f(); hold(); }; }, btn = function (t, f, cls) { var e = el('button', cls || '', t); e.type = 'button'; e.onclick = f; return e; }; MN.textContent = ''; MN.appendChild(btn(L.az, done(function () { sort(c, 1); }))); MN.appendChild(btn(L.za, done(function () { sort(c, -1); }))); MN.appendChild(el('hr')); MN.appendChild(btn(L.f_off, done(function () { c.fl = null; draw(); }))); MN.appendChild(el('hr'));
    var q = el('input'), box = el('div', 'xg-fv'), all = el('label'), ac = el('input'), list = []; q.type = 'search'; q.placeholder = L.find; ac.type = 'checkbox'; all.appendChild(ac); all.appendChild(el('span', '', L.f_all)); box.appendChild(all);
    vals.slice(0, 2000).forEach(function (v) { var l = el('label'), i = el('input'); i.type = 'checkbox'; i.checked = !c.fl || !!c.fl[v]; l.appendChild(i); l.appendChild(el('span', '', v === '' ? L.f_blank : v)); box.appendChild(l); list.push([v, i, l]); i.onchange = sync1; });
    function sync1() { ac.checked = list.every(function (e) { return e[2].hidden || e[1].checked; }); } sync1(); ac.onchange = function () { list.forEach(function (e) { if (!e[2].hidden) e[1].checked = ac.checked; }); }; q.oninput = function () { var s = q.value.trim().toLowerCase(); list.forEach(function (e) { e[2].hidden = !!s && e[0].toLowerCase().indexOf(s) < 0; if (s) e[1].checked = !e[2].hidden; }); if (!s) list.forEach(function (e) { e[1].checked = true; }); sync1(); };
    var ok = done(function () { var n = {}, k = 0; list.forEach(function (e) { if (e[1].checked) { n[e[0]] = 1; k++; } }); if (!k) return; c.fl = k === list.length ? null : n; S.a = [0, c.x]; S.b = S.a; draw(); W.scrollTop = 0; }); q.onkeydown = function (e) { if (e.key === 'Enter') { e.preventDefault(); ok(); } }; MN.appendChild(q); MN.appendChild(box); MN.appendChild(btn('OK', ok, 'xg-ok')); float(b.left, b.bottom + 2); q.focus({preventScroll: true});
  }
  MN.addEventListener('keydown', function (e) { if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); MN.hidden = true; hold(); } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { var l = [].slice.call(MN.querySelectorAll('button,input')).filter(function (x) { return x.offsetParent; }), i = l.indexOf(document.activeElement); e.preventDefault(); if (l.length) l[(i + (e.key === 'ArrowDown' ? 1 : -1) + l.length) % l.length].focus(); } });

  /* ---------- find and replace ---------- */
  function finder(rep) { commit(); FD.hidden = false; FD.classList.toggle('rep', !!rep); $('xgFq').focus(); $('xgFq').select(); }
  function test() { var q = $('xgFq').value, mc = $('xgFm').checked, wh = $('xgFw').checked; if (!mc) q = q.toLowerCase(); return q === '' ? null : function (s) { if (!mc) s = s.toLowerCase(); return wh ? s === q : s.indexOf(q) > -1; }; }
  function find(d) { var t = test(); if (!t) return false; var w = S.cols.length, n = S.vis.length * w, p = S.a[0] * w + S.a[1]; for (var i = 1; i <= n; i++) { var j = ((p + d * i) % n + n) % n, y = Math.floor(j / w), x = j % w; if (t(src(S.vis[y], S.cols[x]))) { free(); S.a = S.b = [y, x]; reveal(y, x); select(); $('xgFs').textContent = letter(S.cols[x].n) + (S.vis[y].i + 2); return true; } } $('xgFs').textContent = L.f_none; return false; }
  function swap(s) { var q = $('xgFq').value, w = $('xgFr').value; return $('xgFw').checked ? w : s.replace(new RegExp(q.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), $('xgFm').checked ? 'g' : 'gi'), function () { return w; }); }
  $('xgFn').onclick = function () { find(1); }; $('xgFp').onclick = function () { find(-1); }; $('xgFx1').onclick = function () { FD.hidden = true; hold(); };
  $('xgF1').onclick = function () { var t = test(), r = S.vis[S.a[0]], c = S.cols[S.a[1]]; if (!t) return; if (t(src(r, c))) put([[r, c, swap(src(r, c))]]); find(1); };
  $('xgFa').onclick = function () { var t = test(), l = [], fn = function (r, c) { if (t(src(r, c)) && !locked(r, c)) l.push([r, c, swap(src(r, c))]); }; if (!t) return; if (multi()) each(fn); else S.vis.forEach(function (r) { S.cols.forEach(function (c) { fn(r, c); }); }); put(l); $('xgFs').textContent = tr(L.f_done, {n: l.length}); };
  FD.addEventListener('keydown', function (e) { if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); FD.hidden = true; hold(); } else if (e.key === 'Enter' && e.target.tagName === 'INPUT') { e.preventDefault(); find(e.shiftKey ? -1 : 1); } });

  /* ---------- typing ---------- */
  var ed = false, caret = false, mark = -1, tab = null, pt = null;   // caret: F2 = the arrows move inside the text; pt: a cell is being chosen for a formula
  /** Enter after some Tabs goes back to the column where the first Tab was pressed, as in Excel */
  function back(k, x, to) { if (k === 'Tab') { if (tab === null) tab = x; } else if (k === 'Enter' && tab !== null) { to = tab; tab = null; } else tab = null; return to; }
  function edit(start, car, text) {
    var r = S.vis[S.a[0]], c = S.cols[S.a[1]]; if (!r || saving) return false; if (locked(r, c)) { say(L.e_cat_fix); I.value = ''; return false; } if (multi() && !S.fix) { S.fix = ranges(); S.ar = S.fix.length - 1; } if (touch && document.activeElement !== I) I.focus({preventScroll: true});
    ed = true; caret = !!car; pt = null; if (CP) ants(true); I.classList.add('on'); if (car || text !== undefined) { I.value = text !== undefined ? text : src(r, c); I.setSelectionRange(I.value.length, I.value.length); } select(); FX.value = I.value; if (c.kind === 'yn' || c.kind === 'cat') list(I.value && !car ? I.value : ''); stat(); return true;
  }
  function stop() { ed = false; pt = null; I.classList.remove('on'); I.value = ''; P.hidden = true; mark = -1; }
  function commit() { if (!ed) { P.hidden = true; return; } var v = I.value, r = S.vis[S.a[0]], c = S.cols[S.a[1]]; stop(); put([[r, c, v]]); select(); stat(); }
  function commitAll() { var v = I.value, r0 = S.vis[S.a[0]], c0 = S.cols[S.a[1]]; stop(); put(each(function (r, c) { return [r, c, /^=./.test(v) ? C.shift(v, r.i - r0.i, c.n - c0.n) : v]; })); select(); stat(); }
  function cancel() { stop(); select(); stat(); }
  function list(q) {
    var c = S.cols[S.a[1]], r = S.vis[S.a[0]], l = q.toLowerCase(), o = opts(c).filter(function (x) { return x[1].toLowerCase().indexOf(l) === 0; }); P.textContent = ''; if (!o.length) o = opts(c); mark = -1;
    o.forEach(function (x, i) { var e = el('li', '', x[1]); if (x[0] === (q ? o[0][0] : r.v[c.k])) { e.className = 'on'; mark = i; } e.addEventListener('pointerdown', function (ev) { ev.preventDefault(); stop(); put([[r, c, x[1]]]); select(); stat(); hold(); }); P.appendChild(e); }); P.hidden = false; place();
  }
  function step(d) { var l = P.children; if (!l.length) return; if (mark > -1) l[mark].className = ''; mark = (mark + d + l.length) % l.length; l[mark].className = 'on'; l[mark].scrollIntoView({block: 'nearest'}); I.value = l[mark].textContent; FX.value = I.value; }
  /* a formula: click cells or use the arrows to put their names in */
  function canPoint() { if (!ed || I.value[0] !== '=') return false; var p = I.selectionStart; if (pt && p === pt.s + pt.l) return true; pt = null; return /[=+\-*\/^&<>(,;:]\s*$/.test(I.value.slice(0, p)); }
  function point(a, b) { var n = function (p) { return letter(S.cols[p[1]].n) + (S.vis[p[0]].i + 2); }, g = rect(a, b), t = n([g.y0, g.x0]) + (g.y0 === g.y1 && g.x0 === g.x1 ? '' : ':' + n([g.y1, g.x1])), s = pt ? pt.s : I.selectionStart, e = pt ? pt.s + pt.l : I.selectionStart; I.value = I.value.slice(0, s) + t + I.value.slice(e); pt = {s: s, l: t.length, a: a, b: b}; I.setSelectionRange(s + t.length, s + t.length); FX.value = I.value; reveal(b[0], b[1]); place(); }
  function dollar() { var p = I.selectionStart, re = /\$?[A-Z]{1,2}\$?\d+/gi, m; while ((m = re.exec(I.value))) if (p >= m.index && p <= m.index + m[0].length) { var q = /^(\$?)([A-Z]+)(\$?)(\d+)$/i.exec(m[0]), k = (q[1] ? 1 : 0) + (q[3] ? 2 : 0), n = {0: ['$', '$'], 3: ['', '$'], 2: ['$', ''], 1: ['', '']}[k], t = n[0] + q[2].toUpperCase() + n[1] + q[4]; I.value = I.value.slice(0, m.index) + t + I.value.slice(m.index + m[0].length); I.setSelectionRange(m.index + t.length, m.index + t.length); pt = null; FX.value = I.value; return; } }
  I.addEventListener('input', function (e) {
    if (saving) { I.value = ''; return; } if (!ed) { var v = I.value; if (!edit(true)) return; I.value = v; } pt = null; var c = S.cols[S.a[1]];
    if (c.k === 'name' && !caret && !e.isComposing && e.inputType === 'insertText' && I.selectionStart === I.value.length && I.value.trim()) { var l = I.value.toLowerCase(), hit = {}; S.rows.forEach(function (r) { var n = r.v.name; if (n.length > l.length && n.toLowerCase().indexOf(l) === 0) hit[n] = 1; }); hit = Object.keys(hit); if (hit.length === 1) { var n0 = I.value.length; I.value += hit[0].slice(n0); I.setSelectionRange(n0, I.value.length); } }   // completes a name that is already in the column
    FX.value = I.value; if (c.kind === 'yn' || c.kind === 'cat') list(I.value); place();
  });
  I.addEventListener('compositionstart', function () { if (!ed) edit(true); });
  function full1(y, x) { var r = S.vis[y], c = S.cols[x]; return !!r && !!c && r.v[c.k] !== ''; }
  /** Ctrl + arrow: the end of the filled block, or the next filled cell */
  function jump(y, x, dy, dx) { var H = S.vis.length - 1, M = S.cols.length - 1, inn = function (a, b) { return a >= 0 && b >= 0 && a <= H && b <= M; }; if (!inn(y + dy, x + dx)) return [y, x]; if (full1(y, x) && full1(y + dy, x + dx)) { while (inn(y + dy, x + dx) && full1(y + dy, x + dx)) { y += dy; x += dx; } return [y, x]; } do { y += dy; x += dx; } while (inn(y + dy, x + dx) && !full1(y, x)); return [y, x]; }
  function edge() { for (var i = S.vis.length - 1; i > 0; i--) if (S.vis[i].id || used(S.vis[i], S)) return i; return 0; }
  function sumUp() { var y = S.a[0], x = S.a[1], c = S.cols[x], y0 = y; while (y0 > 0 && isNum(c) && full1(y0 - 1, x)) y0--; if (y0 < y) return edit(false, false, '=SUM(' + letter(c.n) + (S.vis[y0].i + 2) + ':' + letter(c.n) + (S.vis[y - 1].i + 2) + ')'); var x0 = x; while (x0 > 0 && isNum(S.cols[x0 - 1]) && full1(y, x0 - 1)) x0--; var n = S.vis[y].i + 2; edit(false, false, x0 < x ? '=SUM(' + letter(S.cols[x0].n) + n + ':' + letter(S.cols[x - 1].n) + n + ')' : '=SUM()'); if (x0 === x) I.setSelectionRange(5, 5); }
  function turn(d) { var i = sheets.indexOf(S) + d; if (sheets[i]) { commit(); open(sheets[i]); } }
  function goTo(s) { var m = /^\s*\$?([A-Z]{1,2})\$?(\d+)(?:\s*:\s*\$?([A-Z]{1,2})\$?(\d+))?\s*$/i.exec(s); if (!m) return false; var f = function (c, n) { c = S.all[C.colNo(c)]; var r = S.rows[Math.max(0, n - 2)]; return c && r && c.x > -1 && r.y > -1 ? [r.y, c.x] : null; }, a = f(m[1], +m[2]), b = m[3] ? f(m[3], +m[4]) : a; if (!a || !b) return false; free(); S.a = a; S.b = b; reveal(b[0], b[1]); reveal(a[0], a[1]); select(); return true; }
  I.addEventListener('keydown', function (e) {
    if (saving) { e.preventDefault(); return; } if (e.isComposing || e.keyCode === 229) return; var k = e.key, c = e.ctrlKey || e.metaKey, sh = e.shiftKey, alt = e.altKey, y = S.b[0], x = S.b[1], H = S.vis.length - 1, M = S.cols.length - 1, no = function () { e.preventDefault(); }, l = /^[a-z]$/i.test(k) ? k.toLowerCase() : /^Key[A-Z]$/.test(e.code) ? e.code[3].toLowerCase() : k, dg = /^Digit\d$/.test(e.code) ? e.code[5] : '';   // e.code: also with a Gujarati keyboard
    var AR = {ArrowDown: [1, 0], ArrowUp: [-1, 0], ArrowLeft: [0, -1], ArrowRight: [0, 1]}[k];
    if (c && !alt && l === 's' || k === 'F12') { no(); commit(); save(); return; } if (c && !alt && !sh && l === 'f' || sh && k === 'F5') { no(); finder(false); return; } if (c && !alt && !sh && l === 'h') { no(); finder(true); return; } if (k === 'F11') { no(); full(); return; } if (k === 'F1') { no(); $('xgHelp').open = true; if (box.classList.contains('full')) full(); $('xgHelp').scrollIntoView(); return; }
    if (c && !alt && (k === 'PageDown' || k === 'PageUp')) { no(); turn(k === 'PageDown' ? 1 : -1); return; }
    if (ed) {
      if (k === 'Escape') { no(); cancel(); return; } if (k === 'F2') { no(); caret = !caret; pt = null; place(); return; } if (k === 'F4') { no(); dollar(); return; } if (!P.hidden && !c && (k === 'ArrowDown' || k === 'ArrowUp')) { no(); step(k === 'ArrowDown' ? 1 : -1); return; }
      if (k === 'Enter' && c) { no(); commitAll(); return; } if (k === 'Enter' && alt) { no(); return; }
      if (AR && !caret && canPoint()) { no(); var p0 = pt ? pt.b : S.a, q = c ? jump(p0[0], p0[1], AR[0], AR[1]) : clamp([p0[0] + AR[0], p0[1] + AR[1]]); point(sh && pt ? pt.a : q, q); return; }
      if ((k === 'Enter' || k === 'Tab') && multi()) { no(); commit(); walk(sh ? -1 : 1, k === 'Enter'); return; }
      var mv = {Enter: [sh ? -1 : 1, 0], Tab: [0, sh ? -1 : 1]}[k] || (AR && !c && !sh && (!caret || !AR[1]) ? AR : null) || (!caret && {PageDown: [15, 0], PageUp: [-15, 0]}[k]); if (mv) { no(); y = S.a[0]; x = S.a[1]; commit(); go(y + mv[0], back(k, x, x + mv[1])); } return;
    }
    var ext = sh || extend, md = function (a, b) { no(); tab = null; if (endMode) { endMode = false; } go(a, b, ext); stat(); };
    if (AR && (c || endMode) && !alt) { var j = jump(y, x, AR[0], AR[1]); md(j[0], j[1]); return; }
    if (c && alt) { if (l === 'v') { no(); pasteBtn(true); } return; }
    if (c) {
      if (k === 'Home') { md(0, 0); return; } if (k === 'End') { md(edge(), M); return; } if (k === 'Backspace') { no(); reveal(S.a[0], S.a[1]); return; }
      if (k === 'Enter') { no(); return; } if (k === 'Tab') return;
      if (l === 'z') { no(); if (sh) redo(); else undo(); return; } if (l === 'y') { no(); redo(); return; } if (l === 'd') { no(); act(function () { fill(false); }); return; } if (l === 'r') { no(); act(function () { fill(true); }); return; }
      if (l === 'a' || k === '*' && !dg || dg === '8' && sh) { no(); free(); S.a = [0, 0]; S.b = l === 'a' && !(S.b[0] === edge() && S.b[1] === M) ? [edge(), M] : [H, M]; select(); return; }
      if (k === ' ' || e.code === 'Space') { no(); var g = range(), a = S.a; free(); S.a = [0, g.x0]; S.b = [H, g.x1]; if (sh) { S.a = [0, 0]; S.b = [H, M]; } select(); return; }
      if (l === 'b' || dg === '2' && !sh) { no(); style('b'); return; } if (l === 'i' || dg === '3' && !sh) { no(); style('i'); return; } if (l === 'u' && !sh || dg === '4' && !sh) { no(); style('u'); return; } if (dg === '5' && !sh) { no(); style('s'); return; }
      if (l === 'g') { no(); NB.focus(); NB.select(); return; } if (l === 'l') { no(); fbar(); return; } if (l === 'p') return; if (l === 'v' && sh) { plainNext = true; setTimeout(function () { plainNext = false; }, 500); return; } if (l === 'k' || l === 'e' || l === 'o') { no(); return; }
      if (dg === '9') { no(); hide(true, !sh); return; } if (dg === '0') { no(); hide(false, !sh); return; } if (k === '`' || k === '~' || e.code === 'Backquote') { no(); showF = !showF; draw(); return; }
      if (k === '+' || k === '=' && !sh || e.code === 'NumpadAdd') { no(); insRow(); return; } if (k === '-' || e.code === 'NumpadSubtract') { no(); delRow(); return; } if (k === "'" || k === '"' || e.code === 'Quote') { no(); if (S.a[0] > 0) { var up = S.vis[S.a[0] - 1], uc = S.cols[S.a[1]]; edit(false, true, sh ? show(uc, up.v[uc.k]) : src(up, uc)); } return; }
      if (e.code === 'Semicolon' || k === ';' || k === ':') { no(); var d = new Date(), z = function (n) { return (n < 10 ? '0' : '') + n; }; edit(false, true, sh ? z(d.getHours()) + ':' + z(d.getMinutes()) : z(d.getDate()) + '-' + z(d.getMonth() + 1) + '-' + d.getFullYear()); return; }
      if (k === '.') { no(); var w = range(), cs = [[w.y0, w.x0], [w.y0, w.x1], [w.y1, w.x1], [w.y1, w.x0]], ci = 0; cs.forEach(function (p, i) { if (p[0] === S.a[0] && p[1] === S.a[1]) ci = i; }); free(); S.a = cs[(ci + 1) % 4]; S.b = cs[(ci + 3) % 4]; reveal(S.a[0], S.a[1]); select(); } return;
    }
    var pg = Math.max(1, Math.floor((W.clientHeight - T.tHead.offsetHeight) / 26) - 1), side = 1, sw = 0; if (alt) {
      if (k === 'ArrowDown') { no(); if (!DD.hidden) edit(false, true); return; } if (k === '=' || e.code === 'Equal') { no(); sumUp(); return; } if (k === 'PageDown' || k === 'PageUp') { var dr = k === 'PageDown' ? 1 : -1; for (var i = x; S.cols[i] && sw < W.clientWidth * .6; i += dr) { sw += S.cols[i].w; side = Math.abs(i - x) + 1; } md(y, x + dr * side); return; } if (k === 'Backspace') { no(); undo(); return; } if (AR) { no(); } return;
    }
    if (AR) { md(y + AR[0], x + AR[1]); return; } if (k === 'Home') { md(y, 0); return; } if (k === 'PageDown') { md(y + pg, x); return; } if (k === 'PageUp') { md(y - pg, x); return; } if (k === 'End') { no(); endMode = !endMode; stat(); return; }
    if (k === 'Enter' || k === 'Tab') { no(); extend = false; if (k === 'Enter' && CP && CP.on) { paste(null, false); ants(true); return; } var ds = sh ? -1 : 1; if (multi()) { walk(ds, k === 'Enter'); return; } if (k === 'Enter') go(S.a[0] + ds, back(k, S.a[1], S.a[1])); else { back(k, S.a[1], 0); x = S.a[1] + ds; y = S.a[0]; if (x > M && y < H) { x = 0; y++; } else if (x < 0 && y > 0) { x = M; y--; } go(y, x); } return; }
    if (sh && (k === ' ' || e.code === 'Space')) { no(); var gg = range(); free(); S.a = [gg.y0, 0]; S.b = [gg.y1, M]; select(); return; }
    if (k === 'F2') { no(); edit(false, true); } else if (k === 'F4') { no(); if (sh) find(1); else if (again) again(); } else if (k === 'F5') { no(); NB.focus(); NB.select(); } else if (k === 'F8') { no(); extend = !extend; stat(); } else if (k === 'F9') { no(); recalc(); select(); }
    else if (k === 'Delete' && !sh) { no(); act(clear); } else if (k === 'Backspace') { no(); if (sh) { free(); S.b = S.a.slice(); select(); } else edit(false, false, ''); } else if (k === 'ContextMenu' || sh && k === 'F10') { no(); var b = cell(S.a[0], S.a[1]).getBoundingClientRect(); ctx(b.left + 20, b.bottom); }
    else if (k === 'Escape') { if (extend || endMode) { extend = endMode = false; stat(); } else if (CP && CP.on) ants(true); }
  });
  var plainNext = false;
  I.addEventListener('copy', function (e) { if (ed) return; e.preventDefault(); var t = copy(false); if (t !== null) e.clipboardData.setData('text/plain', t); });
  I.addEventListener('cut', function (e) { if (ed) return; e.preventDefault(); var t = copy(true); if (t !== null) e.clipboardData.setData('text/plain', t); });
  I.addEventListener('paste', function (e) { if (ed) return; e.preventDefault(); if (saving) return; paste(e.clipboardData.getData('text/plain'), plainNext); plainNext = false; });
  FX.addEventListener('focus', function () { if (ed) { var v = I.value; stop(); FX.dataset.was = src(S.vis[S.a[0]], S.cols[S.a[1]]); FX.value = v; } else FX.dataset.was = FX.value; stat(L.edit); }); FX.addEventListener('blur', function () { fxEnd(); }); function fxEnd() { if (FX.value !== FX.dataset.was) { FX.dataset.was = FX.value; put([[S.vis[S.a[0]], S.cols[S.a[1]], FX.value]]); } stat(); }
  FX.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === 'Tab') { e.preventDefault(); fxEnd(); if (e.key === 'Enter') go(S.a[0] + (e.shiftKey ? -1 : 1), S.a[1]); else go(S.a[0], S.a[1] + (e.shiftKey ? -1 : 1)); if (touch) FX.blur(); } else if (e.key === 'Escape') { FX.value = FX.dataset.was; FX.blur(); hold(); } else if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') { e.preventDefault(); fxEnd(); save(); } });
  NB.addEventListener('focus', function () { commit(); NB.select(); }); NB.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); var ok = goTo(NB.value); NB.blur(); select(); hold(); if (!ok) say(L.e_ref); } else if (e.key === 'Escape') { e.preventDefault(); NB.blur(); select(); hold(); } });

  /* ---------- mouse and finger ---------- */
  function at(e) { var n = document.elementFromPoint(e.clientX, e.clientY), d = n && n.closest('#xgT td,#xgT th'); if (!d) return null; return {y: d.parentNode.parentNode === T.tBodies[0] ? d.parentNode.sectionRowIndex : -1, x: d.cellIndex - 1, d: d}; }
  function corner(e, p) { var gs = ranges(), g = gs[0]; if (gs.length > 1 || p.y !== g.y1 || p.x !== g.x1 || p.y < 0) return false; var b = p.d.getBoundingClientRect(); return e.clientX > b.right - 9 && e.clientY > b.bottom - 9; }
  function frame(e, p) { var gs = ranges(), g = gs[0]; if (ed || gs.length > 1 || p.y < g.y0 || p.y > g.y1 || p.x < g.x0 || p.x > g.x1) return false; var b = p.d.getBoundingClientRect(); return p.y === g.y0 && e.clientY < b.top + 3 || p.y === g.y1 && e.clientY > b.bottom - 3 || p.x === g.x0 && e.clientX < b.left + 3 || p.x === g.x1 && e.clientX > b.right - 3; }
  var drag = null;
  T.addEventListener('pointerdown', function (e) {
    if (e.button || saving) return; var p = at(e); if (!p) return; if (e.pointerType === 'touch') return;   // a finger scrolls; a tap comes as click
    if (e.target.className === 'xg-rs') { e.preventDefault(); var c = S.cols[+e.target.parentNode.dataset.c]; drag = {rs: c, x0: e.clientX, w0: c.w}; T.setPointerCapture(e.pointerId); return; }
    e.preventDefault(); if (p.y > -1 && p.x > -1 && canPoint()) { point(e.shiftKey && pt ? pt.a : [p.y, p.x], [p.y, p.x]); drag = {pt: pt.a}; T.setPointerCapture(e.pointerId); return; }
    if (document.activeElement !== I && box.contains(document.activeElement)) document.activeElement.blur(); commit(); p = at(e); if (!p) return;
    if (p.x > -1 && corner(e, p)) drag = {fill: range(), to: null}; else if (p.y > -1 && p.x > -1 && frame(e, p) && !e.shiftKey && !(e.ctrlKey && !multi())) drag = {mv: range(), p: p, to: null}; else { pick(p, e.shiftKey, e.ctrlKey || e.metaKey); drag = {sel: p}; } T.setPointerCapture(e.pointerId);
  });
  function pick(p, ext, add) { tab = null; extend = endMode = false; if (add) { if (S.fix) { S.more = S.fix; S.fix = null; } else S.more = ranges(); } else if (!ext) free(); else if (S.fix) S.fix = null; var H = S.vis.length - 1, M = S.cols.length - 1; if (p.y < 0 && p.x < 0) { free(); S.a = [0, 0]; S.b = [H, M]; } else if (p.y < 0) { if (!ext) S.a = [0, p.x]; else S.a = [0, S.a[1]]; S.b = [H, p.x]; } else if (p.x < 0) { if (!ext) S.a = [p.y, 0]; else S.a = [S.a[0], 0]; S.b = [p.y, M]; } else { if (!ext) S.a = [p.y, p.x]; S.b = [p.y, p.x]; } select(); hold(); stat(); }
  T.addEventListener('pointermove', function (e) {
    if (!drag) { if (e.pointerType === 'touch' || e.buttons) return; var h = at(e); T.style.cursor = h && h.x > -1 && h.y > -1 && !corner(e, h) && frame(e, h) ? 'move' : ''; [].forEach.call(T.querySelectorAll('.xg-mc'), function (d) { d.classList.remove('xg-mc'); }); if (T.style.cursor) h.d.classList.add('xg-mc'); return; } if (drag.rs) { drag.rs.w = Math.max(40, drag.w0 + e.clientX - drag.x0); return void wid(); }
    var w = W.getBoundingClientRect(); if (e.clientY > w.bottom - 20) W.scrollTop += 20; else if (e.clientY < w.top + T.tHead.offsetHeight) W.scrollTop -= 20; if (e.clientX > w.right - 20) W.scrollLeft += 20; else if (e.clientX < w.left + 50) W.scrollLeft -= 20;
    var p = at(e); if (!p) return;
    if (drag.pt) { if (p.y > -1 && p.x > -1) point(drag.pt, [p.y, p.x]); } else if (drag.sel) { S.b = clamp([drag.sel.y < 0 ? S.vis.length - 1 : p.y, drag.sel.x < 0 ? S.cols.length - 1 : p.x]); select(); }
    else if (p.y > -1 && p.x > -1 && drag.mv) { var m = drag.mv, y0 = Math.max(0, m.y0 + p.y - drag.p.y), x0 = Math.max(0, m.x0 + p.x - drag.p.x); drag.to = {y0: y0, x0: x0, y1: Math.min(S.vis.length - 1, y0 + m.y1 - m.y0), x1: Math.min(S.cols.length - 1, x0 + m.x1 - m.x0)}; select(drag.to); }
    else if (p.y > -1 && p.x > -1) { var g = drag.fill, dy = p.y > g.y1 ? p.y - g.y1 : p.y < g.y0 ? g.y0 - p.y : 0, dx = p.x > g.x1 ? p.x - g.x1 : p.x < g.x0 ? g.x0 - p.x : 0, n = {y0: g.y0, y1: g.y1, x0: g.x0, x1: g.x1}; if (dy >= dx) { n.y0 = Math.min(g.y0, p.y); n.y1 = Math.max(g.y1, p.y); } else { n.x0 = Math.min(g.x0, p.x); n.x1 = Math.max(g.x1, p.x); } drag.to = dy || dx ? n : null; select(n); }
  });
  function wid() { var w = 46, c = T.querySelectorAll('col'); S.cols.forEach(function (x, i) { c[i + 1].style.width = x.w + 'px'; w += x.w; }); T.style.width = w + 'px'; }
  T.addEventListener('pointerup', function (e) { var d = drag; drag = null; if (!d) return; if (d.rs) { if (d.rs.w !== d.w0) draw(); hold(); return; } if (d.pt) return; if (d.fill && d.to) fillTo(d.fill, d.to, e.ctrlKey || e.metaKey); else if (d.mv) { if (d.to && (d.to.y0 !== d.mv.y0 || d.to.x0 !== d.mv.x0)) { var g = grab(); if (g) move(g, S.vis[d.to.y0], S.cols[d.to.x0], e.ctrlKey || e.metaKey); } else pick(d.p, false, false); } select(); hold(); });
  T.addEventListener('pointercancel', function () { drag = null; select(); });
  T.addEventListener('click', function (e) { if (e.pointerType !== 'touch' || saving) return; var p = at(e); if (!p) return; if (p.y > -1 && p.x > -1 && canPoint()) { point([p.y, p.x], [p.y, p.x]); return; } var same = p.y === S.a[0] && p.x === S.a[1] && !ed; commit(); pick(p, false); if (same && p.y > -1 && p.x > -1) edit(false, true); });   // phone: the second tap opens the cell
  T.addEventListener('dblclick', function (e) {
    var h = document.elementFromPoint(e.clientX, e.clientY); if (h && h.className === 'xg-rs') { var x = +h.parentNode.dataset.c, g = range(); if (g.y0 === 0 && g.y1 === S.vis.length - 1 && x >= g.x0 && x <= g.x1) for (var i = g.x0; i <= g.x1; i++) autofit(i); else autofit(x); draw(); hold(); return; }
    var p = at(e); if (!p || p.y < 0 || p.x < 0 || ed) return; if (corner(e, p)) { var r = range(), n = edge(); if (n > r.y1) fillTo(r, {y0: r.y0, y1: n, x0: r.x0, x1: r.x1}, e.ctrlKey); return; } edit(false, true);
  });
  T.addEventListener('contextmenu', function (e) { var p = at(e); if (!p || ed || e.pointerType === 'touch') return; e.preventDefault(); var hit = ranges().some(function (g) { return (p.y < 0 ? g.y0 === 0 && g.y1 === S.vis.length - 1 : p.y >= g.y0 && p.y <= g.y1) && (p.x < 0 ? g.x0 === 0 && g.x1 === S.cols.length - 1 : p.x >= g.x0 && p.x <= g.x1); }); if (!hit) pick(p, false); ctx(e.clientX, e.clientY); });
  DD.addEventListener('pointerdown', function (e) { e.preventDefault(); if (!P.hidden) { cancel(); return; } var r = S.vis[S.a[0]]; if (r) { hold(); free(); S.b = S.a.slice(); list(''); } });
  W.addEventListener('scroll', place); var lastW = innerWidth; addEventListener('resize', function () { if (!ed && innerWidth !== lastW) { lastW = innerWidth; draw(); } else place(); });
  document.addEventListener('pointerdown', function (e) { if (!P.hidden && !e.target.closest('#xgP,#xgL,#xgT,#xgI')) { if (ed) commit(); else P.hidden = true; } if (!MN.hidden && !e.target.closest('#xgMn')) MN.hidden = true; }, true);
  I.addEventListener('blur', function (e) { if (ed && e.relatedTarget !== FX) commit(); else P.hidden = true; });

  /* ---------- buttons ---------- */
  function on(id, f) { $(id).addEventListener('pointerdown', function (e) { e.preventDefault(); }); $(id).addEventListener('click', function () { if (saving) return; commit(); f(); }); }
  function clip(f, soft) { if (navigator.clipboard && window.isSecureContext) f().catch(function () { if (!soft) say(L.clip); }); else if (!soft) say(L.clip); }
  function pasteBtn(plain) { if (navigator.clipboard && navigator.clipboard.readText && window.isSecureContext) navigator.clipboard.readText().then(function (t) { paste(t, plain); }, function () { if (CP) paste(null, plain); else say(L.clip); }); else if (CP) paste(null, plain); else say(L.clip); }
  on('xgU', undo); on('xgY', redo); on('xgF', function () { act(function () { fill(false); }); }); on('xgD', function () { act(clear); }); on('xgSave', save); on('xgX', full); on('xgCut', function () { fire(true); }); on('xgC', function () { fire(false); }); on('xgV', function () { pasteBtn(false); });
  on('xgBo', function () { style('b'); }); on('xgIt', function () { style('i'); }); on('xgUn', function () { style('u'); }); on('xgSu', sumUp); on('xgAz', function () { sort(S.cols[S.a[1]], 1); }); on('xgZa', function () { sort(S.cols[S.a[1]], -1); }); on('xgFil', fbar); on('xgFi', function () { finder(true); });
  $('xgCb').addEventListener('change', function () { style('f', this.value); hold(); }); $('xgCt').addEventListener('change', function () { style('c', this.value); hold(); });
  on('xgA', function () { if (S.on) { S.q = S.cat = Q.value = ''; S.all.forEach(function (c) { c.fl = null; }); draw(); } var y = edge() + 1; if (y > S.vis.length - 3) { blanks(S, EXTRA); draw(); } go(y, 0); }); on('xgR', function () { sync(true); });
  /** full screen: here Chrome / Edge also give Ctrl+Page Up / Down and Esc to the table */
  function full() { var f = !box.classList.contains('full'); cls(f); if (f && box.requestFullscreen) box.requestFullscreen().then(function () { if (navigator.keyboard && navigator.keyboard.lock) navigator.keyboard.lock(['PageUp', 'PageDown', 'Escape']).catch(function () {}); }).catch(function () {}); else if (!f && document.fullscreenElement) document.exitFullscreen(); hold(); }
  function cls(f) { box.classList.toggle('full', f); document.documentElement.classList.toggle('xg-lock', f); place(); } document.addEventListener('fullscreenchange', function () { if (!document.fullscreenElement) cls(false); hold(); });
  Q.addEventListener('input', function () { commit(); S.q = Q.value; S.a = S.b = [0, 0]; draw(); W.scrollTop = 0; }); K.addEventListener('change', function () { S.cat = K.value; S.a = S.b = [0, 0]; draw(); W.scrollTop = 0; hold(); }); Q.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === 'ArrowDown') { e.preventDefault(); hold(); } });
  document.addEventListener('keydown', function (e) { if ((e.ctrlKey || e.metaKey) && !e.altKey && !e.defaultPrevented && (e.key.toLowerCase() === 's' || e.code === 'KeyS')) { e.preventDefault(); commit(); save(); } });
  var sayT; function say(m) { stat(m); clearTimeout(sayT); sayT = setTimeout(function () { stat(); }, 6000); }

  /* ---------- mistakes ---------- */
  function problems(head) {
    var E = $('xgE'), n = 0, l = []; E.textContent = ''; sheets.forEach(function (s) { s.rows.forEach(function (r) { Object.keys(r.bad).forEach(function (k) { n++; if (l.length < 30) l.push([s, r, k, r.bad[k]]); }); Object.keys(r.mv).forEach(function (k) { if (dirty(r, k) && l.length < 30) { var c = s.all.filter(function (c) { return c.k === k; })[0]; l.push([s, r, k, within(s, function () { return tr(L.moved, {v: show(c, r.mv[k]) || '—'}); })]); } }); }); });
    E.hidden = !l.length && !head; if (E.hidden) return; E.appendChild(el('b', '', head || (n ? tr(L.err_n, {n: n}) : L.moved_n)));
    l.forEach(function (x) { var c = x[0].all.filter(function (c) { return c.k === x[2]; })[0], a = el('button', '', (sheets.length > 1 ? x[0].title + ' · ' : '') + (c ? letter(c.n) : '') + (x[1].i + 1 + HEAD) + ': ' + x[3]); a.type = 'button'; a.onclick = function () { commit(); x[0].q = x[0].cat = ''; x[0].all.forEach(function (z) { z.fl = null; }); x[1].hid = false; if (c) c.hid = false; if (S !== x[0]) open(x[0]); else { Q.value = ''; draw(); } go(x[1].y, c ? c.x : 0); }; E.appendChild(a); });
  }

  /* ---------- server ---------- */
  function call(url, o) { return fetch(url, o).then(function (r) { if (r.redirected || (r.headers.get('content-type') || '').indexOf('json') < 0) throw new Error(L.login); return r.json(); }, function () { throw new Error(L.net); }); }
  function save() {
    if (saving || !total()) return; var n = 0; sheets.forEach(function (s) { s.rows.forEach(function (r) { n += Object.keys(r.bad).filter(function (k) { return r.bad[k] && !(r.srv && r.srv[k] === r.bad[k]); }).length; }); }); if (n) { problems(); say(tr(L.err_n, {n: n})); return; }
    var body = {rid: '', sheets: {}}, sent = []; sheets.forEach(function (s) { var ch = {}, nw = {}, any = false; s.rows.forEach(function (r) { if (!r.id) { if (used(r, s)) { nw[r.key] = Object.assign({}, r.v); any = true; sent.push([s, r, Object.assign({}, r.v)]); } return; } var c = {}, a = false; s.all.forEach(function (x) { if (dirty(r, x.k)) { c[x.k] = [r.o[x.k], r.v[x.k]]; a = any = true; } }); if (a) { ch[r.id] = c; sent.push([s, r, Object.assign({}, r.v)]); } }); if (any) body.sheets[s.eid] = {change: ch, new: nw}; });
    var key = JSON.stringify(body.sheets); if (!save.last || save.last[0] !== key) save.last = [key, Date.now().toString(36) + Math.random().toString(36).slice(2, 10)]; body.rid = save.last[1];   // the same press sent again (lost answer) is saved only once
    saving = true; box.classList.add('busy'); stat(); var done = function () { saving = false; box.classList.remove('busy'); };
    call(X.url, {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': X.csrf}, body: JSON.stringify(body)}).then(function (j) {
      if (j.ok) { save.last = null; return call(X.url + '?data=1', {credentials: 'same-origin', cache: 'no-store'}).then(function (d) { done(); sent.forEach(function (e) { e[1].bad = {}; e[1].mv = {}; e[1].srv = null; e[1].o = e[2]; }); merge(d.sheets, sent.filter(function (e) { return !e[1].id; })); say(j.msg); }, function () { leaving = true; location.reload(); }); }
      done(); if (j.error) { problems(j.error); stat(); return; }
      sheets.forEach(function (s) { s.rows.forEach(function (r) { r.bad = {}; r.srv = null; }); var f = function (k) { return s.rows.filter(function (r) { return r.key === String(k); })[0]; }; (j.err && j.err[s.eid] || []).forEach(function (e) { var r = f(e[0]); if (r) { r.bad[e[1] || 'name'] = e[2]; (r.srv = r.srv || {})[e[1] || 'name'] = e[2]; } }); (j.moved && j.moved[s.eid] || []).forEach(function (m) { var r = f(m[0]); if (r) { r.o[m[1]] = m[2]; if (dirty(r, m[1])) r.mv[m[1]] = m[2]; } }); });
      draw(); problems(); stat(); var first = $('xgE').querySelector('button'); if (first) first.click();
    }).catch(function (e) { done(); problems(e.message); stat(); });
  }
  /** takes over the values of the server; cells changed here stay and are marked when the web has another value now. fresh = new rows that were just saved */
  function merge(list, fresh) {
    var any = false; list.forEach(function (d) {
      if (d.same) return; var s = sheets.filter(function (x) { return x.eid === d.eid; })[0]; if (!s) return; any = true; s.sig = d.sig; s.cats = d.cats; s.all = mkCols(d, s.all); s.cols = s.all.filter(function (c) { return !c.hid; }); var ks = s.all.map(function (c) { return c.k; }), turned = false, low = function (t) { return String(t).trim().toLowerCase(); };   // a new country = a new column
      var bi = ks.indexOf('barcode') + 1, by = {}; if (bi) d.rows.forEach(function (l) { by[low(l[bi])] = l[0]; }); (fresh || []).forEach(function (e) { if (e[0] !== s) return; var r = e[1], id = bi ? by[low(r.v.barcode)] : 0; if (id) { r.id = id; r.key = String(id); } else { s.rows.splice(s.rows.indexOf(r), 1); turned = true; } });
      var old = {}, now = {}, prev = 0, put1 = {}, out = []; s.rows.forEach(function (r) { ks.forEach(function (k) { if (r.v[k] === undefined) r.v[k] = r.o[k] = ''; }); if (r.id) old[r.id] = r; });
      d.rows.forEach(function (l) { var n = mkRow(s, l[0], l), r = old[l[0]]; now[l[0]] = 1; if (!r) { (put1[prev] = put1[prev] || []).push(n); turned = true; } else ks.forEach(function (k) { if (n.o[k] !== r.o[k]) { var t = dirty(r, k); r.o[k] = n.o[k]; if (t) r.mv[k] = n.o[k]; else { r.v[k] = n.o[k]; setF(r, k, ''); } } if (!dirty(r, k)) { delete r.mv[k]; if (!fOf(r, {k: k})) delete r.bad[k]; } }); if (r) prev = l[0]; });
      out = put1[0] || []; s.rows.forEach(function (r) { if (r.id && !now[r.id]) { turned = true; return; } out.push(r); if (r.id && put1[r.id]) out = out.concat(put1[r.id]); }); s.rows = out; renum(s); if (!out.length || used(out[out.length - 1], s)) blanks(s, EXTRA);
      if (turned) s.rows.forEach(function (r) { r.f = null; });   // rows came or went: formulas become their results
      s.undo = s.undo.filter(function (st) { if (st.s) return !turned; return (st.c || []).concat(st.m || []).every(function (x) { return s.rows.indexOf(x[0]) > -1 && ks.indexOf(x[1]) > -1; }); }); if (turned) s.undo.forEach(function (st) { (st.c || []).forEach(function (x) { x[6] = x[7] = ''; }); }); if (turned || !fresh) s.redo = []; if (CP && CP.sh === s && turned) CP = null; within(s, recalc); fmSave(s);
    });
    if (any) { var t = W.scrollTop, l = W.scrollLeft; draw(); W.scrollTop = t; W.scrollLeft = l; place(); } problems(); return any;
  }
  function busy() { return saving || ed || drag || !MN.hidden || document.activeElement === FX; }
  function sync(hand) {
    if (busy() || sync.on) return; sync.on = true;
    call(X.url + '?data=1' + sheets.map(function (s) { return '&s' + s.eid + '=' + s.sig; }).join(''), {credentials: 'same-origin', cache: 'no-store'}).then(function (j) { sync.on = false; if (busy()) return; var a = j.sheets.some(function (d) { return !d.same; }); if (a) merge(j.sheets); if (a || hand) say(L.fresh); }).catch(function (e) { sync.on = false; if (hand) say(e.message); });
  }
  setInterval(function () { if (document.visibilityState === 'visible') sync(); }, 30000); addEventListener('focus', function () { sync(); }); document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') sync(); });
  addEventListener('beforeunload', function (e) { if (!leaving && (total() || ed)) { e.preventDefault(); e.returnValue = ''; } });

  sheets = X.sheets.map(mkSheet); open(sheets.filter(function (s) { return s.eid === X.open; })[0] || sheets[0]);
})();
