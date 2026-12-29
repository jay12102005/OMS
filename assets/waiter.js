/* Order person: tables -> menu with spicy level -> Add (kitchen) -> Complete (cashier) */
(() => {
  const {t, esc, money, toast, get, post, postSafe, newRid} = OMS, API = PAGE.api, $ = id => document.getElementById(id);
  const SP = {1: 'js.dn_low', 2: 'js.dn_medium', 3: 'js.dn_high'}, sp = n => n ? `<span class="spice s${n}">🌶 ${esc(t(SP[n]))}</span>` : '';
  let tables = [], pays = [], payIds = null, lastP = '', cur = null, bill = null, items = [], q = '', draft = {}, pick = {}, pr = {}, busy = false, no = 0, prepWas = null, rejWas = {}, pend = null, lastT = '', lastB = '';
  const k = (id, s) => id + '|' + s + '|' + (priceOf(id) ?? ''), priceOf = id => { const i = item(id), p = pr[id]; return i && (i.prices || []).slice(1).includes(p) ? p : null; };   // a draft line = item | spicy level | price (empty = the first price)
  const sel = i => i.spicy ? (pick[i.id] || 2) : 0, item = id => items.find(x => x.id === +id);
  const count = id => Object.keys(draft).filter(x => x.split('|')[0] === String(id)).reduce((a, x) => a + draft[x], 0);

  function drawTables() {
    const h = tables.length ? tables.map(x => `<button type="button" class="wt-tile ${x.state}" data-t="${x.id}"><b>${esc(x.name)}</b>${x.state === 'free' ? `<small>${esc(t('js.dn_free'))}</small>`
      : `<span>${money(x.total)}</span><small>${esc(t(x.prep ? 'status.prep' : (x.qty ? 'status.ready' : 'js.dn_rejected')))}</small>${x.rej && x.qty ? `<small class="wt-rj">✕ ${esc(t('js.dn_rejected'))}: ${x.rej}</small>` : ''}`}</button>`).join('')
      : `<p class="empty card">${esc(t('js.dn_no_tables'))} <a href="${esc(PAGE.tables)}">${esc(t('js.dn_create'))}</a></p>`;
    if (h !== lastT) { lastT = h; $('wtTables').innerHTML = h; }
  }
  const line = (b, l) => l.rej ? `<li class="rej"><b>${l.qty} ×</b><span>${esc(l.name)}</span><em class="badge b-red">${esc(t('js.dn_rejected'))}</em><span class="num">${money(0)}</span><i></i></li>` : `<li><b>${l.qty} ×</b><span>${esc(l.name)} ${sp(l.spice)}</span><em class="${l.ready ? 'ok' : ''}">${l.ready ? '✔' : '👨‍🍳'}</em><span class="num">${money(l.price * l.qty)}</span>${l.del ? `<button type="button" class="btn btn-ghost btn-sm" data-del="${l.id}" aria-label="${esc(t('js.dn_remove'))}">✕</button>` : '<i></i>'}</li>`;
  // completed bills that are not paid yet: their tables are free already, the cards stay until the cashier has the money
  function drawPays() {
    const h = pays.map(b => `<section class="card" data-tid="${b.tid}" data-b="${b.id}"><div class="page-head"><h2>${esc(t('js.kt_table'))} ${esc(b.table)} <small class="muted">B${b.id} · ${esc(b.at)}</small></h2><span class="badge b-blue">${esc(t('js.dn_at_cashier'))}</span></div>
      <ul class="wt-lines">${b.lines.map(l => line(b, l)).join('')}</ul><div class="wt-total"><span>${esc(t('common.total'))}</span><b>${money(b.total)}</b></div>
      <p class="muted small">${esc(t('js.dn_wait_pay'))}</p><button type="button" class="btn btn-outline btn-block" data-reopen="${b.id}">↩ ${esc(t('js.dn_reopen'))}</button></section>`).join('');
    if (h !== lastP) { lastP = h; $('wtPay').innerHTML = h; $('wtPayT').innerHTML = h; }
    $('wtPay').hidden = !!cur || !pays.length; let n = 0; $('wtPayT').querySelectorAll('[data-tid]').forEach(c => { c.hidden = !cur || +c.dataset.tid !== cur.id; if (!c.hidden) n++; }); $('wtPayT').hidden = !n;
  }
  function drawBill() {
    const b = bill, h = `<div class="page-head"><h2>${esc(t('js.kt_table'))} ${esc(cur.name)}</h2>${b ? `<span class="badge ${b.prep ? 'b-amber' : (b.qty ? 'b-green' : 'b-red')}">${esc(t(b.prep ? 'status.prep' : (b.qty ? 'status.ready' : 'js.dn_rejected')))}</span>` : ''}</div>`
      + (b ? `<ul class="wt-lines">${b.lines.map(l => line(b, l)).join('')}</ul>
        <div class="wt-total"><span>${esc(t('common.total'))}</span><b>${money(b.total)}</b></div>
        ${!b.qty ? `<button type="button" class="btn btn-outline btn-block" data-free>${esc(t('js.dn_free_table'))}</button>` : b.prep ? `<p class="alert alert-info wt-wait">👨‍🍳 ${esc(t('js.dn_wait_kitchen'))}</p>` : `<button type="button" class="btn btn-success btn-lg btn-block" data-complete>✔ ${esc(t('js.dn_complete'))}</button>`}`
      : `<p class="muted">${esc(t('js.dn_empty'))}</p>`);
    if (h !== lastB) { lastB = h; $('wtBill').innerHTML = h; }
    drawBar();
  }
  function drawMenu() {
    const f = items.filter(i => !q || i.name.toLowerCase().includes(q)), cats = [...new Set(f.map(i => i.cat))];
    $('wtMenu').innerHTML = cats.map(c => `<h3 class="wt-cat">${esc(c)}</h3><div class="wt-menu">${f.filter(i => i.cat === c).map(i => { const s = sel(i), n = draft[k(i.id, s)] || 0, off = i.stopped || i.stock < 1;
      return `<div class="wt-item ${off ? 'off' : ''} ${count(i.id) ? 'on' : ''}" data-i="${i.id}"><b>${esc(i.name)}</b><div class="wt-pr">${i.stopped === 2 ? '' : (i.prices ? `<select class="mp-sel" data-p="${i.id}" aria-label="${esc(t('js.mp_pick'))}">${i.prices.map((p, x) => `<option value="${x ? p : ''}" ${(x ? p : null) === priceOf(i.id) ? 'selected' : ''}>${esc(money(p))}</option>`).join('')}</select>` : money(i.price))} <small class="muted">${esc(off ? t('js.dn_out') : t('js.dn_left', {n: i.stock}))}</small></div>
        ${i.spicy ? `<div class="wt-sp">${[1, 2, 3].map(x => `<button type="button" data-s="${x}" class="s${x} ${s === x ? 'sel' : ''}" title="${esc(t(SP[x]))}" aria-label="${esc(t(SP[x]))}" aria-pressed="${s === x}"><span class="ch">${'<i></i>'.repeat(x)}</span></button>`).join('')}</div>` : ''}
        <div class="wt-qty"><button type="button" data-q="-1" ${n ? '' : 'disabled'}>−</button><b>${n}</b><button type="button" data-q="1" ${off ? 'disabled' : ''}>+</button></div></div>`; }).join('')}</div>`).join('') || `<p class="empty card">${esc(t(items.length ? 'js.dn_nofind' : 'js.dn_nomenu'))}</p>`;
  }
  function drawBar() {
    const ks = Object.keys(draft).filter(x => draft[x] > 0 && item(x.split('|')[0])), bar = $('wtBar'); bar.hidden = !ks.length; if (bar.hidden) return;
    let sum = 0; const l = ks.map(x => { const [id, s, p] = x.split('|'), i = item(id); sum += (p ? +p : i.price) * draft[x]; return `<li><b>${draft[x]} ×</b> ${esc(i.name)}${i.prices ? ' (' + esc(money(p ? +p : i.price)) + ')' : ''} ${sp(+s)} <button type="button" data-x="${x}">✕</button></li>`; }).join('');
    bar.innerHTML = `<ul>${l}</ul><button type="button" class="btn btn-primary btn-lg" data-add ${busy ? 'disabled' : ''}>${esc(t('js.dn_add'))} · ${money(sum)}</button>`;
  }
  async function refresh() {
    const n = ++no;
    try {
      const r = await get(API + '?action=list'), b = cur ? await get(API + '?action=table&id=' + cur.id) : null, m = cur ? await get(API + '?action=menu') : null; if (n !== no) return;
      if (prepWas) r.tables.forEach(x => { if (x.state === 'free') return; if (x.rej > (rejWas[x.bill] || 0)) toast(t('js.dn_rej_note', {t: x.name}), 'error'); if (prepWas[x.bill] > 0 && !x.prep && x.qty) toast(t('js.dn_food_ready', {t: x.name}), 'success'); });
      prepWas = Object.fromEntries(r.tables.map(x => [x.bill, x.prep])); rejWas = Object.fromEntries(r.tables.map(x => [x.bill, x.rej])); tables = r.tables; drawTables();
      if (payIds) payIds.filter(x => !r.pay.some(y => y.id === x.id) && !r.tables.some(y => y.bill === x.id)).forEach(x => toast(t('js.dn_closed', {t: x.table}), 'success'));   // paid: the card goes away by itself
      pays = r.pay; payIds = pays.map(x => ({id: x.id, table: x.table})); drawPays();
      if (cur && b) { bill = b.bill; if (JSON.stringify(items) !== JSON.stringify(m.items) && !document.activeElement?.matches('select[data-p]')) { items = m.items; drawMenu(); } drawBill(); }
      $('wtUpd').textContent = new Date().toLocaleTimeString('en-IN', {hour: '2-digit', minute: '2-digit', second: '2-digit'}); document.body.classList.remove('offline');
    } catch (e) { if (n === no) { document.body.classList.add('offline'); $('wtUpd').textContent = t('sales.offline'); if (!e.net) toast(e.message, 'error'); } }
  }
  const show = x => { cur = x; bill = null; draft = {}; pick = {}; pr = {}; pend = null; items = []; q = ''; lastB = ''; $('wtSearch').value = ''; $('wtTables').hidden = !!x; $('wtOrder').hidden = !x; drawPays(); if (x) { drawBill(); $('wtMenu').innerHTML = `<p class="muted">${esc(t('js.loading'))}</p>`; } $('wtBar').hidden = true; scrollTo(0, 0); refresh(); };
  $('wtTables').addEventListener('click', e => { const b = e.target.closest('[data-t]'); if (b) show(tables.find(x => x.id === +b.dataset.t)); });
  $('wtBack').addEventListener('click', () => { if (!Object.values(draft).some(Boolean) || confirm(t('js.dn_leave'))) show(null); });
  $('wtSearch').addEventListener('input', e => { q = e.target.value.trim().toLowerCase(); drawMenu(); });
  $('wtMenu').addEventListener('click', e => {
    const c = e.target.closest('.wt-item'), b = e.target.closest('button'); if (!c || !b || busy) return; const i = item(c.dataset.i); if (!i) return;
    if (b.dataset.s) pick[i.id] = +b.dataset.s;
    else { const x = k(i.id, sel(i)), d = +b.dataset.q; if (d > 0 && count(i.id) >= i.stock) return toast(t('js.dn_left', {n: i.stock}), 'error'); draft[x] = Math.max(0, (draft[x] || 0) + d); if (!draft[x]) delete draft[x]; }
    drawMenu(); drawBar();
  });
  $('wtMenu').addEventListener('change', e => { const s = e.target; if (!s.matches('select[data-p]')) return; if (s.value) pr[s.dataset.p] = +s.value; else delete pr[s.dataset.p]; s.blur(); drawMenu(); });
  async function act(f) { if (busy) return; busy = true; no++; drawBar(); try { await f(); } catch (e) { toast(e.message, 'error'); } busy = false; lastB = ''; if (cur) drawBill(); refresh(); }
  $('wtBar').addEventListener('click', e => {
    const x = e.target.closest('[data-x]'); if (x && !busy) { delete draft[x.dataset.x]; drawMenu(); drawBar(); return; }
    if (e.target.closest('[data-add]')) act(async () => {
      const its = Object.keys(draft).filter(x => item(x.split('|')[0])).map(x => ({id: +x.split('|')[0], spice: +x.split('|')[1], qty: draft[x], ...(x.split('|')[2] ? {price: +x.split('|')[2]} : {})})), sig = JSON.stringify([cur.id, its]);
      if (!pend || pend.sig !== sig) pend = {sig, rid: newRid()};   // the answer was lost: the next press sends the same id, the server saves it once
      const r = await postSafe(API + '?action=add', {table: cur.id, bill: bill ? bill.id : 0, rid: pend.rid, items: its}); pend = null; draft = {}; pick = {}; pr = {}; bill = r.bill; drawMenu(); toast(t('js.dn_sent'), 'success'); scrollTo({top: 0, behavior: 'smooth'});
    });
  });
  $('wtBill').addEventListener('click', e => {
    const b = e.target.closest('button'); if (!b || busy || !bill) return;
    if (b.dataset.del) { if (confirm(t('js.dn_remove_q'))) act(async () => { bill = (await post(API + '?action=remove', {table: cur.id, line: +b.dataset.del})).bill; }); }
    else if (b.matches('[data-free]')) act(async () => { await post(API + '?action=free', {table: cur.id, bill: bill.id}); show(null); });
    else if (b.matches('[data-complete]')) {
      if (Object.values(draft).some(Boolean)) return toast(t('js.dn_not_added'), 'error');
      if (confirm(t('js.dn_complete_q', {t: cur.name, amt: money(bill.total)}))) act(async () => { await post(API + '?action=complete', {table: cur.id, bill: bill.id, total: bill.total}); toast(t('js.dn_completed'), 'success'); show(null); });
    }
  });
  ['wtPay', 'wtPayT'].forEach(id => $(id).addEventListener('click', e => {
    const x = e.target.closest('[data-reopen]'), b = x && pays.find(y => y.id === +x.dataset.reopen); if (!b || busy) return;
    if (Object.values(draft).some(Boolean)) return toast(t('js.dn_not_added'), 'error');
    act(async () => { await post(API + '?action=reopen', {table: b.tid, bill: b.id}); payIds = payIds.filter(y => y.id !== b.id); pays = pays.filter(y => y !== b); show(tables.find(y => y.id === b.tid) || {id: b.tid, name: b.table}); });
  }));
  document.addEventListener('visibilitychange', () => { if (!document.hidden && !busy) refresh(); });
  refresh(); setInterval(() => { if (!document.hidden && !busy) refresh(); }, 5000);
})();
