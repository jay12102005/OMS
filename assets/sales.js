/* Sales panel: orders, per-item delivery, QR scanner, 5s auto refresh (no page reload) */
(() => {
  const {t, esc, money, weight, wtSep, toast, get, post} = OMS;
  const API = PAGE.api;
  const $ = id => document.getElementById(id);
  const listEl = $('orders'), updated = $('updated');
  const scanRes = $('scanRes'), scanModal = $('scanModal'), scanPane = $('scanPane'), listPane = $('listPane');

  const dayIn = $('dayIn'), dayBar = $('dayBar'), todayStr = dayIn.value;
  let filter = 'scan', q = '', limit = 100, lastTotal = null, lastJson = null, openCode = null, scanner = null, busy = false;
  let waitTimer = null;
  const draft = {};                       // item_id -> quantity typed by the sales person

  const badge = {pending: 'b-amber', partial: 'b-blue', delivered: 'b-green'};

  function card(o, bar) {
    const bc = badge[o.status], bl = t('status.' + o.status);
    const rows = o.items.map(it => {
      const dl = it.deliveries.map(d => `<div class="dlog">✔ ${d.qty} × <b>${esc(d.by)}</b><span class="dt"> · ${esc(d.at)}</span></div>`).join('');
      const val = Math.min(draft[it.id] ?? it.pending, it.pending);
      const act = it.pending > 0 && o.wait > 0
        ? `<span class="badge b-amber" data-wait="${o.wait}">⏳ ${esc(t('sales.wait', {n: o.wait}))}</span>`
        : it.pending > 0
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
        <td class="c-item"><b>${esc(it.name)}</b><div class="muted small">${money(it.price)}${wtSep(it.weight)}${it.pack > 0 ? ' · 📦 ' + esc(t('rec.pack')) + ' +' + money(it.pack) : ''}</div>${dl}</td>
        <td class="num c-num">${it.qty}</td>
        <td class="num c-num">${it.delivered}</td>
        <td class="num c-num">${it.pending}</td>
        <td class="act">${act}</td></tr>`;
    }).join('');
    return `<section class="card order-card" data-code="${esc(o.code)}">${bar ? `<div class="alert alert-error card-bar">${esc(bar)}</div>` : ''}
      <div class="order-card-head">
        <div><div class="oc-code mono big">${esc(o.code)}</div><div class="muted small">${esc(o.customer)} · ${esc(o.created_label)}</div></div>
        <div class="oc-badges"><span class="badge ${o.payment === 'online' ? 'b-blue' : 'b-grey'}">${esc(t('pay.' + o.payment))}</span><span class="badge ${bc}">${bl}</span></div>
      </div>
      <table class="otable"><thead><tr><th>${esc(t('th.item'))}</th><th class="num c-num"><span class="lg">${esc(t('th.ordered'))}</span><span class="sm">${esc(t('th.qty'))}</span></th><th class="num c-num"><span class="lg">${esc(t('th.delivered'))}</span><span class="sm">${esc(t('th.done'))}</span></th><th class="num c-num"><span class="lg">${esc(t('th.pending'))}</span><span class="sm">${esc(t('th.left'))}</span></th><th class="c-act">${esc(t('th.delivery'))}</th></tr></thead><tbody>${rows}</tbody></table>
      <div class="order-card-foot"><span>${o.total_qty} ${esc(t('th.qty'))}${wtSep(o.total_weight)} · <b>${money(o.total_amount)}</b></span></div>
    </section>`;
  }

  dayIn.addEventListener('change', () => { if (!dayIn.value) dayIn.value = todayStr; lastJson = null; limit = 100; refresh(); });
  $('dayToday').addEventListener('click', () => { dayIn.value = todayStr; lastJson = null; limit = 100; refresh(); });

  const typing = () => { const a = document.activeElement; return a && a.matches && a.matches('input[data-qty]'); };

  function renderList(orders, total) {
    const more = total > orders.length
      ? `<button class="btn btn-outline btn-block" data-more>${esc(t('sales.more', {n: orders.length, total}))}</button>` : '';
    listEl.innerHTML = orders.length ? orders.map(o => card(o)).join('') + more
      : `<p class="empty card">${esc(filter === 'open' ? t('sales.none_pending') : t('sales.none_found'))}</p>`;
    clearTimeout(waitTimer); const mw = Math.min(...orders.map(o => o.wait || 0).filter(w => w > 0), Infinity); if (mw < Infinity) waitTimer = setTimeout(() => { lastJson = null; refresh(); }, mw * 1000 + 300);   // a coupon that is too new: the Delivery button comes by itself
    $('countInfo').textContent = total ? t(filter === 'open' ? 'sales.count_pending' : 'sales.count_total', {total}) + (total > orders.length ? t('sales.count_latest', {n: orders.length}) : '') : '';
  }

  async function refresh() {
    if (busy || filter === 'scan') return;
    busy = true;
    try {
      const r = await get(`${API}?action=list&status=${filter}&q=${encodeURIComponent(q)}&limit=${limit}&day=${encodeURIComponent(dayIn.value || '')}`);
      const json = JSON.stringify([r.orders, r.total]);
      if (filter === 'open' && !q && lastTotal !== null && r.total > lastTotal) toast(t('sales.new_orders', {n: r.total - lastTotal}), 'success');
      lastTotal = (filter === 'open' && !q) ? r.total : null;
      if (json !== lastJson && !typing()) { lastJson = json; renderList(r.orders, r.total); }   // only when changed, and not while typing
      updated.textContent = new Date().toLocaleTimeString('en-IN', {hour: '2-digit', minute: '2-digit', second: '2-digit'});
      document.body.classList.remove('offline');
    } catch (e) { document.body.classList.add('offline'); updated.textContent = t('sales.offline'); }
    busy = false;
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
    if (!b) return;
    const id = b.dataset.deliver;
    const inp = b.closest('.deliver').querySelector('input[data-qty]');
    const qty = parseInt(inp.value, 10), max = parseInt(inp.max, 10);
    if (!qty || qty < 1) return toast(t('sales.bad_qty'), 'error');
    if (qty > max) return toast(t('sales.only_pending', {n: max}), 'error');
    b.disabled = true;
    try {
      const r = await post(`${API}?action=deliver`, {item_id: +id, qty});
      delete draft[id];
      toast(t('sales.delivered_toast', {n: qty}), 'success');
      if (openCode === r.order.code && scanRes.firstChild) showOrder(r.order);
      lastJson = null; document.activeElement.blur(); await refresh();
    } catch (err) { toast(err.message, 'error'); b.disabled = false; }
  });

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
  function showOrder(o, bar) { scanRes.innerHTML = card(o, bar && o.status === 'delivered' ? t('sales.bar_delivered') : ''); }
  async function openOrder(code) {
    try {
      const r = await get(`${API}?action=get&code=${encodeURIComponent(code)}`);
      openCode = r.order.code;
      showOrder(r.order, true);
      return true;
    } catch (e) {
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
    if (typeof Html5Qrcode === 'undefined') { $('scanMsg').textContent = t('sales.scan_unavailable'); return; }
    try {
      scanner = new Html5Qrcode('reader');
      let done = false;
      await scanner.start({facingMode: 'environment'}, {fps: 10, qrbox: {width: 230, height: 230}}, async text => {
        if (done) return;
        const code = String(text).trim();
        if (!/^[A-Za-z0-9]{6}$/.test(code)) { $('scanMsg').textContent = t('sales.scan_foreign'); return; }
        done = true;
        await closeScan();
        await openOrder(code);
      }, () => {});
      $('scanMsg').textContent = t('sales.scan_hold');
      OMS.camFocus(OMS.readerTrack, document.getElementById('reader'));   // auto focus (+ tap to focus)
    } catch (e) {
      scanner = null;
      $('scanMsg').textContent = t('sales.scan_nocam');
    }
  }

  $('btnScan').addEventListener('click', startScan);
  $('manualForm').addEventListener('submit', async e => {
    e.preventDefault();
    const code = $('manualCode').value.trim();
    if (!code) return;
    await openOrder(code); $('manualCode').value = '';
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
      if (r.token !== pingTok || Date.now() - lastFull > 60000) { pingTok = r.token; lastFull = Date.now(); await refresh(); }
    } catch (e) { /* network hiccup: try again next time */ }
  }, 15000), Math.random() * 15000);
})();
