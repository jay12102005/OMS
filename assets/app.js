/* Shared helpers: translations, toast, formatting, API calls, QR, receipt print, language menu */
const OMS = (() => {
  // t('key', {n: 5}) -> text in the selected language (window.I18N is filled by layout.php)
  const t = (key, params = {}) => {
    let s = (window.I18N && window.I18N[key]) || key;
    Object.keys(params).forEach(k => { s = s.split('{' + k + '}').join(params[k]); });
    return s;
  };
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const money = n => (window.PAGE && window.PAGE.cur != null ? window.PAGE.cur : '₹') + Number(n || 0).toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2});
  const trimZ = s => s.includes('.') ? s.replace(/0+$/, '').replace(/\.$/, '') : s;
  const NOWT = document.body.classList.contains('sec-book');   // Book section: no weight anywhere
  const weight = g => { if (NOWT) return ''; g = Number(g || 0); return g >= 1000 ? trimZ((g / 1000).toFixed(3)) + ' kg' : trimZ(g.toFixed(2)) + ' g'; };
  const csrf = () => document.querySelector('meta[name="csrf"]')?.content || '';

  function toast(msg, type = 'info') {
    const box = document.getElementById('toasts');
    const t = document.createElement('div');
    t.className = 'toast toast-' + type;
    t.textContent = msg;
    box.appendChild(t);
    setTimeout(() => { t.classList.add('out'); setTimeout(() => t.remove(), 300); }, 3200);
  }

  const netErr = k => Object.assign(new Error(t(k)), {net: true});   // the answer was lost: the server may or may not have done the work
  async function request(url, opts = {}) {
    let res, data;
    try { res = await fetch(url, {credentials: 'same-origin', ...opts}); }
    catch (e) { throw netErr('err.network'); }
    try { data = await res.json(); } catch (e) { throw netErr('err.bad_response'); }
    if (res.status === 401) { location.href = (window.PAGE?.base || '') + '/login.php'; throw new Error(data.error || t('err.login_required')); }
    if (!res.ok || !data.ok) throw new Error(data.error || t('err.generic'));
    return data;
  }
  const get  = url => request(url, {headers: {'Accept': 'application/json'}});
  const post = (url, body) => request(url, {method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf()}, body: JSON.stringify(body)});

  // Rush hours / weak network: the same request (same body.rid) is sent again when the answer is lost. The server does the work only once for one rid.
  const newRid = () => Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12);
  async function postSafe(url, body) {
    for (let n = 0; ; n++) {
      const ac = new AbortController(), tm = setTimeout(() => ac.abort(), 15000);
      try { return await request(url, {method: 'POST', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf()}, body: JSON.stringify(body), signal: ac.signal}); }
      catch (e) { if (!e.net || n >= 2) throw e; }
      finally { clearTimeout(tm); }
      await new Promise(r => setTimeout(r, 700 * (n + 1)));
    }
  }

  // The QR / scanner libraries come from another website: the page does not wait for them, only the thing that needs them does (true = ready, false = could not be loaded)
  const libReady = (name, ms = 8000) => new Promise(res => {
    const has = () => typeof window[name] !== 'undefined', s = document.querySelector('script[data-lib="' + name + '"]');
    if (has() || !s) return res(has());
    const t0 = Date.now(), iv = setInterval(() => { if (has() || s.dataset.failed || Date.now() - t0 > ms) { clearInterval(iv); res(has()); } }, 50);
    s.addEventListener('error', () => { s.dataset.failed = 1; });
  });

  // The QR is always generated from the order code at runtime — no image is saved anywhere
  function qr(el, text, size = 128) {
    el.innerHTML = '';
    el.dataset.qrText = text;
    if (typeof QRCode === 'undefined') { el.textContent = text; libReady('QRCode').then(ok => { if (ok && el.dataset.qrText === String(text)) qr(el, text, size); }); return; }   // drawn as soon as the library is there
    new QRCode(el, {text: String(text), width: size, height: size, correctLevel: QRCode.CorrectLevel.M});
  }

  // Print: 1) the order summary (all items, totals), 2) then ONLY a QR per ordered item, each on its own page.
  // An item with quantity 3 is ONE QR; 3 different items = 3 QR pages. The QR holds the order ID, which is written under it.
  // One coupon at a time: the next one is drawn only after the one before it went to the printer. (Two prints close together on a slow network used to print
  // the second coupon twice and the first one never: two customers with one code, and the later one was "already delivered" at his first scan.)
  let printQ = Promise.resolve();
  function printReceipt(o) { return printQ = printQ.then(() => printOne(o)).catch(() => {}); }
  const printOne = o => new Promise(finished => {
    if (o.book) {   // the piece that carries the round-off has a line of its own in the order: on the slip it is shown together with the other pieces of the same book
      const by = {}, k = i => [i.name, i.list, i.disc, i.combo, i.pack].join('|');
      const it = []; o.items.forEach(i => { const m = by[k(i)]; if (m) { m.price = (m.price * m.qty + i.price * i.qty) / (m.qty + i.qty); m.qty += i.qty; } else it.push(by[k(i)] = {...i}); });
      o = {...o, items: it};
    }
    const rc = document.getElementById('receipt');
    const dnote = i => (i.disc > 0 ? ' · ' + (i.combo ? '🎁 ' + esc(i.combo) + ' ' : '') + '−' + (+i.disc) + '%' : '');   // Book: only the discount %
    const gross = i => (i.list != null && i.list > 0 && (i.disc > 0 || o.book)) ? Math.round((i.list + (i.pack || 0)) * 100) / 100 : i.price;   // Book: the ORIGINAL price of one piece (before the discount, packing included); the slip shows this, never the discounted one
    const saved = o.items.reduce((a, i) => a + (gross(i) - i.price) * i.qty, 0);
    const grossTotal = o.items.reduce((a, i) => a + gross(i) * i.qty, 0);
    const away = document.body.classList.contains('abroad');   // a stall in another country (ctry_theme): no FSSAI licence on the slip, it is an Indian one
    const bk = !!o.book;   // Book stall: no FSSAI picture, a QR in its place, no coupon names on the slip; every free coupon comes out on its own slip with its name in the middle
    const cps = bk ? '' : (o.coupons || []).map(c => `<div class="rc-cp">🎟 ${esc(t('rec.free_coupon'))}: <b>${esc(c.name)}</b>${c.combo ? ' <small>(' + esc(c.combo) + ')</small>' : ''}</div>`).join('');
    // Book slip order: 1) combo items (the combo with the bigger discount first, each combo's items together), 2) single items with their own discount, 3) items without any discount
    const rank = i => i.combo ? 0 : (i.disc > 0 ? 1 : 2);
    const slipItems = o.book ? o.items.map((i, n) => [i, n]).sort((a, b) => rank(a[0]) - rank(b[0]) || (rank(a[0]) === 0 ? (b[0].disc - a[0].disc || (a[0].combo < b[0].combo ? -1 : a[0].combo > b[0].combo ? 1 : 0)) : 0) || a[1] - b[1]).map(x => x[0]) : o.items;
    const rows = slipItems.map(i => `<tr><td>${esc(i.name)}${i.no ? ` <b class="rc-no">${esc(t('js.kt_no', {n: i.no}))}</b>` : ''}<br><small>${((o.book ? '' : weight(i.weight)) + (i.pack > 0 ? ' · ' + esc(t('rec.pack')) + ' +' + money(i.pack) : '') + dnote(i)).replace(/^ · /, '')}</small></td><td class="r">${i.qty}</td><td class="r">${money(gross(i))}</td><td class="r">${money(gross(i) * i.qty)}</td></tr>`).join('');
    // the totals are the LAST ROWS of the table: quantity under Qty, amount under Total. Book with a discount: the original total (no word), Discount, then Total.
    const rowT = (label, q, amt, cls) => `<tr class="rc-t ${cls || ''}"><td>${label}</td><td class="r">${q}</td><td></td><td class="r">${amt}</td></tr>`;
    const foot = saved > 0.004
      ? rowT('', o.total_qty, money(grossTotal)) + rowT(esc(t('rec.discount')), '', '−' + money(saved)) + rowT(esc(t('rec.total')), '', money(o.total_amount), 'g')
      : rowT(esc(t('rec.total')), o.total_qty, money(o.total_amount), 'g');
    const summary = `
      <section class="rc-slip">
        <div class="rc-head"><h2>${esc(bk ? 'Satsang Sahitya Store' : window.APP_NAME)}</h2>${o.stall_name ? `<div class="rc-stall">${esc(o.stall_name)}</div>` : ''}</div>
        <div class="rc-meta">
          <div><span>${esc(t('th.date'))}</span><b>${esc(o.created_label)}</b></div>
          <div><span>${esc(o.role || t('rec.user'))}</span><b>${esc(o.username || o.customer)}</b></div>
          <div><span>${esc(t('th.payment'))}</span><b>${esc(o.unpaid ? t('js.dn_unpaid') : t('pay.' + o.payment))}</b></div>
          ${o.table ? `<div class="rc-tb"><span>${esc(t('js.kt_table'))}</span><b>${esc(o.table)}</b></div>` : ''}
          <div><span>${esc(t('rec.order_id'))}</span><b class="mono">${esc(o.code)}</b></div>
        </div>
        <table class="rc-table"><thead><tr><th>${esc(t('th.item'))}</th><th class="r">${esc(t('th.qty'))}</th><th class="r">${esc(t('th.price'))}</th><th class="r">${esc(t('rec.total'))}</th></tr></thead><tbody>${rows}</tbody><tfoot>${foot}</tfoot></table>
        ${cps ? `<div class="rc-cps">${cps}</div>` : ''}
        <div class="rc-greet"><i>Dayalu Raji Rehjo</i><b>Jay Swaminarayan</b></div>
        ${bk ? `<div class="rc-sumqr"><div class="rc-qrbox" data-qr="0"></div><div class="mono big">${esc(o.code)}</div></div>` : away ? '' : `<div class="rc-fssai"><img src="${(window.PAGE?.base || '') + '/assets/fssai.png'}" alt="FSSAI LIC. No.: 20726048000796"></div>`}
      </section>`;
    const cpSlips = bk ? (o.coupons || []).map(c => `<section class="rc-slip rc-qrslip"><div class="rc-qr"><div class="rc-cpname">${esc(c.name)}</div></div></section>`).join('') : '';
    // one slip per item: counter + item on top, then the QR, the order id below
    // slips come out in counter order (1, 3, 9, 10 ...); an item on several counters goes by its lowest one, items without a counter last
    const cnum = i => (i.counters || []).length ? Math.min(...i.counters) : Infinity;
    const qrs = o.items.map((i, n) => ({i, n})).sort((a, b) => cnum(a.i) - cnum(b.i) || a.n - b.n).map(({i, n}) => {
      const cs = (i.counters || []).length ? (i.counters.length > 1 ? t('th.counters') : t('th.counter')) + ' ' + i.counters.join(', ') : '';
      return `
      <section class="rc-slip rc-qrslip"><div class="rc-qr">
        ${cs ? `<div class="rc-counter">${esc(cs)}</div>` : ''}<div class="rc-item">${esc(i.name)} × ${i.qty}${i.no ? ` <b class="rc-no">${esc(t('js.kt_no', {n: i.no}))}</b>` : ''}</div>
        <div class="rc-qrbox" data-qr="${n}"></div><div class="mono big">${esc(o.code)}</div></div></section>`; }).join('');
    // Barcode system: the items were handed over at once, so ONE page with ONE QR (and the order id) at the end - not one per item
    const oneQr = `<section class="rc-slip rc-qrslip"><div class="rc-qr"><div class="rc-qrbox" data-qr="0"></div><div class="mono big">${esc(o.code)}</div></div></section>`;
    rc.innerHTML = summary + cpSlips + (o.dine ? '' : o.barcode ? (bk ? '' : oneQr) : qrs);
    rc.querySelectorAll('.rc-qrbox').forEach(b => qr(b, o.code, 96));
    const fi = rc.querySelector('.rc-fssai img');   // print once the small FSSAI picture is there (or after 1.5 s at the latest)
    let done = false; const go = async () => { if (done) return; done = true; if (await libReady('QRCode')) await new Promise(r => setTimeout(r, 120)); const sent = new Promise(r => { addEventListener('afterprint', r, {once: true}); setTimeout(r, 3000); }); try { window.print(); await sent; } finally { finished(); } };   // never prints before the QR codes are drawn
    if (fi && !fi.complete) { fi.addEventListener('load', () => setTimeout(go, 150)); fi.addEventListener('error', go); setTimeout(go, 1500); } else setTimeout(go, 250);
  });

  // Kitchen slip: code, table, time, what to make, one QR (the Serving scans it). Same queue as the coupons, one after the other.
  function printKitchen(o) { return printQ = printQ.then(() => printKt(o)).catch(() => {}); }
  const printKt = async o => {
    const rc = document.getElementById('receipt');
    rc.innerHTML = `<section class="rc-slip rc-kt"><div class="rc-head"><h2>${esc(t('js.kt_slip'))}</h2><div class="rc-stall">${esc(o.stall || '')}</div></div>
      ${o.table ? `<div class="rc-kt-tb">${esc(t('js.kt_table'))} ${esc(o.table)}</div>` : ''}
      <div class="rc-meta"><div><span>${esc(t('rec.order_id'))}</span><b class="mono">${esc(o.code)}</b></div><div><span>${esc(t('th.date'))}</span><b>${esc(o.at)}</b></div>${o.id < 0 ? `<div><span>${esc(t('js.dn_by'))}</span><b>${esc(o.by)}</b></div>` : ''}</div>
      <table class="rc-table"><tbody>${o.items.map(i => `<tr><td class="q">${i.qty} ×</td><td>${esc(i.name)}${i.no ? ` <b class="rc-no">${esc(t('js.kt_no', {n: i.no}))}</b>` : ''}${i.pack ? ' (' + esc(t('rec.pack')) + ')' : ''}${i.spice ? '<br>** ' + esc(t({1: 'js.dn_low', 2: 'js.dn_medium', 3: 'js.dn_high'}[i.spice])) + ' **' : ''}</td></tr>`).join('')}</tbody></table>
      ${o.id < 0 ? '' : `<div class="rc-qr"><div class="rc-qrbox"></div><div class="mono big">${esc(o.code)}</div></div>`}</section>`;
    if (o.id > 0 && await libReady('QRCode')) { qr(rc.querySelector('.rc-qrbox'), o.code, 96); await new Promise(r => setTimeout(r, 150)); }
    const sent = new Promise(r => { addEventListener('afterprint', r, {once: true}); setTimeout(r, 3000); }); window.print(); await sent;
  };

  // phone cards: total rows get the column names too (copied from the table head)
  document.querySelectorAll('table.rtable').forEach(tb => {
    const hr = tb.querySelector('thead tr'); if (!hr) return;
    const heads = []; hr.querySelectorAll('th').forEach(th => { for (let k = 0; k < (th.colSpan || 1); k++) heads.push(th.textContent.trim()); });
    tb.querySelectorAll('tfoot tr').forEach(tr => { let col = 0; tr.querySelectorAll('td').forEach((td, n) => {
      if (n > 0 && !td.dataset.label && heads[col]) td.dataset.label = heads[col];
      col += td.colSpan || 1; }); });
  });

  // Language menu: close when clicking outside or pressing Esc
  document.addEventListener('click', e => { document.querySelectorAll('.lang-menu[open]').forEach(d => { if (!d.contains(e.target)) d.removeAttribute('open'); }); });
  document.addEventListener('keydown', e => { if (e.key === 'Escape') document.querySelectorAll('.lang-menu[open]').forEach(d => d.removeAttribute('open')); });

  const wtSep = g => NOWT ? '' : ' · ' + weight(g);
  // Book stall: small cards under the total - the Coupon Cashier gives a stock-only item with the order (not shown on the order or the receipt)
  function giveInit(boxId) {
    const box = document.getElementById(boxId); let list = [], give = {};
    try { give = JSON.parse(sessionStorage.getItem('oms_give') || '{}'); } catch (e) {}
    const save = () => { try { sessionStorage.setItem('oms_give', JSON.stringify(give)); } catch (e) {} };
    function render() {
      if (!box) return;
      const by = {}; list.forEach(g => by[g.id] = g);
      Object.keys(give).forEach(k => { if (!by[k]) delete give[k]; else if (give[k] > by[k].stock) give[k] = by[k].stock; if (give[k] < 1) delete give[k]; });
      save(); box.hidden = !list.length; box.classList.toggle('has', Object.keys(give).length > 0); if (!list.length) { box.innerHTML = ''; return; }
      box.innerHTML = `<div class="cp-row"><span class="give-dot" title="${esc(t('give.title'))}"></span>` + list.map(g => { const n = give[g.id] || 0;
        return `<div class="cp-card ${n ? 'on' : ''}"><button type="button" class="cp-add" data-gv="${g.id}" data-d="1" ${n >= g.stock ? 'disabled' : ''}><span class="cp-name">${esc(g.name)}</span><small class="muted">${g.stock}</small>${n ? `<span class="cp-n">${n}</span>` : ''}</button>${n ? `<button type="button" class="cp-sub" data-gv="${g.id}" data-d="-1" aria-label="−">−</button>` : ''}</div>`; }).join('') + `</div>`;
    }
    if (box) box.addEventListener('click', e => { const b = e.target.closest('[data-gv]'); if (!b || b.disabled) return; const id = b.dataset.gv; give[id] = Math.max(0, (give[id] || 0) + +b.dataset.d); render(); });
    return {set(l) { list = l || []; render(); }, build() { return Object.keys(give).filter(k => give[k] > 0).map(k => ({id: +k, qty: give[k]})); }, clear() { give = {}; render(); }};
  }
  // Camera focus for every scanner (Coupon Cashier barcode, Serving, refund, My orders).
  // 1) continuous auto focus (asked again after the picture runs: some phones accept it only then); 2) a tap on the picture focuses at the tapped point (single-shot + point, then back to continuous);
  // 3) a phone whose browser has no auto focus but a manual focus distance: the lens is moved through the near distances by itself until the barcode is sharp (the cashier can also tap to restart it).
  // onInfo(key) tells the page which way is working: auto / sweep / none.
  const camFocus = (getTrack, tapEl, onInfo) => {
    let sweepT = 0, sweepI = 0, how = '';
    const info = k => { if (k !== how) { how = k; if (onInfo) onInfo(k); } };
    const caps = () => { const tr = getTrack(); try { return tr && tr.getCapabilities ? tr.getCapabilities() : {}; } catch (e) { return {}; } };
    const live = () => { const tr = getTrack(); return tr && tr.readyState === 'live' ? tr : null; };
    const apply = async (c) => { const tr = live(); if (!tr) return false; try { await tr.applyConstraints(c); return true; } catch (e) { return false; } };
    const stopSweep = () => { clearTimeout(sweepT); sweepT = 0; };
    const dists = () => { const fd = caps().focusDistance; if (!fd || fd.min == null) return []; const mx = fd.max != null ? fd.max : 1; const out = []; [fd.min, 0.1, 0.13, 0.17, 0.22, 0.3, 0.45, 0.7, 1].forEach(v => { const x = Math.min(mx, Math.max(fd.min, v)); if (!out.some(o => Math.abs(o - x) < 0.005)) out.push(x); }); return out.sort((p, q) => p - q); };
    const sweep = () => {   // manual focus distance, a little step every 0.7 s, round and round
      stopSweep(); const ds = dists(); if (!ds.length) return false;
      const step = async () => { if (!live()) { sweepT = 0; return; } await apply({advanced: [{focusMode: 'manual', focusDistance: ds[sweepI++ % ds.length]}]}); sweepT = setTimeout(step, 700); };
      step(); return true;
    };
    const auto = async () => {
      const modes = caps().focusMode || [];
      if (!modes.length || modes.includes('continuous')) { if (await apply({advanced: [{focusMode: 'continuous'}]}) || await apply({focusMode: 'continuous'})) { stopSweep(); info('auto'); return true; } }
      return false;
    };
    const start = async () => {
      if (await auto()) return;
      if (!sweepT && sweep()) info('sweep'); else if (!sweepT) info('none');
    };
    start(); [400, 1200, 2500].forEach(ms => setTimeout(() => { if (!how || how === 'none') start(); else if (how === 'auto') auto(); }, ms));
    if (tapEl && !tapEl._focusTap) {
      tapEl._focusTap = true;
      tapEl.addEventListener('click', async ev => {
        const tr = live(); if (!tr) return; const r = tapEl.getBoundingClientRect();
        const pt = r.width && r.height ? {x: Math.min(1, Math.max(0, (ev.clientX - r.left) / r.width)), y: Math.min(1, Math.max(0, (ev.clientY - r.top) / r.height))} : null;
        const modes = caps().focusMode || [];
        if (how === 'sweep') { sweepI = 0; sweep(); return; }
        stopSweep();
        const one = modes.includes('single-shot') ? 'single-shot' : 'continuous';
        let ok = pt && await apply({advanced: [{focusMode: one, pointsOfInterest: [pt]}]});
        if (!ok) ok = await apply({advanced: [{focusMode: one}]});
        setTimeout(() => { auto(); }, 1100);
      });
    }
  };
  const readerTrack = () => { const v = document.querySelector('#reader video'); const s = v && v.srcObject; return s && s.getVideoTracks ? s.getVideoTracks()[0] : null; };   // the camera of the html5-qrcode reader
  /* The quantity of a cart line can be typed (order page, barcode page, Self order). boxes = the lists with the lines; o.set(id, delta) changes the cart and returns false when it is refused (no stock ...);
     o.redraw() draws the cart again; o.totals = the elements with the total; o.scan(text) = a barcode was scanned into the box; o.done() = after Enter.
     A book can stand in two lines (in the combo / outside): each line shows its own part, but the opened box shows - and takes - the whole quantity of the item.
     The typed number counts after Enter, a tap somewhere else, or a short pause. Until then the total shows "…", so an old total is never read as the new one. */
  function qtyBox(boxes, o) {
    let busy = false, bad = 0, timer = null;
    const digits = s => String(s).replace(/[\u0966-\u096f\u0ae6-\u0aef]/g, c => (c.charCodeAt(0) & 0xff) - (c < '\u0a00' ? 0x66 : 0xe6)).trim();
    const cur = () => { const a = document.activeElement; return a && a.dataset && a.dataset.qty !== undefined && boxes.some(b => b.contains(a)) ? a : null; };
    const open = a => a.dataset.typed === '1' && a.value !== a.dataset.was;   // something else than the saved quantity stands in the (opened) box
    const dots = () => o.totals.forEach(x => { x.textContent = '…'; });
    function commit(a) {
      clearTimeout(timer);
      if (!open(a)) { a.value = a.dataset.shown; return true; }
      const raw = a.value, v = digits(raw), was = +a.dataset.was;
      busy = true; delete a.dataset.typed; a.value = a.dataset.shown; a.blur(); busy = false;   // from here the box is not "being typed in" any more
      let ok = true;
      if (v === '' || v === String(was)) o.redraw();
      else if (/^\d{1,3}$/.test(v)) ok = o.set(a.dataset.qty, +v - was);
      else { ok = false; if (o.scan && !/^\d{4}$/.test(v)) o.scan(raw); else toast(t('js.qty_bad'), 'error'); }
      if (!ok) { bad = Date.now(); o.redraw(); }
      return ok;
    }
    boxes.forEach(b => {
      b.addEventListener('focusin', e => { if (!busy && e.target.dataset.qty !== undefined && !open(e.target)) { const a = e.target; a.value = a.dataset.was; a.select(); setTimeout(() => { if (cur() === a && a.dataset.typed !== '1') a.select(); }, 0); } });
      b.addEventListener('input', e => { const a = e.target; if (a.dataset.qty === undefined) return; clearTimeout(timer); a.dataset.typed = '1'; if (open(a)) { dots(); timer = setTimeout(() => { const c = cur(); if (c) commit(c); }, 1500); } else o.redraw(); });
      b.addEventListener('focusout', e => { if (!busy && e.target.dataset.qty !== undefined) commit(e.target); });
      b.addEventListener('keydown', e => { if (e.key !== 'Enter' || e.target.dataset.qty === undefined) return; e.preventDefault(); commit(e.target); e.target.blur(); if (o.done) o.done(); });
    });
    return {
      html: (id, shown, n) => `<input type="text" inputmode="numeric" enterkeyhint="done" autocomplete="off" data-qty="${id}" data-was="${n}" data-shown="${shown}" value="${shown}" aria-label="${esc(t('js.qty_type'))}">`,
      // around a new drawing of the lines (new stock comes every few seconds): a number that is being typed stays in its box
      hold() { const a = cur(); busy = true; if (!a) return null; const b = boxes.find(x => x.contains(a)); return {b, id: a.dataset.qty, n: [...b.querySelectorAll(`[data-qty="${a.dataset.qty}"]`)].indexOf(a), v: a.dataset.typed === '1' ? a.value : null, s: a.selectionStart, e: a.selectionEnd}; },
      back(h) {
        const l = h ? h.b.querySelectorAll(`[data-qty="${h.id}"]`) : [], a = l[h ? h.n : 0] || l[0];
        if (a) { a.value = h.v !== null ? h.v : a.dataset.was; if (h.v !== null) a.dataset.typed = '1'; a.focus({preventScroll: true}); if (h.v !== null) { a.setSelectionRange(h.s, h.e); if (open(a)) dots(); } else a.select(); }
        busy = false;
      },
      // before the order is placed: takes over a number that is still being typed. false = it was refused, the order must not go out with the old quantity
      flush() { const a = cur(); if (a && open(a)) return commit(a); return Date.now() - bad > 800; }
    };
  }

  /* Book cashier: the round button of a combo = one piece of EVERY book of that combo with one tap; a second tap takes them out again.
     Only a combo saved with "Select all button: Yes" (g.selall) has it; the others take no part here.
     o.combos() = the combos of today, o.item(id) = the item, o.cart() = the cart (changed in place), o.done() = after a change.
     The tick follows the cart, however the books came into it. A book that is in two ticked combos is counted for both. */
  function comboAll(o) {
    const list = () => o.combos().filter(g => g.selall);
    let picked = [];   // the combos ticked by hand come first when two combos share books
    const ok = (g, x, n) => { const i = o.item(x.item_id); return !!i && !i.stopped && i.stock >= n && x.left !== 0; };
    const books = g => g.items.some(x => x.req && !ok(g, x, 1)) ? [] : g.items.filter(x => ok(g, x, 1)).map(x => x.item_id);
    const state = () => {
      const rem = {...o.cart()}, on = new Set(), cs = list();
      const take = g => { const l = books(g); if (!l.length || l.some(id => !(rem[id] >= 1))) return false; l.forEach(id => rem[id]--); on.add(g.id); return true; };
      picked = picked.filter(id => { const g = cs.find(c => c.id === id); return g && take(g); });
      cs.forEach(g => { if (!on.has(g.id)) take(g); });
      return on;
    };
    const toggle = id => {
      const cs = list(), g = cs.find(c => c.id === id), on = state(), cart = o.cart(); if (!g) return;
      const others = cs.filter(c => c.id !== id && on.has(c.id)), used = x => others.filter(c => c.items.some(y => y.item_id === x.item_id)).length;   // pieces the other ticked combos need
      if (on.has(id)) {
        g.items.forEach(x => { const n = Math.min(cart[x.item_id] || 0, used(x)); if (n > 0) cart[x.item_id] = n; else delete cart[x.item_id]; });
        picked = picked.filter(p => p !== id);
        return o.done();
      }
      const miss = g.items.filter(x => !ok(g, x, used(x) + 1)), have = g.items.filter(x => !miss.includes(x));
      if (miss.length) toast(t('js.combo_all_miss', {items: miss.map(x => (o.item(x.item_id) || x).name).join(', ')}), 'error');
      if (!have.length || miss.some(x => x.req) || (miss.length && have.length < g.pick)) return;   // the combo can not be formed: nothing is added
      have.forEach(x => { cart[x.item_id] = Math.max(cart[x.item_id] || 0, used(x) + 1); });
      picked = [...others.map(c => c.id), id];
      o.done();
    };
    return {
      toggle,
      html(g, on) { if (!g.selall) return ''; const y = on.has(g.id), l = t(y ? 'js.combo_all_off' : 'js.combo_all') + ': ' + g.name; return `<button type="button" class="combo-tick ${y ? 'on' : ''}" data-cball="${g.id}" aria-pressed="${y}" title="${esc(l)}" aria-label="${esc(l)}">✓</button>`; },
      state
    };
  }

  /* MULTI PRICE: an item with more than one sale price (i.prices = [first price, others ...]). cart[id] stays the whole quantity of the item, as always; vq[id] = {price: pieces} are the pieces of it
     at another price than the first. One line of the cart = one key: "12" (first price) or "12@60". The stock is one for all prices.
     o.item(id) = the item, o.cart() = the cart, o.left = the leftover rule of the combos, o.skey = kept in the tab under this name ('' = not kept), o.render() = draw again */
  function multiPrice(o) {
    let vq = {}, sel = {}, late = false; const SKEY = o.skey ? 'oms_mp' + o.skey : '';
    if (SKEY) try { ({vq = {}, sel = {}} = JSON.parse(sessionStorage.getItem(SKEY) || '{}')); } catch (e) {}
    const save = () => { if (SKEY) try { sessionStorage.setItem(SKEY, JSON.stringify({vq, sel})); } catch (e) {} };
    const id = k => String(k).split('@')[0], price = k => { const p = String(k).split('@')[1]; return p === undefined ? null : +p; };
    const more = x => (((o.item(x) || {}).prices) || []).slice(1), has = x => more(x).length > 0;
    const sum = x => Object.values(vq[x] || {}).reduce((a, b) => a + b, 0);
    const qty = k => { const p = price(k), x = id(k); return p === null ? (o.cart()[x] || 0) - sum(x) : (vq[x] || {})[p] || 0; };
    const keys = x => [String(x), ...more(x).map(p => x + '@' + p)].filter(k => qty(k) > 0);
    const at = k => { const i = o.item(id(k)), p = price(k); return !i || p === null ? i : {...i, price: p}; };
    const pick = x => { const p = sel[x]; return more(x).includes(p) ? x + '@' + p : String(x); };
    const add = (k, d) => { const p = price(k), x = id(k); if (p !== null) { vq[x] = vq[x] || {}; vq[x][p] = (vq[x][p] || 0) + d; if (vq[x][p] < 1) delete vq[x][p]; if (!Object.keys(vq[x]).length) delete vq[x]; } save(); };
    // after the cart or the items changed somewhere else: a price that is gone takes its pieces out of the cart. true = the cart changed
    const fit = () => {
      const c = o.cart(); let ch = false;
      Object.keys(vq).forEach(x => {
        const m = more(x), i = o.item(x);
        Object.keys(vq[x]).forEach(p => { if (m.includes(+p)) return; const n = vq[x][p]; delete vq[x][p]; if (i && c[x] && i.price !== +p) { c[x] -= n; if (c[x] < 1) delete c[x]; ch = true; } });
        let over = sum(x) - (c[x] || 0); Object.keys(vq[x]).reverse().forEach(p => { const n = Math.min(over, vq[x][p]); if (n > 0) { vq[x][p] -= n; over -= n; if (!vq[x][p]) delete vq[x][p]; } });
        if (!Object.keys(vq[x]).length) delete vq[x];
      });
      save(); return ch;
    };
    // which pieces go inside which combo: need = [[combo id, pieces], ...] -> {key: {combo id: pieces}} (same as mp_fit() in includes/multi_price.php)
    const spread = (x, need) => {
      const s = keys(x).map(k => ({k, p: at(k).price, n: qty(k)})).sort((a, b) => o.left === 'high' ? a.p - b.p : b.p - a.p), out = {};
      need.forEach(([g, n]) => s.forEach(v => { const c = Math.min(n, v.n); if (c < 1) return; (out[v.k] = out[v.k] || {})[g] = c; v.n -= c; n -= c; }));
      return out;
    };
    const opts = (x, on) => [String(x), ...more(x).map(p => x + '@' + p)].map(k => `<option value="${k}" ${k === on ? 'selected' : ''}>${esc(money(at(k).price))}</option>`).join('');
    const box = (x, on, line) => `<select class="mp-sel" data-mp="${line ? 'line' : 'card'}" data-was="${on}" aria-label="${esc(t('js.mp_pick'))}">${opts(x, on)}</select>`;
    const open = () => { const a = document.activeElement; return a && a.matches && a.matches('select[data-mp]') ? a : null; };
    document.addEventListener('change', e => {
      const s = e.target; if (!s.matches || !s.matches('select[data-mp]')) return;
      const x = id(s.value);
      if (s.dataset.mp === 'card') { const p = price(s.value); if (p === null) delete sel[x]; else sel[x] = p; save(); }
      else { const n = qty(s.dataset.was); add(s.dataset.was, -n); add(s.value, n); }   // a line of the cart: all its pieces get the new price
      late = false; s.blur(); o.render();
    });
    document.addEventListener('focusout', e => { if (e.target.matches && e.target.matches('select[data-mp]')) setTimeout(() => { if (late && !open()) { late = false; o.render(); } }, 400); });
    return {
      id, price, has, qty, keys, at, pick, add, fit, spread,
      card: (i, html) => has(i.id) ? `<div class="mp-card">${html}${box(i.id, pick(i.id), false)}</div>` : html,   // the item card with its price list
      line: k => has(id(k)) ? ' ' + box(id(k), String(k), true) : '',   // the price list in a line of the cart
      send: () => Object.keys(o.cart()).flatMap(x => keys(x).map(k => ({id: +x, qty: qty(k), ...(price(k) === null ? {} : {price: price(k)})}))),
      any: () => Object.keys(vq).length > 0, sig: () => vq, clear: () => { vq = {}; sel = {}; save(); },
      hold: () => { if (open()) late = true; return !!open(); },   // the price list is open: the page is not drawn under it
      release: () => { const a = open(); if (a) a.blur(); }
    };
  }

  return {multiPrice, t, esc, money, weight, wtSep, toast, get, post, postSafe, newRid, libReady, qr, printReceipt, printKitchen, giveInit, camFocus, readerTrack, qtyBox, comboAll};
})();

