/* Recipe page: search boxes that understand English and Gujarati typing ("sing bhajiya" finds સિંગભજીયા), the sub item rows and the checks before saving. */
(function () {
  'use strict';
  /* ---- sound key: Gujarati / Hindi letters and English typing become the same simple Latin text ---- */
  var CON = ['k','kh','g','gh','n','ch','chh','j','jh','n','t','th','d','dh','n','t','th','d','dh','n','n','p','f','b','bh','m','y','r','r','l','l','l','v','sh','sh','s','h'];   // U+0A95.. / U+0915..
  var VOW = {5:'a',6:'a',7:'i',8:'i',9:'u',10:'u',11:'ru',13:'e',14:'e',15:'e',16:'e',17:'o',18:'o',19:'o',20:'o'};
  var SGN = {0x3e:'a',0x3f:'i',0x40:'i',0x41:'u',0x42:'u',0x43:'ru',0x45:'e',0x46:'e',0x47:'e',0x48:'e',0x49:'o',0x4a:'o',0x4b:'o',0x4c:'o'};
  function latin(s) {
    var o = '', i, c, b, x, nx;
    s = String(s).normalize('NFD').replace(/[\u200c\u200d]/g, '');
    for (i = 0; i < s.length; i++) {
      c = s.charCodeAt(i); b = c >= 0x0a80 && c <= 0x0aff ? 0x0a80 : (c >= 0x0900 && c <= 0x097f ? 0x0900 : 0);
      if (!b) { o += s[i]; continue; }
      x = c - b;
      if (x >= 0x15 && x <= 0x39) {
        o += CON[x - 0x15]; nx = s.charCodeAt(i + 1) - b; if (nx === 0x3c) { i++; nx = s.charCodeAt(i + 1) - b; }
        if (nx === 0x4d) i++; else if (!SGN[nx] && ((nx >= 1 && nx <= 0x3c) || nx === 0x3d)) o += 'a';   // no 'a' at the end of a word: સિંગ = sing
      } else if ((x === 9 || x === 10) && /[ae]$/.test(o)) { o += 'v'; nx = s.charCodeAt(i + 1) - b; if (nx === 1 || nx === 2) i++; }   // પાઉં = pav
      else if (SGN[x]) o += SGN[x]; else if (VOW[x]) o += VOW[x]; else if (x === 1 || x === 2) o += 'n';
      else if (x >= 0x66 && x <= 0x6f) o += String(x - 0x66);
    }
    return o;
  }
  function sound(s) {
    return latin(s).toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '')
      .replace(/ph/g, 'f').replace(/w/g, 'v').replace(/z/g, 'j').replace(/x/g, 'ks').replace(/q/g, 'k').replace(/ck/g, 'k')
      .replace(/chh?/g, 'C').replace(/c(?=[eiy])/g, 's').replace(/c/g, 'k').replace(/([kgjtdbs])h/g, '$1').replace(/C/g, 'c')
      .replace(/ee/g, 'i').replace(/oo/g, 'u').replace(/ai|ay(?![aeiou])/g, 'e').replace(/au|ou/g, 'o').replace(/m(?=[pbf])/g, 'n')
      .replace(/[^a-z0-9]+/g, ' ').replace(/([a-z])\1+/g, '$1').trim();
  }
  function bones(s) { return s.replace(/[aeiouy ]/g, '').replace(/([a-z])\1+/g, '$1'); }
  function prep(r) { r.k = sound(r.name); r.j = r.k.replace(/ /g, ''); r.b = bones(r.k); r.w = r.k.split(' ').map(bones); r.n = r.name.toLowerCase(); r.c = r.code.toLowerCase(); return r; }
  /* 0 = no match; a higher number is shown first */
  function score(r, q) {
    if (!q.raw) return 1;
    if (r.c && r.c === q.raw) return 100;
    if (r.n.indexOf(q.raw) === 0) return 90;
    if (r.n.indexOf(q.raw) > 0) return 80;
    if (r.c && r.c.indexOf(q.raw) > -1) return 70;
    if (!q.words.length) return 0;
    if (r.j.indexOf(q.j) === 0) return 60;
    if (q.words.every(function (w) { return r.j.indexOf(w) > -1; })) return 50;
    if (q.words.every(function (w) { if (r.j.indexOf(w) > -1) return true; var b = bones(w); return b.length > 1 && r.w.some(function (x) { return x.indexOf(b) === 0; }); })) return 40;   // different vowels: "chocolate" = ચોકલેટ
    return q.b.length > 2 && r.b.indexOf(q.b) > -1 ? 30 : 0;
  }
  function query(text, k) { return {raw: text.trim().toLowerCase(), words: k ? k.split(' ') : [], j: k.replace(/ /g, ''), b: bones(k)}; }
  function find(list, text) {
    var qs = [query(text, sound(text))], soft = text.replace(/g(?=[eiy])/gi, 'j'); if (soft !== text) qs.push(query(text, sound(soft)));   // vegetable, orange: g sounds like j
    var hit = []; list.forEach(function (r, i) { var s = Math.max.apply(null, qs.map(function (q) { return score(r, q); })); if (s) hit.push([s, i, r]); });
    hit.sort(function (a, b) { return b[0] - a[0] || a[1] - b[1]; });
    return hit.map(function (h) { return h[2]; });
  }
  window.rcpFind = find; window.rcpPrep = prep;
  if (!window.RCP) return;

  var R = window.RCP, T = R.t, form = document.getElementById('rcpForm'), subs = document.getElementById('rcpSubs'), tpl = document.getElementById('rcpTpl'), err = document.getElementById('rcpErr'), has = document.getElementById('rcpHas'), uid = 0;
  R.items.forEach(prep); R.bom.forEach(prep);
  function byId(list, id) { for (var i = 0; i < list.length; i++) if (list[i].id === id) return list[i]; return null; }
  var auto = document.getElementById('rcpAuto'), total = document.getElementById('rcpTotal'), est = form.querySelector('[name=est_qty]'), snap = null;
  function r4(n) { return String(Math.round(n * 10000) / 10000); }
  function qOf(row) { return row.querySelector('[name="qty[]"]'); }
  function r3(n) { return (Math.round(n * 1000) / 1000).toFixed(3); }
  /* a recipe as a sheet: name, production (= main quantity), its items, total, estimated production */
  function sheet(box, name, prod, unit, rows, est) {
    var t = document.createElement('table'), by = {}, us = []; t.className = 'rcp-sheet';
    function line(a, b, c) { var r = t.insertRow(), x = r.insertCell(), y = r.insertCell(); x.textContent = a; y.textContent = b; if (c) r.className = c; }
    var h = t.createCaption(); h.textContent = name;
    if (prod) line(T.prod, r3(prod) + ' ' + unit, 'is-prod');
    rows.forEach(function (p) { line(p[0], r3(p[1]) + ' ' + p[2]); if (!(p[2] in by)) { by[p[2]] = 0; us.push(p[2]); } by[p[2]] += p[1]; });
    line(T.total, us.map(function (u) { return r3(by[u]) + ' ' + u; }).join(' + '), 'is-total');
    if (est) line(T.est, r3(est) + ' ' + unit, 'is-total');
    box.appendChild(t);
  }
  /* under a chosen recipe: its sheet for the typed quantity (the recipe itself does not change); below the form: the sheet of this item, every item added up */
  function draw2() {
    var sum = {}, order = [], n = 0, special = false, prod = 0, unit = '', aEst = 0, mainRow = form.querySelector('.is-main'), own = !!mainRow.querySelector('.rcp-pick').val, mix = false;
    form.querySelectorAll('.rcp-row').forEach(function (row) {
      var v = row.querySelector('.rcp-pick').val, q = parseFloat(qOf(row).value), o = row.querySelector('.rcp-open'); q = q > 0 ? q : 0; o.hidden = !(v && v.parts); o.textContent = '';
      if (!v) return; n++;
      var f = v.parts ? q / v.mq : 1, parts = v.parts ? v.parts.map(function (p) { return [p[0], p[1] * f, p[2]]; }) : [[v.name, q, v.unit]];
      if (v.parts) { special = true; var d = document.createElement('div'); d.textContent = T.qtyof.replace('{name}', v.mn) + '. ' + T.only; o.appendChild(d); sheet(o, v.name, q, v.unit, parts, v.est === null ? 0 : v.est * f); }
      aEst = aEst === null || !v.parts || v.est === null ? null : aEst + v.est * f;
      if (own ? row === mainRow : v.parts) { if (unit && unit !== v.unit) mix = true; unit = v.unit; prod += q; }
      parts.forEach(function (p) { var k = p[0] + '|' + p[2]; if (sum[k]) sum[k][1] += p[1]; else { sum[k] = p.slice(); order.push(k); } });
    });
    if (order.length < n) special = true;
    if (est) est.placeholder = aEst ? r4(aEst) : '';   // empty box: the estimated productions of the recipes added up
    total.hidden = !special; total.textContent = ''; if (!special) return;
    var it = form.querySelector('.rcp-item .rcp-pick').val, e = est ? parseFloat(est.value) : 0;
    sheet(total, T.all + (it ? ' · ' + it.name : ''), mix ? 0 : prod, unit, order.map(function (k) { return sum[k]; }), e > 0 ? e : aEst || 0);
  }
  /* the main quantity changes: every sub quantity (and the estimated production) changes in the same proportion. The values at the moment he enters the box are the base, so 10 -> 2 -> 25 stays exact. */
  function takeSnap() {
    var m = parseFloat(qOf(form.querySelector('.is-main')).value), a = [].map.call(subs.querySelectorAll('[name="qty[]"]'), function (i) { return i; }); if (est) a.push(est);
    snap = m > 0 ? {m: m, a: a.filter(function (i) { return parseFloat(i.value) > 0; }).map(function (i) { return [i, i.exact && r4(i.exact) === i.value ? i.exact : parseFloat(i.value)]; })} : {m: 0, a: []};
  }
  function scaleSubs() { var m = parseFloat(qOf(form.querySelector('.is-main')).value); if (!snap || !snap.m || !(m > 0) || !auto.checked) return; snap.a.forEach(function (x) { x[0].exact = x[1] * m / snap.m; x[0].value = r4(x[0].exact); }); }
  function taken(me) { var o = {}; form.querySelectorAll('.rcp-row').forEach(function (r) { var p = r.querySelector('.rcp-pick'); if (p !== me && p.val) o[p.val.id] = 1; }); return o; }

  function pick(box) {
    var inp = box.querySelector('.rcp-in'), hid = box.querySelector('[type=hidden]'), ul = box.querySelector('ul'), list = R[box.dataset.src], cur = [], at = -1;
    box.val = null; ul.id = 'rcpL' + (++uid); inp.setAttribute('aria-controls', ul.id);
    box.set = function (r) {
      box.val = r; hid.value = r ? r.id : ''; inp.value = r ? r.name + (box.dataset.src === 'items' && r.code ? ' · ' + r.code : '') : '';   // two pack sizes can have the same name: the number tells them apart
      box.classList.toggle('is-set', !!r);
      var u = box.parentNode.querySelector('.rcp-unit'); if (u) { u.textContent = r ? r.unit : ''; draw2(); }
      if (box.dataset.src === 'items' && R.form) { draw2(); var h = r && r.rid && r.rid !== R.form.id; has.hidden = !h; if (h) has.querySelector('a').href = R.edit + r.rid; }
      err.hidden = true;
    };
    function close() { ul.hidden = true; at = -1; inp.setAttribute('aria-expanded', 'false'); inp.removeAttribute('aria-activedescendant'); }
    function mark(n) { var li = ul.querySelectorAll('[role=option]'); if (!li.length) return; at = (n + li.length) % li.length; li.forEach(function (x, i) { x.classList.toggle('on', i === at); x.setAttribute('aria-selected', i === at ? 'true' : 'false'); }); inp.setAttribute('aria-activedescendant', li[at].id); li[at].scrollIntoView({block: 'nearest'}); }
    function draw(text) {
      var no = box.dataset.src === 'bom' && !R.multi ? taken(box) : {}; cur = find(list.filter(function (r) { return !no[r.id]; }), text);
      ul.textContent = '';
      cur.forEach(function (r, i) {
        var li = document.createElement('li'); li.setAttribute('role', 'option'); li.id = ul.id + '_' + i; li.dataset.i = i;
        var b = document.createElement('b'); b.textContent = r.name; if (r.parts) b.textContent = '📖 ' + r.name; li.appendChild(b);
        var s = document.createElement('small'); s.textContent = [r.code, r.sub, r.unit].filter(Boolean).join(' · ') + (r.rid ? ' · ✓ ' + T.has : ''); li.appendChild(s); ul.appendChild(li);
      });
      if (!cur.length) { var e = document.createElement('li'); e.className = 'rcp-none'; e.textContent = T.none; ul.appendChild(e); }
      ul.hidden = false; ul.scrollTop = 0; inp.setAttribute('aria-expanded', 'true'); at = -1; if (text.trim() && cur.length) mark(0);
    }
    function take(i) { if (!cur[i]) return; box.set(cur[i]); close(); var q = box.parentNode.querySelector('.rcp-qty input'); if (q) { if (cur[i].mq && (q.value === '' || q.value === q.filled)) { q.value = q.filled = r4(cur[i].mq); draw2(); } q.focus(); } }
    box.lock = function () { inp.readOnly = true; };
    inp.addEventListener('focus', function () { if (!inp.readOnly) { inp.select(); draw(''); } });
    inp.addEventListener('click', function () { if (!inp.readOnly && ul.hidden) draw(''); });
    inp.addEventListener('input', function () { var v = inp.value; if (box.val) { box.set(null); inp.value = v; } draw(v); });
    inp.addEventListener('keydown', function (e) {
      if (inp.readOnly) return;
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); if (ul.hidden) draw(box.val ? '' : inp.value); mark(e.key === 'ArrowDown' ? at + 1 : (at < 0 ? -1 : at - 1)); }
      else if (e.key === 'Enter') { e.preventDefault(); if (!ul.hidden && at > -1) take(at); }
      else if (e.key === 'Escape') close();
    });
    ul.addEventListener('mousedown', function (e) { e.preventDefault(); });   // keeps the cursor in the box while the list is used
    ul.addEventListener('click', function (e) { var li = e.target.closest('li[data-i]'); if (li) take(+li.dataset.i); });
    inp.addEventListener('blur', function () { close(); if (!box.val) inp.value = inp.value.trim(); });
  }
  function addSub(l) {
    var d = tpl.content.firstElementChild.cloneNode(true); subs.appendChild(d); pick(d.querySelector('.rcp-pick'));
    if (l) { d.querySelector('.rcp-pick').set(byId(R.bom, l.b)); d.querySelector('[name="qty[]"]').value = l.q; }
    return d;
  }
  form.querySelectorAll('.rcp-pick').forEach(pick);
  var item = form.querySelector('.rcp-item .rcp-pick'), main = form.querySelector('.is-main');
  if (R.form.item) item.set(byId(R.items, R.form.item));
  if (R.form.id) item.lock();
  R.form.lines.forEach(function (l, i) { if (i) { addSub(l); return; } main.querySelector('.rcp-pick').set(byId(R.bom, l.b)); main.querySelector('[name="qty[]"]').value = l.q; });
  if (!subs.children.length) addSub();
  document.getElementById('rcpAdd').addEventListener('click', function () { addSub().querySelector('.rcp-in').focus(); });
  subs.addEventListener('click', function (e) { var b = e.target.closest('.rcp-del'); if (!b) return; b.closest('.rcp-row').remove(); if (!subs.children.length) addSub(); draw2(); });
  var mq = qOf(main); mq.addEventListener('focus', takeSnap); mq.addEventListener('input', function () { scaleSubs(); }); auto.addEventListener('change', function () { snap = null; });
  form.addEventListener('input', function (e) { if (e.target.name === 'qty[]' || e.target === est) draw2(); }); draw2();
  form.addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target.name === 'qty[]') { e.preventDefault(); var r = e.target.closest('.rcp-row'), n = r === main ? subs.firstElementChild : r.nextElementSibling; (n || addSub()).querySelector('.rcp-in').focus(); } });   // Enter in a quantity goes to the next item
  form.addEventListener('submit', function (e) {
    var bad = null, seen = {}, mt = main.querySelector('.rcp-in'), noMain = R.multi && !main.querySelector('.rcp-pick').val && mt.value.trim() === '' && mq.value === '' && !mq.validity.badInput && [].some.call(subs.querySelectorAll('.rcp-pick'), function (p) { return p.val && p.val.parts; });   // made with other recipes: no own main item needed
    function no(m, el) { if (!bad) bad = [m, el]; }
    var ok = function (q) { return q.validity.valid && parseFloat(q.value) > 0; };
    if (!item.val) no(T.item, item.querySelector('.rcp-in')); else if (!has.hidden) no(has.firstChild.textContent, item.querySelector('.rcp-in'));
    form.querySelectorAll('.rcp-row').forEach(function (r) {
      var p = r.querySelector('.rcp-pick'), q = r.querySelector('[name="qty[]"]'), m = r === main, t = p.querySelector('.rcp-in');
      if (m && noMain) return;
      if (!m && !p.val && t.value === '' && q.value === '' && q.validity.valid) return;   // an empty sub row is ignored
      if (!p.val) no(m ? T.main : T.sub, t); else if (!R.multi && seen[p.val.id]) no(T.twice, t); else { seen[p.val.id] = 1; if (!ok(q)) no(m ? T.mainq : T.subq, q); }
    });
    if (bad) { e.preventDefault(); err.textContent = bad[0]; bad[1].focus(); err.hidden = false; return; }
    if (form.dataset.sent) { e.preventDefault(); return; } form.dataset.sent = '1';
  });
  window.addEventListener('pageshow', function () { delete form.dataset.sent; });
})();
