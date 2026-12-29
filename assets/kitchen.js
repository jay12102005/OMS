/* Kitchen page: coupons to make (oldest first), Order is ready, automatic print of every new order. A stall with an Order person shows its tables: every table is an open card with its orders */
(() => {
  const SP = {1: 'js.dn_low', 2: 'js.dn_medium', 3: 'js.dn_high'};
  const {t, esc, toast, get, post, printKitchen} = OMS, API = PAGE.api, $ = id => document.getElementById(id), list = $('ktList'), auto = $('ktAuto');
  let tab = 'prep', data = {prep: [], ready: []}, tables = [], last = '', lastG = '', loaded = false, known = null, busy = false, skew = 0, reqNo = 0, printing = false;
  let on = false; try { on = localStorage.getItem('oms_kprint') === '1'; } catch (e) {}   // kept on this device: only the one with the printer prints
  const showAuto = () => { auto.className = 'gd-btn ' + (on ? 'on' : 'off'); auto.setAttribute('aria-pressed', on); auto.querySelector('span').textContent = on ? PAGE.on : PAGE.off; };
  auto.addEventListener('click', () => { on = !on; try { localStorage.setItem('oms_kprint', on ? '1' : '0'); } catch (e) {} showAuto(); if (on) autoPrint(); });
  const mins = o => Math.max(0, Math.floor((Date.now() / 1000 + skew - o.ts) / 60));
  const slip = o => ({...o, stall: PAGE.stall});

  const canRej = (o, st) => PAGE.rej && o.id < 0 && st === 'prep';   // only the orders of a table: a coupon of the cashier is paid already
  const card = (o, st, sub) => `<section class="${sub ? 'kt-sub' : 'card'} kt-card" data-id="${o.id}" data-st="${st}">
    <div class="kt-head"><div><div class="mono big">${esc(o.code)}</div><div class="muted small">${esc(o.at)} · ${esc(o.by)}</div></div>
      <div class="kt-side">${o.table && !sub ? `<span class="kt-table">${esc(t('js.kt_table'))} <b>${esc(o.table)}</b></span>` : ''}${st === 'prep' ? `<span class="badge b-amber" data-ts="${o.ts}">${mins(o)} ${esc(t('js.kt_min'))}</span>` : `<span class="badge b-green">✔ ${esc(o.ready)}</span>`}</div></div>
    <ul class="kt-items">${o.items.map(i => `<li><b>${i.qty} ×</b><span>${esc(i.name)}${i.no ? ` <span class="kt-no">${esc(t('js.kt_no', {n: i.no}))}</span>` : ''}${i.pack ? ' 📦' : ''}${i.spice ? ` <span class="spice s${i.spice}">🌶 ${esc(t(SP[i.spice]))}</span>` : ''}</span>${canRej(o, st) && o.items.length > 1 ? `<button type="button" class="btn btn-sm kt-rej" data-rej="${i.line}">✕ ${esc(t('js.dn_reject'))}</button>` : ''}</li>`).join('')}</ul>
    <div class="kt-act"><button type="button" class="btn btn-outline" data-print>${esc(t('sum.print'))}</button>${canRej(o, st) ? `<button type="button" class="btn btn-danger" data-rej="0">✕ ${esc(t(o.items.length > 1 ? 'js.dn_reject_all' : 'js.dn_reject'))}</button>` : ''}${st === 'prep' ? `<button type="button" class="btn btn-success btn-lg" data-ready>✔ ${esc(t('js.kt_ready'))}</button>`
      : (o.given ? `<span class="badge b-green">${esc(t('status.delivered'))}</span>` : `<button type="button" class="btn btn-ghost" data-back>↩ ${esc(t('js.kt_back'))}</button>`)}</div></section>`;
  const inList = k => PAGE.dn ? data[k].filter(o => o.id > 0) : data[k];   // with tables: only the coupons of the cashier (if there are any) stay in the list
  const of = (k, id) => data[k].filter(o => o.id < 0 && o.tid === id);
  function render() {
    if (!loaded) return;
    if (PAGE.dn) {
      const all = [...tables]; [...data.prep, ...data.ready].forEach(o => { if (o.id < 0 && !all.some(x => x.id === o.tid)) all.push({id: o.tid, name: o.table}); });
      const full = all.filter(x => of('prep', x.id).length || of('ready', x.id).length), empty = all.filter(x => !full.includes(x));
      const j = JSON.stringify([full.map(x => [x, of('prep', x.id), of('ready', x.id)]), empty]);
      if (j !== lastG) { lastG = j;   // every table with orders is an open card with its orders in it, the tables without an order are small below
        $('ktTables').innerHTML = full.map(x => { const p = of('prep', x.id), r = of('ready', x.id); return `<section class="card kt-grp ${p.length ? 'open' : 'done'}"><h2>${esc(t('js.kt_table'))} ${esc(x.name)}<span>${p.length ? `<span class="badge b-amber">👨‍🍳 ${esc(t('js.kt_n_make', {n: p.length}))}</span>` : ''}${r.length ? ` <span class="badge b-green">✔ ${esc(t('js.kt_n_ready', {n: r.length}))}</span>` : ''}</span></h2>${p.map(o => card(o, 'prep', true)).join('')}${r.map(o => card(o, 'ready', true)).join('')}</section>`; }).join('');
        $('ktEmpty').innerHTML = all.length ? empty.map(x => `<div class="wt-tile free"><b>${esc(x.name)}</b><small>${esc(t('js.kt_no_order'))}</small></div>`).join('') : `<p class="empty card">${esc(t('js.dn_no_tables'))}</p>`;
      }
      $('ktTables').hidden = !full.length; $('ktEmpty').hidden = all.length > 0 && !empty.length;
    }
    const rows = inList(tab), j = tab + JSON.stringify(rows), n = inList('prep').length, show = !PAGE.dn || n > 0 || inList('ready').length > 0;
    $('ktN').textContent = n ? '(' + n + ')' : ''; $('ktPills').hidden = !show; list.hidden = !show; $('ktCoup').hidden = !PAGE.dn || !show;
    if (j !== last) { last = j; list.innerHTML = rows.length ? rows.map(o => card(o, tab)).join('') : `<p class="empty card">${esc(t(tab === 'prep' ? 'js.kt_none' : 'js.kt_none_ready'))}</p>`; }
    document.querySelectorAll('.kt-card [data-ts]').forEach(b => { const m = mins({ts: +b.dataset.ts}); b.textContent = m + ' ' + t('js.kt_min'); b.classList.toggle('b-red', m >= 15); b.classList.toggle('b-amber', m < 15); });
  }
  async function refresh() {
    const no = ++reqNo;
    try {
      const r = await get(API + '?action=list&tab=' + (PAGE.dn ? 'ready' : tab)); if (no !== reqNo) return;
      if (!!r.tables !== !!PAGE.dn) { location.reload(); return; }   // the Order person was switched on / off for this stall meanwhile
      skew = r.now - Date.now() / 1000; data = {prep: r.prep, ready: r.ready}; tables = r.tables || []; loaded = true;
      const fresh = known ? r.prep.filter(o => !known.has(o.id)) : [], c = fresh.filter(o => o.id > 0 || !PAGE.dn).length; known = new Set([...(known || []), ...r.prep.map(o => o.id)]);
      if (c) toast(t('sales.new_orders', {n: c}), 'success');
      if (PAGE.dn) { const nt = [...new Set(fresh.filter(o => o.id < 0).map(o => o.table))]; if (nt.length) toast(t('js.kt_new_t', {t: nt.join(', ')}), 'success'); }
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
  async function press(e) {
    const c = e.target.closest('.kt-card'), b = e.target.closest('button'); if (!c || !b || busy) return;
    const st = c.dataset.st, o = data[st].find(x => x.id === +c.dataset.id); if (!o) return;
    if (b.matches('[data-print]')) { printKitchen(slip(o)); return; }
    if (b.dataset.rej !== undefined) {
      const ln = +b.dataset.rej, what = (ln ? o.items.filter(i => i.line === ln) : o.items).map(i => i.qty + ' × ' + i.name).join(', ');
      if (!confirm(t('js.dn_reject_q', {t: o.table, items: what}))) return;
      busy = true; b.disabled = true; reqNo++;
      try { await post(API + '?action=reject', {id: o.id, line: ln}); toast(t('js.dn_reject_done', {t: o.table}), 'success'); } catch (err) { toast(err.message, 'error'); b.disabled = false; }
      busy = false; refresh(); return;
    }
    const back = b.matches('[data-back]'); busy = true; b.disabled = true; reqNo++;   // an answer that was on the way is old now
    try { await post(API + '?action=' + (back ? 'back' : 'ready'), {id: o.id}); data[st] = data[st].filter(x => x !== o); if (back) known.add(o.id); render(); toast(o.id < 0 && !back ? t('js.dn_food_ready', {t: o.table}) : t(back ? 'js.kt_backed' : 'js.kt_done', {code: o.code}), 'success'); }
    catch (err) { toast(err.message, 'error'); b.disabled = false; }
    busy = false; refresh();
  }
  list.addEventListener('click', press); $('ktTables').addEventListener('click', press);
  document.querySelectorAll('[data-tab]').forEach(p => p.addEventListener('click', () => { document.querySelectorAll('[data-tab]').forEach(x => x.classList.toggle('active', x === p)); tab = p.dataset.tab; last = ''; render(); refresh(); }));
  document.addEventListener('visibilitychange', () => { if (!document.hidden && !busy) refresh(); });
  showAuto(); refresh(); setInterval(() => { if (!busy) refresh(); }, 5000);   // also while the page is behind another window: the printer must go on
})();
