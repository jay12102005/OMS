/* Manufacture orders: search in the item list (English / Gujarati typing, rcpFind of recipe.js) and the + / - of the Manufacturer: the raw items follow the quantity. */
(function () {
  'use strict';
  var num = function (n) { return String(Math.round(n * 1000) / 1000); };
  document.querySelectorAll('.mf-order .mf-line').forEach(function (l) {
    var q = l.querySelector('input[type=number]');
    function draw() { var v = parseFloat(q.value); if (!(v >= 0)) v = 0; l.querySelectorAll('[data-per]').forEach(function (b) { var x = v * parseFloat(b.dataset.per); b.textContent = b.hasAttribute('data-fix') ? x.toFixed(3) : num(x); }); l.classList.toggle('is-zero', v === 0); }
    l.querySelectorAll('[data-d]').forEach(function (b) { b.addEventListener('click', function () { var v = (parseFloat(q.value) || 0) + parseFloat(b.dataset.d); q.value = num(Math.min(999999, Math.max(0, v))); draw(); }); });
    q.addEventListener('input', draw); q.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); }); draw();   // Enter does not accept the order by accident
  });
  /* Raw Material Godown Admin: + / - of the total that is sent; more than the stock = red, the server refuses it too */
  var send = document.getElementById('mfSend');
  if (send) {
    var tr = [].slice.call(send.querySelectorAll('.mf-send')), short = document.getElementById('mfShort');
    var mark = function () { var any = false; tr.forEach(function (r) { var bad = parseFloat(r.querySelector('input').value) > parseFloat(r.dataset.stock); r.classList.toggle('is-short', bad); any = any || bad; }); short.hidden = !any; };
    tr.forEach(function (r) { var q = r.querySelector('input'); r.querySelectorAll('[data-d]').forEach(function (b) { b.addEventListener('click', function () { q.value = num(Math.min(9999999, Math.max(0, (parseFloat(q.value) || 0) + parseFloat(b.dataset.d)))); mark(); }); }); q.addEventListener('input', mark); q.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); }); });
    send.querySelectorAll('[name=do]').forEach(function (b) { b.addEventListener('click', function (e) {   // Partial / Full accept of ONE item: say what is sent and what is not
      var r = b.closest('tr'), q = parseFloat(r.querySelector('input[type=number]').value) || 0, n = parseFloat(r.dataset.left) - q, u = ' ' + r.dataset.unit;
      var m = n > 0.0005 ? send.dataset[b.value.split(':')[0]] : send.dataset.all;
      var i = parseFloat(r.dataset.int), c = n > 0.0005 ? (b.value.indexOf('full') === 0 ? Math.min(n, i || 0) : 0) : (n < -0.0005 && !isNaN(i) ? -n : 0);   // the internal godown of the Manufacturer gives the rest / gets the extra
      if (c > 0) m += '\n' + (n > 0 ? send.dataset.from : send.dataset.into).replace('{n}', num(c) + u);
      if (!window.confirm(m.replace('{name}', r.dataset.name).replace('{a}', num(q) + u).replace('{b}', num(n) + u))) e.preventDefault();
    }); });
    mark();
  }
  /* Packaging Admin: packet size x packets per row, the sum and the difference (+ / - and %) to the Total of the sheet */
  document.querySelectorAll('.pk-line').forEach(function (l) {
    var b = l.querySelector('.pk-t tbody'), f = parseFloat(l.dataset.f), u = ' ' + l.dataset.unit, lo = l.querySelector('.pk-loose'), fx = function (n) { return lo && f === 1 ? num(n) : n.toFixed(3); };   // Direct packaging: the loose quantity is typed, the difference is counted from it
    function draw() {
      var all = 0, any = false, qty = lo ? parseFloat(lo.value) || 0 : parseFloat(l.dataset.qty); b.querySelectorAll('tr').forEach(function (r) { var i = r.querySelectorAll('input'), x = (parseFloat(i[0].value) || 0) * (parseFloat(i[1].value) || 0) / f; all += x; var s = r.querySelector('select'), on = i[0].value !== '' || i[1].value !== '' || s.value !== ''; i[0].required = i[1].required = s.required = on; any = any || on; r.querySelector('.pk-sum').textContent = fx(x) + u; });
      var lg = l.querySelector('.pk-lg'); if (lg) lg.textContent = qty > 0 ? '= ' + num(qty * 1000) + ' g' : '';
      var d = Math.round((all - qty) * 1000) / 1000, c = l.querySelector('.pk-diff');
      l.querySelector('.pk-all').textContent = fx(all) + u; if (lo) { lo.required = any; if (!(qty > 0)) { c.textContent = '—'; c.className = 'pk-diff'; return; } }
      c.textContent = (d > 0 ? '+' : d < 0 ? '−' : '') + fx(Math.abs(d)) + u.replace(' ', '\u00a0') + (qty > 0 ? ' (' + (d > 0 ? '+' : d < 0 ? '−' : '') + num(Math.round(Math.abs(d) / qty * 10000) / 100) + '%)' : ''); c.className = 'pk-diff ' + (d > 0 ? 'mf-plus' : d < 0 ? 'mf-low' : '');
    }
    l.addEventListener('input', draw); l.addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target.tagName === 'INPUT') e.preventDefault(); });
    l.querySelector('.pk-add').addEventListener('click', function () { b.appendChild(l.querySelector('template').content.cloneNode(true)); draw(); b.lastElementChild.querySelector('select').focus(); });
    b.addEventListener('click', function (e) { var x = e.target.closest('.pk-del'); if (!x) return; var r = x.closest('tr'); if (b.rows.length > 1) r.remove(); else r.querySelectorAll('input,select').forEach(function (i) { i.value = ''; }); draw(); });
    b.addEventListener('change', function (e) { if (!e.target.matches('.pk-item')) return; var w = e.target.options[e.target.selectedIndex].dataset.w, i = e.target.closest('tr').querySelectorAll('input'); if (w) i[0].value = w; draw(); if (e.target.value) i[w ? 1 : 0].focus(); });   // the barcode brings its weight
    draw();
  });
  var t = document.getElementById('mfT'), s = document.getElementById('mfS'), c = document.getElementById('mfC'), f = document.getElementById('mfForm'); if (!t || !s || !f) return;
  var rows = [].map.call(t.querySelectorAll('tbody tr'), function (tr) { return window.rcpPrep({name: tr.dataset.n, code: tr.dataset.b, tr: tr}); });
  function filter() { var hit = window.rcpFind(rows, s.value), n = 0; rows.forEach(function (r) { var ok = hit.indexOf(r) > -1 && (!c || !c.value || r.tr.dataset.c === c.value); r.tr.hidden = !ok; if (ok) n++; }); document.getElementById('mfN').hidden = n > 0; }
  function sum() { var n = 0; if (!document.getElementById('mfSum')) return; t.querySelectorAll('input:not([data-nosum])').forEach(function (i) { var on = parseFloat(i.value) ? true : false; if (on) n++; i.closest('tr').classList.toggle('mf-on', on); }); document.getElementById('mfSum').textContent = n ? window.MF.n.replace('{n}', n) : ''; }
  s.addEventListener('input', filter); s.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); }); if (c) c.addEventListener('change', filter);
  t.addEventListener('input', sum); t.addEventListener('keydown', function (e) { if (e.key === 'Enter') e.preventDefault(); });
  f.addEventListener('submit', function () { s.value = ''; if (c) c.value = ''; filter(); });   // a wrong number in a hidden row must be visible to be corrected
  var pb = f.querySelector('.btn-primary'); if (pb) pb.addEventListener('click', function () { if (!f.checkValidity()) { s.value = ''; if (c) c.value = ''; filter(); } });
  /* Count and note. Direct packaging sends ONE item: what was typed for the other items stays in this tab until it is ordered, and only the pressed row is posted */
  var key = f.dataset.keep ? 'oms_' + f.dataset.keep : '', box = [].slice.call(t.querySelectorAll('.mf-cnt,.mf-note')), hit = null;
  var wtx = function (g) { return g >= 1000 ? num(g / 1000) + ' kg' : num(g) + ' g'; }, conv = function () { t.querySelectorAll('.mf-cnt').forEach(function (i) { var g = (parseInt(i.value, 10) || 0) * parseFloat(i.dataset.w || 0), b = i.parentNode.querySelector('.mf-cv b'); if (b) b.textContent = g > 0 ? ' · = ' + wtx(g) : ''; }); };   // pieces x weight
  if (key && box.length) {
    var old = {}; try { old = JSON.parse(sessionStorage.getItem(key)) || {}; } catch (e) { old = {}; }
    box.forEach(function (i) { if (old[i.name] && !i.value) i.value = old[i.name]; });
    var keep = function () { var o = {}; box.forEach(function (i) { if (i.value !== '') o[i.name] = i.value; }); try { sessionStorage.setItem(key, JSON.stringify(o)); } catch (e) { } };
    keep(); conv(); t.addEventListener('input', function () { keep(); conv(); }); t.addEventListener('click', function (e) { var b = e.target.closest('button[name=item]'); if (b) { hit = b.closest('tr'); box.forEach(function (i) { i.disabled = i.closest('tr') !== hit; }); setTimeout(function () { if (!f.checkValidity()) box.forEach(function (i) { i.disabled = false; }); }, 0); } });
  } else {
    var need = function (i) { var q = i.closest('tr').querySelector('input[type=number]'); q.required = i.value.trim() !== ''; q.min = q.required ? '0.001' : '0'; };   // a note without a quantity would be lost
    box.forEach(function (i) { need(i); i.addEventListener('input', function () { need(i); }); });
    f.addEventListener('submit', function () { box.forEach(function (i) { i.disabled = i.value.trim() === ''; }); });
  }
  window.addEventListener('pageshow', function () { box.forEach(function (i) { i.disabled = false; }); });
  filter(); sum();
})();