/* DIGITS: a phone / PC keyboard set to Gujarati, Hindi or Arabic can type ૩ ३ ٣ instead of 3. Number boxes then stay empty and text boxes get letters that break prices and counts.
   Every such digit typed or pasted into a box is turned into the plain 0-9 digit at once, in every form of the site. */
document.addEventListener('beforeinput', e => {
  const el = e.target, d = e.data;
  if (!el || !d || !/^(INPUT|TEXTAREA)$/.test(el.tagName) || el.type === 'password' || !/[\u0AE6-\u0AEF\u0966-\u096F\u0660-\u0669\uFF10-\uFF19]/.test(d)) return;
  const f = d.replace(/[\u0AE6-\u0AEF]/g, c => c.charCodeAt(0) - 0x0AE6).replace(/[\u0966-\u096F]/g, c => c.charCodeAt(0) - 0x0966).replace(/[\u0660-\u0669]/g, c => c.charCodeAt(0) - 0x0660).replace(/[\uFF10-\uFF19]/g, c => c.charCodeAt(0) - 0xFF10);
  e.preventDefault();
  try { if (!document.execCommand('insertText', false, f)) throw 0; } catch (x) { try { el.setRangeText(f, el.selectionStart, el.selectionEnd, 'end'); el.dispatchEvent(new Event('input', {bubbles: true})); } catch (y) {} }
}, true);

