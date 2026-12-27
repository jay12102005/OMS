/* Kitchen page: coupons to make (oldest first), Order is ready, automatic print of every new coupon */
(() => {
  const SP = {1: 'js.dn_low', 2: 'js.dn_medium', 3: 'js.dn_high'};
  const {t, esc, toast, get, post, printKitchen} = OMS, API = PAGE.api, $ = id => document.getElementById(id), list = $('ktList'), auto = $('ktAuto');
  let tab = 'prep', data = {prep: [], ready: []}, last = '', known = null, busy = false, skew = 0, reqNo = 0, printing = false;
  let on = false; try { on = localStorage.getItem('oms_kprint') === '1'; } catch (e) {}   // kept on this device: only the one with the printer prints
  const showAuto = () => { auto.className = 'gd-btn ' + (on ? 'on' : 'off'); auto.setAttribute('aria-pressed', on); auto.querySelector('span').textContent = on ? PAGE.on : PAGE.off; };
  auto.addEventListener('click', () => { on = !on; try { localStorage.setItem('oms_kprint', on ? '1' : '0'); } catch (e) {} showAuto(); if (on) autoPrint(); });
  const mins = o => Math.max(0, Math.floor((Date.now() / 1000 + skew - o.ts) / 60));
  const slip = o => ({...o, stall: PAGE.stall});

  const canRej = o => PAGE.rej && o.id < 0 && tab === 'prep';   // only the orders of a table: a coupon of the cashier is paid already
  const card = o => `<section class="card kt-card" data-id="${o.id}">
    <div class="kt-head"><div><div class="mono big">${esc(o.code)}</div><div class="muted small">${esc(o.at)} · ${esc(o.by)}</div></div>
      <div class="kt-side">${o.table ? `<span class="kt-table">${esc(t('js.kt_table'))} <b>${esc(o.table)}</b></span>` : ''}${tab === 'prep' ? `<span class="badge b-amber" data-ts="${o.ts}">${mins(o)} ${esc(t('js.kt_min'))}</span>` : `<span class="badge b-green">✔ ${esc(o.ready)}</span>`}</div></div>
    <ul class="kt-items">${o.items.map(i => `<li><b>${i.qty} ×</b><span>${esc(i.name)}${i.pack ? ' 📦' : ''}${i.spice ? ` <span class="spice s${i.spice}">🌶 ${esc(t(SP[i.spice]))}</span>` : ''}</span>${canRej(o) && o.items.length > 1 ? `<button type="button" class="btn btn-sm kt-rej" data-rej="${i.line}">✕ ${esc(t('js.dn_reject'))}</button>` : ''}</li>`).join('')}</ul>
    <div class="kt-act"><button type="button" class="btn btn-outline" data-print>${esc(t('sum.print'))}</button>${canRej(o) ? `<button type="button" class="btn btn-danger" data-rej="0">✕ ${esc(t(o.items.length > 1 ? 'js.dn_reject_all' : 'js.dn_reject'))}</button>` : ''}${tab === 'prep' ? `<button type="button" class="btn btn-success btn-lg" data-ready>✔ ${esc(t('js.kt_ready'))}</button>`
      : (o.given ? `<span class="badge b-green">${esc(t('status.delivered'))}</span>` : `<button type="button" class="btn btn-ghost" data-back>↩ ${esc(t('js.kt_back'))}</button>`)}</div></section>`;
  function render() {
    $('ktN').textContent = data.prep.length ? '(' + data.prep.length + ')' : '';
    const rows = data[tab], j = tab + JSON.stringify(rows);
    if (j !== last) { last = j; list.innerHTML = rows.length ? rows.map(card).join('') : `<p class="empty card">${esc(t(tab === 'prep' ? 'js.kt_none' : 'js.kt_none_ready'))}</p>`; }
    list.querySelectorAll('[data-ts]').forEach(b => { const m = mins({ts: +b.dataset.ts}); b.textContent = m + ' ' + t('js.kt_min'); b.classList.toggle('b-red', m >= 15); b.classList.toggle('b-amber', m < 15); });
  }
  async function refresh() {
    const no = ++reqNo;
    try {
      const r = await get(API + '?action=list&tab=' + tab); if (no !== reqNo) return;
      skew = r.now - Date.now() / 1000; data = {prep: r.prep, ready: r.ready};
      const fresh = known ? r.prep.filter(o => !known.has(o.id)).length : 0; known = new Set([...(known || []), ...r.prep.map(o => o.id)]);
      if (fresh) toast(t('sales.new_orders', {n: fresh}), 'success');
      render(); $('ktUpd').textContent = new Date().toLocaleTimeString('en-IN', {hour: '2-digit', minute: '2-digit', second: '2-digit'}); document.body.classList.remove('offline');
      autoPrint();
    } catch (e) { if (no === reqNo) { document.body.classList.add('offline'); $('ktUpd').textContent = t('sales.offline'); if (e && !e.net && e.message) toast(e.message, 'error'); } }
  }
  // every coupon that was not printed yet: the server gives it to ONE screen only, then it goes to the printer
  async function autoPrint() {
    if (!on || printing) return; printing = true;
    try { for (const o of data.prep.filter(x => !x.printed)) { if (!on) break; const r = await post(API + '?action=claim', {id: o.id}); o.printed = true; if (r.mine) await printKitchen(slip(o)); } } catch (e) { /* network: the next refresh tries again */ }
    printing = false;
  }
  list.addEventListener('click', async e => {
    const c = e.target.closest('.kt-card'), b = e.target.closest('button'); if (!c || !b || busy) return;
    const o = data[tab].find(x => x.id === +c.dataset.id); if (!o) return;
    if (b.matches('[data-print]')) { printKitchen(slip(o)); return; }
    if (b.dataset.rej !== undefined) {
      const ln = +b.dataset.rej, what = (ln ? o.items.filter(i => i.line === ln) : o.items).map(i => i.qty + ' × ' + i.name).join(', ');
      if (!confirm(t('js.dn_reject_q', {t: o.table, items: what}))) return;
      busy = true; b.disabled = true; reqNo++;
      try { await post(API + '?action=reject', {id: o.id, line: ln}); toast(t('js.dn_reject_done', {t: o.table}), 'success'); } catch (err) { toast(err.message, 'error'); b.disabled = false; }
      busy = false; refresh(); return;
    }
    const back = b.matches('[data-back]'); busy = true; b.disabled = true; reqNo++;   // an answer that was on the way is old now
    try { await post(API + '?action=' + (back ? 'back' : 'ready'), {id: o.id}); data[tab] = data[tab].filter(x => x !== o); if (back) known.add(o.id); render(); toast(o.id < 0 && !back ? t('js.dn_food_ready', {t: o.table}) : t(back ? 'js.kt_backed' : 'js.kt_done', {code: o.code}), 'success'); }
    catch (err) { toast(err.message, 'error'); b.disabled = false; }
    busy = false; refresh();
  });
  document.querySelectorAll('[data-tab]').forEach(p => p.addEventListener('click', () => { document.querySelectorAll('[data-tab]').forEach(x => x.classList.toggle('active', x === p)); tab = p.dataset.tab; last = ''; render(); refresh(); }));
  document.addEventListener('visibilitychange', () => { if (!document.hidden && !busy) refresh(); });
  showAuto(); refresh(); setInterval(() => { if (!busy) refresh(); }, 5000);   // also while the page is behind another window: the printer must go on
})();
