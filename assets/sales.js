/* Sales panel: orders, per-item delivery, QR scanner, 5s auto refresh (no page reload) */
(() => {
  const {t, esc, money, weight, wtSep, toast, get, postSafe, newRid} = OMS;
  const API = PAGE.api;
  const $ = id => document.getElementById(id);
  const listEl = $('orders'), updated = $('updated');
  const scanRes = $('scanRes'), scanModal = $('scanModal'), scanPane = $('scanPane'), listPane = $('listPane');

  const dayIn = $('dayIn'), dayBar = $('dayBar'), todayStr = dayIn.value;
  let filter = 'scan', q = '', limit = 100, lastTotal = null, lastJson = null, openCode = null, scanner = null;
  let reqNo = 0, applied = 0, openNo = 0;  // answers can come back in another order than asked (slow network): an older answer never replaces a newer one
  let readySet = null;   // coupons the kitchen made ready, as last seen
  let delivering = 0, settleUntil = 0, lastTouch = 0, shown = '';
  const rids = {};                         // delivery whose answer was lost: the next press is the SAME delivery
  const draft = {};                       // item_id -> quantity typed by the sales person

  // the short name of THIS phone, saved with every delivery (so two phones with one login can be told apart)
  const DEV = (() => { let d = ''; try { d = localStorage.getItem('oms_dev') || ''; } catch (e) {} if (!/^[A-Z0-9]{4}$/.test(d)) { const c = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; d = ''; for (let i = 0; i < 4; i++) d += c[Math.floor(Math.random() * c.length)]; try { localStorage.setItem('oms_dev', d); } catch (e) {} } return d; })();
  let openHow = 'code';                   // how the order on the Scan page was opened: scan (camera / scanner) or code (typed)
  const viaTxt = d => [d.via ? t('sales.via_' + d.via) : '', d.dev].filter(Boolean).map(x => ' · ' + esc(x)).join('');

  const badge = {pending: 'b-amber', partial: 'b-blue', delivered: 'b-green'};

  function card(o, bar) {
    const bc = badge[o.status], bl = t('status.' + o.status);
    const rows = o.items.map(it => {
      const dl = it.deliveries.map(d => `<div class="dlog">✔ ${d.qty} × <b>${esc(d.by)}</b><span class="dt"> · ${esc(d.at)}${viaTxt(d)}</span></div>`).join('');
      const val = Math.min(draft[it.id] ?? it.pending, it.pending);
      const act = it.pending > 0 && it.prep ? `<span class="badge b-amber">${esc(t('status.prep'))}</span>` : it.pending > 0
        ? `<div class="deliver">
             <div class="qty-step">
               <button type="button" data-step="-1" aria-label="${esc(t('sum.dec'))}" ${val <= 1 ? 'disabled' : ''}>−</button>
               <input type="number" inputmode="numeric" min="1" max="${it.pending}" value="${val}" data-qty="${it.id}" aria-label="${esc(t('sales.qty_aria', {n: it.pending}))}">
               <button type="button" data-step="1" aria-label="${esc(t('sum.inc'))}" ${val >= it.pending ? 'disabled' : ''}>+</button>
             </div>
             <button class="btn btn-success btn-sm" data-deliver="${it.id}">${esc(t('sales.deliver_btn'))}</button>
           </div>`
        : `<span class="badge b-green">${esc(t('sales.done_badge'))}</span>`;
      return `<tr>
        <td class="c-item"><b>${esc(it.name)}</b>${it.no ? ` <span class="kt-no">${esc(t('js.kt_no', {n: it.no}))}</span>` : ''}<div class="muted small">${money(it.price)}${wtSep(it.weight)}${it.pack > 0 ? ' · 📦 ' + esc(t('rec.pack')) + ' +' + money(it.pack) : ''}</div>${dl}</td>
        <td class="num c-num">${it.qty}</td>
        <td class="num c-num">${it.delivered}</td>
        <td class="num c-num">${it.pending}</td>
        <td class="act">${act}</td></tr>`;
    }).join('');
    return `<section class="card order-card" data-code="${esc(o.code)}">${bar ? `<div class="alert alert-error card-bar">${esc(bar)}</div>` : ''}
      <div class="order-card-head">
        <div><div class="oc-code mono big">${esc(o.code)}</div><div class="muted small">${esc(o.customer)} · ${esc(o.created_label)}</div></div>
        <div class="oc-badges">${o.table ? `<span class="kt-table">${esc(t('js.kt_table'))} <b>${esc(o.table)}</b></span>` : ''}${o.kitchen && o.status !== 'delivered' && o.status !== 'refunded' ? `<span class="badge ${o.kitchen === 'prep' ? 'b-amber' : 'b-green'}">${o.kitchen === 'prep' ? '👨‍🍳' : '✔'} ${esc(t('status.' + o.kitchen))}</span>` : ''}<span class="badge ${o.payment === 'online' ? 'b-blue' : 'b-grey'}">${esc(t('pay.' + o.payment))}</span><span class="badge ${bc}">${bl}</span></div>
      </div>
      <table class="otable"><thead><tr><th>${esc(t('th.item'))}</th><th class="num c-num"><span class="lg">${esc(t('th.ordered'))}</span><span class="sm">${esc(t('th.qty'))}</span></th><th class="num c-num"><span class="lg">${esc(t('th.delivered'))}</span><span class="sm">${esc(t('th.done'))}</span></th><th class="num c-num"><span class="lg">${esc(t('th.pending'))}</span><span class="sm">${esc(t('th.left'))}</span></th><th class="c-act">${esc(t('th.delivery'))}</th></tr></thead><tbody>${rows}</tbody></table>
      <div class="order-card-foot"><span>${o.total_qty} ${esc(t('th.qty'))}${wtSep(o.total_weight)} · <b>${money(o.total_amount)}</b></span></div>
    </section>`;
  }

  dayIn.addEventListener('change', () => { if (!dayIn.value) dayIn.value = todayStr; lastJson = null; limit = 100; refresh(); });
  $('dayToday').addEventListener('click', () => { dayIn.value = todayStr; lastJson = null; limit = 100; refresh(); });

  const typing = () => { const a = document.activeElement; return a && a.matches && a.matches('input[data-qty]'); };

  // The list moves when orders come or go. A tap that was meant for one coupon must never land on the coupon that slid under the finger:
  // the card being used stays where it is on the screen, and the Delivery buttons rest for a moment after the cards moved.
  document.addEventListener('pointerdown', () => { lastTouch = Date.now(); }, true);
  addEventListener('scroll', () => { lastTouch = Date.now(); }, {passive: true});
  function settle() {
    settleUntil = Date.now() + 700; listEl.classList.add('settling');
    setTimeout(() => { if (Date.now() >= settleUntil - 5) listEl.classList.remove('settling'); }, 700);
  }
  function renderList(orders, total, pend) {
    const codes = orders.map(o => o.code).join(), moved = shown !== '' && codes !== shown; shown = codes;
    const keep = moved && (scrollY > 0 || Date.now() - lastTouch < 10000)
      ? [...listEl.querySelectorAll('.order-card')].map(c => [c.dataset.code, c.getBoundingClientRect()]).filter(x => x[1].bottom > 0 && x[1].top < innerHeight) : [];
    const more = total > orders.length
      ? `<button class="btn btn-outline btn-block" data-more>${esc(t('sales.more', {n: orders.length, total}))}</button>` : '';
    listEl.innerHTML = (pend ? itemsHtml(pend) : '') + (orders.length ? orders.map(o => card(o)).join('') + more
      : `<p class="empty card">${esc(filter === 'open' ? t('sales.none_pending') : t('sales.none_found'))}</p>`);
    for (const [code, box] of keep) { const c = [...listEl.querySelectorAll('.order-card')].find(x => x.dataset.code === code); if (c) { scrollBy({top: c.getBoundingClientRect().top - box.top, behavior: 'instant'}); break; } }
    if (moved) settle();
    $('countInfo').textContent = total && filter !== 'open' ? t('sales.count_total', {total}) + (total > orders.length ? t('sales.count_latest', {n: orders.length}) : '') : '';
  }

  // Settings > Other setting "deliver only by scan" ON: only the numbers, no coupons and no Delivery button
  function renderCounts(r) {
    const box = (k, n) => `<div class="stat"><span>${esc(t(k))}</span><b>${n}</b></div>`;
    shown = ''; $('countInfo').textContent = '';
    listEl.innerHTML = `${r.pend ? itemsHtml(r.pend) || `<p class="empty card">${esc(t('sales.none_pending'))}</p>` : `<div class="stats">${box('sales.cnt_all', r.total)}</div>`}<p class="muted small">${esc(t('sales.scan_only_note'))}</p>`;
  }

  // Pending page: how many of every item are still to be given today, one block per category
  const itemsHtml = cats => cats.map(c => `<section class="card order-card by-item"><h2>${esc(c.cat)}</h2>
      <table class="otable"><thead><tr><th>${esc(t('th.item'))}</th><th class="num">${esc(t('th.pending'))}</th></tr></thead>
      <tbody>${c.items.map(i => `<tr><td class="c-item"><b>${esc(i.name)}</b>${i.code ? `<div class="muted small mono">${esc(i.code)}</div>` : ''}</td><td class="num"><b>${i.qty}</b></td></tr>`).join('')}</tbody>
      <tfoot><tr><td><b>${esc(t('common.total'))}</b></td><td class="num"><b>${c.qty}</b></td></tr></tfoot></table></section>`).join('');

  async function refresh() {
    if (filter === 'scan') return;
    const no = ++reqNo, view = () => [filter, q, limit, dayIn.value].join('|'), asked = view();
    try {
      const r = await get(`${API}?action=list&status=${filter}&q=${encodeURIComponent(q)}&limit=${limit}&day=${encodeURIComponent(dayIn.value || '')}`);
      if (no < applied || asked !== view()) return;
      applied = no;
      const json = JSON.stringify([r.orders, r.total, r.count_only, r.pend]);
      if (filter === 'open' && !q && lastTotal !== null && r.total > lastTotal) toast(t('sales.new_orders', {n: r.total - lastTotal}), 'success');
      lastTotal = (filter === 'open' && !q) ? r.total : null;
      const rd = new Set((r.orders || []).filter(o => o.kitchen === 'ready' && o.status !== 'delivered').map(o => o.code)), nw = readySet && filter === 'open' && !q ? [...rd].filter(c => !readySet.has(c)) : [];
      if (nw.length) toast(t('sales.now_ready', {code: nw.join(', ')}), 'success');
      readySet = filter === 'open' && !q ? rd : null;
      if (json !== lastJson && !typing() && !delivering) { lastJson = json; if (r.count_only) renderCounts(r); else renderList(r.orders, r.total, r.pend); }   // only when changed, and not while typing
      updated.textContent = new Date().toLocaleTimeString('en-IN', {hour: '2-digit', minute: '2-digit', second: '2-digit'});
      document.body.classList.remove('offline');
    } catch (e) { document.body.classList.add('offline'); updated.textContent = t('sales.offline'); }
  }

  // ---- Delivery buttons (in both the list and the modal) ----
  // Quantity only from 1 up to the order's pending quantity (it can only be reduced, never increased)
  const clampQty = inp => {
    const max = parseInt(inp.max, 10); let n = parseInt(inp.value, 10);
    if (Number.isNaN(n)) return null;
    if (n > max) { n = max; toast(t('sales.over_max', {n: max}), 'error'); }
    if (n < 1) n = 1;
    if (String(n) !== inp.value) inp.value = n;
    return n;
  };
  const syncStep = box => {                       // enable/disable state of the − / + buttons
    const inp = box.querySelector('input'), n = parseInt(inp.value, 10) || 0, max = parseInt(inp.max, 10);
    box.querySelector('[data-step="-1"]').disabled = n <= 1;
    box.querySelector('[data-step="1"]').disabled = n >= max;
  };
  document.addEventListener('input', e => {
    const i = e.target.closest('input[data-qty]');
    if (!i) return;
    const n = clampQty(i);
    if (n !== null) { draft[i.dataset.qty] = n; syncStep(i.closest('.qty-step')); }
  });
  document.addEventListener('change', e => {      // when left empty, go back to the max (pending)
    const i = e.target.closest('input[data-qty]');
    if (!i) return;
    if (clampQty(i) === null) { i.value = i.max; delete draft[i.dataset.qty]; }
    syncStep(i.closest('.qty-step'));
  });
  document.addEventListener('click', e => {
    const b = e.target.closest('[data-step]');
    if (!b || b.disabled) return;
    const box = b.closest('.qty-step'), inp = box.querySelector('input'), max = parseInt(inp.max, 10);
    const n = Math.max(1, Math.min(max, (parseInt(inp.value, 10) || max) + parseInt(b.dataset.step, 10)));
    inp.value = n; draft[inp.dataset.qty] = n; syncStep(box);
  });
  document.addEventListener('click', async e => {
    const b = e.target.closest('[data-deliver]');
    if (!b || b.disabled) return;
    const how = openHow, inList = listEl.contains(b), cardEl = b.closest('.order-card');
    if (inList && Date.now() < settleUntil) return;   // the cards just moved: this tap was meant for another coupon
    const id = b.dataset.deliver;
    const inp = b.closest('.deliver').querySelector('input[data-qty]');
    const qty = parseInt(inp.value, 10), max = parseInt(inp.max, 10);
    if (!qty || qty < 1) return toast(t('sales.bad_qty'), 'error');
    if (qty > max) return toast(t('sales.only_pending', {n: max}), 'error');
    b.disabled = true; delivering++;                 // (the list also stands still while the question is open)
    if (!await askDeliver(cardEl.dataset.code, b.closest('tr').querySelector('.c-item b').textContent, qty)) { delivering--; b.disabled = false; return; }
    const key = id + '|' + qty + '|' + max, rid = rids[key] = rids[key] || newRid();
    try {
      const r = await postSafe(`${API}?action=deliver`, {item_id: +id, qty, rid, src: inList ? 'list' : 'scan', how: inList ? 'list' : how, dev: DEV});
      delete rids[key];
      delete draft[id];
      toast(t('sales.delivered_toast', {n: qty}), 'success');
      if (openCode === r.order.code && scanRes.firstChild) showOrder(r.order);
      applied = ++reqNo; lastJson = null;   // a list asked before this delivery is old now
      if (document.activeElement) document.activeElement.blur();
      if (inList && cardEl.isConnected) cardEl.outerHTML = card(r.order);   // the card stays in its place as Delivered (the next coupon does not jump under the finger); the next refresh takes it away
    } catch (err) {
      toast(err.message, 'error'); b.disabled = false;
      if (!err.net) { delete rids[key]; lastJson = null; setTimeout(refresh, 0); }
    } finally { delivering--; }
  });

  // "Give this coupon?" - the code, item and quantity are shown once more, so a wrong tap never delivers another customer's coupon
  const cfm = $('dlvModal'), cfmOk = $('dlvOk');
  let cfmDone = null;
  function askDeliver(code, item, qty) {
    if (cfmDone) return Promise.resolve(false);
    $('dlvCode').textContent = code; $('dlvItem').textContent = item + ' × ' + qty;
    cfmOk.disabled = true; cfm.hidden = false;
    setTimeout(() => { cfmOk.disabled = false; }, 350);   // a double tap on Delivery must not press Yes too
    return new Promise(res => { cfmDone = v => { cfmDone = null; cfm.hidden = true; res(v); }; });
  }
  cfmOk.addEventListener('click', () => { if (cfmDone) cfmDone(true); });
  $('dlvNo').addEventListener('click', () => { if (cfmDone) cfmDone(false); });
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && cfmDone) cfmDone(false); });

  // ---- Show more ----
  document.addEventListener('click', e => { if (e.target.closest('[data-more]')) { limit += 100; lastJson = null; refresh(); } });

  // ---- Filters / search ----
  document.querySelectorAll('.pill').forEach(p => p.addEventListener('click', () => {
    document.querySelectorAll('.pill').forEach(x => x.classList.toggle('active', x === p));
    filter = p.dataset.filter; limit = 100; lastTotal = null; lastJson = null;
    scanPane.hidden = filter !== 'scan'; listPane.hidden = filter === 'scan'; dayBar.hidden = filter !== 'all'; dayIn.value = todayStr;
    if (filter !== 'scan') refresh();
  }));

  // ---- Order modal ----
  // The order is shown as a card on the Scan page; a problem (refunded / not found / already delivered) is a red bar on top of the card, never a popup
  let openPrep = false;   // the card on the Scan page waits for the kitchen: it opens by itself when it is ready
  function showOrder(o, bar) { openPrep = o.kitchen === 'prep'; scanRes.innerHTML = card(o, bar && o.status === 'delivered' ? t('sales.bar_delivered') : (openPrep ? t(o.items.some(i => i.pending > 0 && !i.prep) ? 'sales.bar_prep_some' : 'sales.bar_prep') : '')); }
  async function openOrder(code, how) {
    const no = ++openNo; openCode = null; openPrep = false;
    scanRes.innerHTML = `<section class="card order-card"><p class="empty">${esc(code)} · ${esc(t('js.loading'))}</p></section>`;   // the previous customer's card goes away at once
    try {
      const r = await get(`${API}?action=get&code=${encodeURIComponent(code)}`);
      if (no !== openNo) return false;   // another coupon was scanned meanwhile
      openCode = r.order.code; openHow = how;
      showOrder(r.order, true);
      return true;
    } catch (e) {
      if (no !== openNo) return false;
      openCode = null;
      scanRes.innerHTML = `<section class="card order-card"><div class="alert alert-error card-bar">${esc(e.message)}</div></section>`;
      return false;
    }
  }

  // ---- QR scanner ----
  async function stopScan() {
    if (scanner) { try { await scanner.stop(); scanner.clear(); } catch (e) {} scanner = null; }
  }
  async function closeScan() { await stopScan(); scanModal.hidden = true; }

  async function startScan() {
    scanModal.hidden = false; $('scanMsg').textContent = '';
    if (!await OMS.libReady('Html5Qrcode')) { $('scanMsg').textContent = t('sales.scan_unavailable'); return; }
    try {
      scanner = new Html5Qrcode('reader');
      let done = false;
      await scanner.start({facingMode: 'environment'}, {fps: 10, qrbox: {width: 230, height: 230}}, async text => {
        if (done) return;
        const code = String(text).trim();
        if (!/^[A-Za-z0-9]{6}$/.test(code)) { $('scanMsg').textContent = t('sales.scan_foreign'); return; }
        done = true;
        await closeScan();
        await openOrder(code, 'scan');
      }, () => {});
      $('scanMsg').textContent = t('sales.scan_hold');
      OMS.camFocus(OMS.readerTrack, document.getElementById('reader'));   // auto focus (+ tap to focus)
    } catch (e) {
      scanner = null;
      $('scanMsg').textContent = t('sales.scan_nocam');
    }
  }

  $('btnScan').addEventListener('click', startScan);
  // a USB / Bluetooth scanner types the whole code in a moment, a person needs longer
  let keyT = 0, keyN = 0;
  $('manualCode').addEventListener('input', e => { if (e.target.value.length <= 1) { keyT = Date.now(); keyN = 0; } keyN++; });
  $('manualForm').addEventListener('submit', async e => {
    e.preventDefault();
    const code = $('manualCode').value.trim();
    if (!code) return;
    const how = keyN >= 6 && Date.now() - keyT < 300 ? 'scan' : 'code'; keyN = 0;
    $('manualCode').value = '';   // empty at once: a code typed / scanned while the answer is on the way is a new one (it used to open the old order again)
    await openOrder(code, how);
  });
  scanModal.querySelector('[data-close]').addEventListener('click', closeScan);
  scanModal.addEventListener('click', e => { if (e.target === scanModal) closeScan(); });

  refresh();
  // background update: every 15 seconds a tiny "did anything change?" check; the full list is loaded only when something changed (or once a minute)
  document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
  let pingTok = null, lastFull = Date.now();
  setTimeout(() => setInterval(async () => {   // random start: sellers do not all ask in the same second
    if (document.hidden) return;
    try {
      const r = await get(`${API}?action=ping`);
      if (r.token !== pingTok || Date.now() - lastFull > 60000) { pingTok = r.token; lastFull = Date.now(); if (openPrep && openCode) { const c = openCode, no = openNo, x = await get(`${API}?action=get&code=${encodeURIComponent(c)}`); if (no === openNo && openCode === c) { showOrder(x.order, true); if (!openPrep) toast(t('sales.now_ready', {code: c}), 'success'); } } await refresh(); }
    } catch (e) { /* network hiccup: try again next time */ }
  }, PAGE.kitchen ? 5000 : 15000), Math.random() * (PAGE.kitchen ? 3000 : 15000));   // with a kitchen the Serving waits for "ready": asked more often
})();