/* Order-code search boxes (data-upper): whatever is typed or pasted turns into CAPITAL letters at once, so the box always shows capitals */
document.addEventListener('input', e => {
  const el = e.target;
  if (!el || !el.hasAttribute || !el.hasAttribute('data-upper')) return;
  const v = el.value, u = v.toUpperCase();
  if (v !== u) { const a = el.selectionStart, b = el.selectionEnd; el.value = u; try { el.setSelectionRange(a, b); } catch (x) {} }
}, true);

/* DATE FIELDS in dd-mm-yyyy: every <input type="date"> gets a text box that shows / accepts dd-mm-yyyy (dd-mm-yy and dd/mm/yyyy work too) and a calendar button.
   The real date input stays hidden inside the form (it still sends yyyy-mm-dd), so no page and no server code changes. */
(function () {
  var desc = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value');
  function p2(n) { return (n < 10 ? '0' : '') + n; }
  function show(v) { var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(v || ''); return m ? m[3] + '-' + m[2] + '-' + m[1] : ''; }
  function parse(t) {
    var m = /^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{2}|\d{4})$/.exec((t || '').trim()); if (!m) return null;
    var d = +m[1], mo = +m[2], y = +m[3]; if (m[3].length === 2) y += 2000;
    var dt = new Date(y, mo - 1, d); if (dt.getFullYear() !== y || dt.getMonth() !== mo - 1 || dt.getDate() !== d) return null;
    return y + '-' + p2(mo) + '-' + p2(d);
  }
  function enhance(d) {
    if (d.dataset.dd) return; d.dataset.dd = '1';
    var wrap = document.createElement('span'); wrap.className = 'dd-wrap';
    var tx = document.createElement('input'); tx.type = 'text'; tx.className = 'dd-text'; tx.inputMode = 'numeric'; tx.placeholder = 'dd-mm-yyyy'; tx.maxLength = 10; tx.autocomplete = 'off';
    tx.required = d.required; d.required = false; if (d.disabled) tx.disabled = true;
    var btn = tx;   // tapping the date box opens the calendar (no extra button)
    d.parentNode.insertBefore(wrap, d); wrap.appendChild(tx); wrap.appendChild(d); d.classList.add('dd-real'); d.tabIndex = -1;
    function sync() { tx.value = show(desc.get.call(d)); tx.setCustomValidity(''); }
    Object.defineProperty(d, 'value', { get: function () { return desc.get.call(d); }, set: function (v) { desc.set.call(d, v); sync(); }, configurable: true });
    function inRange(v) { return (!d.min || v >= d.min) && (!d.max || v <= d.max); }
    function commit() {
      var t = tx.value.trim();
      if (t === '') { desc.set.call(d, ''); tx.setCustomValidity(''); d.dispatchEvent(new Event('change', { bubbles: true })); return; }
      var v = parse(t);
      if (!v || !inRange(v)) { tx.setCustomValidity('dd-mm-yyyy'); tx.classList.add('dd-bad'); return; }
      tx.classList.remove('dd-bad'); tx.setCustomValidity(''); var ch = desc.get.call(d) !== v; desc.set.call(d, v); tx.value = show(v);
      if (ch) d.dispatchEvent(new Event('change', { bubbles: true }));
    }
    tx.addEventListener('input', function () {
      var dg = tx.value.replace(/\D/g, '').slice(0, 8), o = dg;
      if (dg.length > 4) o = dg.slice(0, 2) + '-' + dg.slice(2, 4) + '-' + dg.slice(4); else if (dg.length > 2) o = dg.slice(0, 2) + '-' + dg.slice(2);
      var manual = /[\/.]/.test(tx.value) || /^\d-/.test(tx.value) || /-\d-/.test(tx.value);   // typed with own separators (1/1/27, 1-1-27): leave as typed
      if (!manual && tx.value !== o && /^[\d-]*$/.test(tx.value)) tx.value = o;
      tx.classList.remove('dd-bad'); tx.setCustomValidity('');
      if (/^\d{2}-\d{2}-\d{4}$/.test(tx.value)) commit();
    });
    tx.addEventListener('change', commit);
    tx.addEventListener('blur', function () { if (tx.value.trim() !== '' && tx.classList.contains('dd-bad') === false && parse(tx.value) === null) { tx.classList.add('dd-bad'); } });
    tx.addEventListener('keydown', function (e) { if (e.key === 'Enter') { var t = tx.value.trim(); if (t !== '' ) commit(); } });
    d.addEventListener('change', function () { sync(); });
    btn.addEventListener('click', function () { if (tx.readOnly) return; try { if (d.showPicker) d.showPicker(); else { d.focus(); d.click(); } } catch (e) { d.focus(); d.click(); } });
    sync();
  }
  function run() { document.querySelectorAll('input[type=date]').forEach(enhance); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', run); else run();
})();

/* After a form is saved the server redirects back to the same page, which opens at the TOP. Keep the place on the page instead:
   the scroll position is remembered when a form is sent and put back when the same page opens again (not for links, other pages or #anchors). */
(() => {
  const KEY = 'oms_scroll';
  document.addEventListener('submit', e => {
    const f = e.target;
    if (!f || String(f.method).toLowerCase() !== 'post' || e.defaultPrevented) return;
    try { sessionStorage.setItem(KEY, JSON.stringify({p: location.pathname, y: Math.round(window.scrollY), t: Date.now()})); } catch (x) {}
  }, true);
  let s = null;
  try { s = JSON.parse(sessionStorage.getItem(KEY) || 'null'); sessionStorage.removeItem(KEY); } catch (x) {}
  if (!s || s.p !== location.pathname || Date.now() - s.t > 20000 || !(s.y > 40) || location.hash) return;
  try { history.scrollRestoration = 'manual'; } catch (x) {}
  let n = 0;   // the page may still be drawing (menus, lists): try again for a moment until it is long enough
  const go = () => { window.scrollTo(0, s.y); if (Math.abs(window.scrollY - s.y) > 2 && ++n < 15) setTimeout(go, 100); };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', go); else go();
})();

/* Emoji -> plain line icons (same meaning, no coloured emoji). 🎁 (combo) is kept; an emoji without a matching icon is left as it is.
   Works on anything drawn on the page, also later (menus, cart, lists). The LiveChat panel is not touched. */
(() => {
  const P = {
    lock: '<rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/>',
    unlock: '<rect x="5" y="11" width="14" height="9" rx="2"/><path d="M8 11V8a4 4 0 0 1 7.5-2"/>',
    trash: '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v6M14 11v6"/>',
    pencil: '<path d="M4 20l1-4L16 5l3 3L8 19z"/><path d="M14 7l3 3"/>',
    warn: '<path d="M12 4l9 16H3z"/><path d="M12 10v4M12 17v.5"/>',
    bell: '<path d="M6 16V11a6 6 0 0 1 12 0v5l2 2H4z"/><path d="M10 20a2 2 0 0 0 4 0"/>',
    hourglass: '<path d="M7 3h10M7 21h10M8 3c0 5 8 5 8 9s-8 4-8 9M16 3c0 5-8 5-8 9"/>',
    clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    checkc: '<circle cx="12" cy="12" r="9"/><path d="M8 12.5l3 3 5-6"/>',
    xc: '<circle cx="12" cy="12" r="9"/><path d="M9 9l6 6M15 9l-6 6"/>',
    ban: '<circle cx="12" cy="12" r="9"/><path d="M6 6l12 12"/>',
    box: '<path d="M3 8l9-5 9 5v9l-9 5-9-5z"/><path d="M3 8l9 5 9-5M12 13v9"/>',
    ticket: '<path d="M3 8a2 2 0 0 0 0 8v2h18v-2a2 2 0 0 1 0-8V6H3z"/><path d="M14 6v12" stroke-dasharray="2 2"/>',
    chat: '<path d="M4 5h16v11H9l-5 4z"/>',
    store: '<path d="M4 9l1-5h14l1 5M4 9a2.5 2.5 0 0 0 5 0 2.5 2.5 0 0 0 6 0 2.5 2.5 0 0 0 5 0M5 11v9h14v-9M10 20v-5h4v5"/>',
    cash: '<rect x="3" y="6" width="18" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/>',
    card: '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18M7 15h4"/>',
    link: '<path d="M10 14a4 4 0 0 0 5.7 0l3-3a4 4 0 0 0-5.7-5.7l-1 1M14 10a4 4 0 0 0-5.7 0l-3 3a4 4 0 0 0 5.7 5.7l1-1"/>',
    heart: '<path d="M12 20s-8-5-8-11a4.5 4.5 0 0 1 8-2.5A4.5 4.5 0 0 1 20 9c0 6-8 11-8 11z"/>',
    mail: '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
    chart: '<path d="M4 20V4M4 20h16M8 16v-5M13 16V8M18 16v-3"/>',
    eye: '<path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
    eyeoff: '<path d="M3 3l18 18M10 6a9 9 0 0 1 12 6 12 12 0 0 1-3 3.5M6.5 7.5A12 12 0 0 0 2 12s4 7 10 7a9 9 0 0 0 4-1M9.5 10a3 3 0 0 0 4.5 4"/>',
    checksq: '<rect x="4" y="4" width="16" height="16" rx="2"/><path d="M8 12.5l3 3 5-6"/>',
    clip: '<rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4h6v3H9zM9 12h6M9 16h6"/>',
    dot: '<circle cx="12" cy="12" r="6" fill="currentColor" stroke="none"/>',
    bookmark: '<path d="M6 3h12v18l-6-4-6 4z"/>',
    search: '<circle cx="11" cy="11" r="6"/><path d="M16 16l5 5"/>',
    users: '<circle cx="9" cy="9" r="3.5"/><path d="M3 20a6 6 0 0 1 12 0M16 6a3.5 3.5 0 0 1 0 7M18 20a6 6 0 0 0-3-5"/>',
    plus: '<path d="M12 5v14M5 12h14"/>',
    tag: '<path d="M3 12V4h8l10 10-8 8z"/><circle cx="7.5" cy="8.5" r="1.2"/>',
    bank: '<path d="M3 9l9-5 9 5zM5 10v8M10 10v8M14 10v8M19 10v8M3 20h18"/>',
    note: '<path d="M5 3h10l4 4v14H5z"/><path d="M9 12h6M9 16h4"/>',
    coins: '<ellipse cx="12" cy="6" rx="7" ry="3"/><path d="M5 6v6c0 1.7 3 3 7 3s7-1.3 7-3V6M5 12v6c0 1.7 3 3 7 3s7-1.3 7-3v-6"/>',
    folder: '<path d="M3 6h7l2 2h9v11H3z"/>',
    repeat: '<path d="M4 11V9a3 3 0 0 1 3-3h12l-3-3M20 13v2a3 3 0 0 1-3 3H5l3 3"/>',
    gear: '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M5 5l2 2M17 17l2 2M19 5l-2 2M7 17l-2 2"/>',
    flame: '<path d="M12 21c4 0 6-3 6-6 0-4-3-5-3-9-3 2-4 4-4 6-1-1-2-2-2-4-3 3-3 5-3 7 0 3 2 6 6 6z"/>',
    stop: '<rect x="6" y="6" width="12" height="12" rx="1"/>',
    utensils: '<path d="M6 3v8a2 2 0 0 0 4 0V3M8 3v18M17 3c-2 2-3 5-3 8h3v10M17 3v18"/>',
    book: '<path d="M4 4h6a3 3 0 0 1 2 1 3 3 0 0 1 2-1h6v15h-6a3 3 0 0 0-2 1 3 3 0 0 0-2-1H4z"/><path d="M12 5v15"/>',
    camera: '<path d="M4 8h3l2-3h6l2 3h3v11H4z"/><circle cx="12" cy="13" r="3.5"/>',
    cal: '<rect x="4" y="5" width="16" height="15" rx="2"/><path d="M4 10h16M8 3v4M16 3v4"/>'
  };
  const M = {'🔒':'lock','🔓':'unlock','🗑':'trash','✏':'pencil','⚠':'warn','🚨':'warn','🔔':'bell','⏳':'hourglass','⏱':'clock','🕒':'clock','✅':'checkc','❌':'xc','⛔':'ban','📦':'box','🎟':'ticket','💬':'chat','🏪':'store','💵':'cash','💳':'card','🔗':'link','💚':'heart','📨':'mail','📊':'chart','👁':'eye','🙈':'eyeoff','☑':'checksq','📋':'clip','🟢':'dot','🔖':'bookmark','🔎':'search','👥':'users','➕':'plus','🏷':'tag','🏛':'bank','📝':'note','💰':'coins','🗂':'folder','🔁':'repeat','⚙':'gear','🔥':'flame','⏹':'stop','🍽':'utensils','📚':'book','📅':'cal','📷':'camera'};
  const WARN = {'⚠':1,'🚨':1,'🔔':1,'⏳':1,'⛔':1};
  const RE = /(\p{Extended_Pictographic}|\u{1F7E2})️?/gu;
  const SKIP = {SCRIPT:1, STYLE:1, TEXTAREA:1, OPTION:1, TITLE:1, NOSCRIPT:1, SELECT:1, INPUT:1, SVG:1, svg:1};
  const svg = k => '<svg class="emi" viewBox="0 0 24 24" width="1em" height="1em" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + P[k] + '</svg>';
  function fix(t) {
    const s = t.nodeValue; RE.lastIndex = 0;
    if (!s || !RE.test(s)) return;
    const p = t.parentNode; if (!p || SKIP[p.nodeName] || (p.closest && p.closest('[class*="tc-"],[contenteditable],.no-emi'))) return;
    const head = p.closest && p.closest('h1,h2,h3,h4,.page-title,.ph-title,.nav a');
    const tpl = s.split(RE);   // [text, emoji, text, emoji ...]
    let out = '', ch = false;
    RE.lastIndex = 0;
    const parts = []; let last = 0, m;
    while ((m = RE.exec(s))) { parts.push(s.slice(last, m.index)); parts.push(m[1]); last = m.index + m[0].length; }
    parts.push(s.slice(last));
    for (let i = 0; i < parts.length; i++) {
      if (i % 2 === 0) { out += parts[i].replace(/&/g, '&amp;').replace(/</g, '&lt;'); continue; }
      const c = parts[i], k = M[c];
      if (c === '🎁' || !k) { out += c; continue; }
      if (head && !WARN[c]) { ch = true; if (/^ /.test(parts[i + 1] || '')) parts[i + 1] = parts[i + 1].slice(1); continue; }
      out += svg(k); ch = true;
    }
    if (!ch) return;
    const sp = document.createElement('span'); sp.className = 'emi-w'; sp.innerHTML = out;
    p.replaceChild(sp, t);
  }
  function scan(root) {
    if (!root || root.nodeType === 8) return;
    if (root.nodeType === 3) { fix(root); return; }
    if (root.nodeType !== 1 || SKIP[root.nodeName]) return;
    const w = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, { acceptNode: n => (n.parentNode && SKIP[n.parentNode.nodeName]) ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT });
    const L = []; let n; while ((n = w.nextNode())) L.push(n);
    L.forEach(fix);
  }
  let q = [], busy = false;
  function flush() { busy = false; const a = q; q = []; a.forEach(scan); }
  function start() {
    scan(document.body);
    new MutationObserver(ms => { ms.forEach(m => { m.addedNodes.forEach(x => q.push(x)); if (m.type === 'characterData') q.push(m.target); }); if (!busy && q.length) { busy = true; requestAnimationFrame(flush); } })
      .observe(document.body, { childList: true, subtree: true, characterData: true });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();

/* Tabs in one line on a PC: if they do not fit, shrink padding / text a step at a time (never cut or hide a tab) */
(() => {
  function fit() {
    const n = document.querySelector('.topbar .nav'); if (!n) return;
    n.classList.remove('fit1', 'fit2', 'fit3');
    if (window.innerWidth < 1101) return;
    for (const c of ['fit1', 'fit2', 'fit3']) {
      if (n.scrollWidth <= n.clientWidth + 1) break;
      n.classList.remove('fit1', 'fit2', 'fit3'); n.classList.add(c);
    }
  }
  window.addEventListener('resize', fit); window.addEventListener('load', fit);
  if (document.fonts && document.fonts.ready) document.fonts.ready.then(fit);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', fit); else fit();
})();
