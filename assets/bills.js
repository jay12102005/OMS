/* Coupon Cashier: completed tables -> take the money. The bill is printed only with the button Print bill */
(() => {
  const {t, esc, money, toast, get, postSafe, printReceipt} = OMS, $ = id => document.getElementById(id), list = $('blList');
  let bills = [], last = '', known = null, busy = false, no = 0; const pay = {};
  const pre = b => ({dine: 1, unpaid: 1, stall_name: PAGE.stall, created_label: b.label, username: PAGE.user, table: b.table, code: 'B' + b.id, total_qty: b.qty, total_amount: b.total, items: b.items.map(i => ({...i, pack: 0, disc: 0, counters: []}))});
  const card = b => `<section class="card kt-card" data-id="${b.id}"><div class="kt-head"><div><span class="kt-table">${esc(t('js.kt_table'))} <b>${esc(b.table)}</b></span><div class="muted small">B${b.id} · ${esc(b.at)} · ${esc(b.by)}</div></div><div class="bl-tot">${money(b.total)}</div></div>
    <ul class="kt-items bl-items">${b.items.map(i => `<li><b>${i.qty} ×</b><span>${esc(i.name)}</span><span class="num">${money(i.qty * i.price)}</span></li>`).join('')}</ul>
    <div class="pay">${PAGE.pays.map(p => `<label class="pay-opt"><input type="radio" name="pay${b.id}" value="${p}" ${(pay[b.id] || PAGE.pays[0]) === p ? 'checked' : ''}><span>${esc(t('pay.' + p))}</span></label>`).join('')}</div>
    <div class="kt-act"><button type="button" class="btn btn-outline" data-print>${esc(t('js.dn_print'))}</button><button type="button" class="btn btn-success btn-lg" data-pay>✔ ${esc(t('js.dn_paid_btn'))}</button></div></section>`;
  function draw() { const j = JSON.stringify(bills); if (j === last) return; last = j; list.innerHTML = bills.length ? bills.map(card).join('') : `<p class="empty card">${esc(t('js.dn_no_bills'))}</p>`; }
  async function refresh() {
    const n = ++no;
    try {
      const r = await get(PAGE.api); if (n !== no) return; bills = r.bills;
      if (known) bills.filter(b => !known.has(b.id)).forEach(b => toast(t('js.dn_new_bill', {t: b.table, amt: money(b.total)}), 'success')); known = new Set(bills.map(b => b.id)); draw();
      $('blUpd').textContent = new Date().toLocaleTimeString('en-IN', {hour: '2-digit', minute: '2-digit', second: '2-digit'}); document.body.classList.remove('offline');
    } catch (e) { if (n === no) { document.body.classList.add('offline'); $('blUpd').textContent = t('sales.offline'); if (!e.net) toast(e.message, 'error'); } }
  }
  list.addEventListener('change', e => { const c = e.target.closest('.kt-card'); if (c && e.target.type === 'radio') pay[c.dataset.id] = e.target.value; });
  list.addEventListener('click', async e => {
    const c = e.target.closest('.kt-card'), x = e.target.closest('button'); if (!c || !x || busy) return; const b = bills.find(y => y.id === +c.dataset.id); if (!b) return;
    if (x.matches('[data-print]')) return printReceipt(pre(b));
    const p = c.querySelector('input[type=radio]:checked')?.value; if (!confirm(t('js.dn_pay_q', {t: b.table, amt: money(b.total), pay: t('pay.' + p)}))) return;
    busy = true; x.disabled = true; no++;
    try { await postSafe(PAGE.api, {bill: b.id, payment: p, total: b.total}); bills = bills.filter(y => y !== b); draw(); toast(t('js.dn_paid_done', {t: b.table}), 'success'); }
    catch (err) { toast(err.message, 'error'); x.disabled = false; }
    busy = false; refresh();
  });
  document.addEventListener('visibilitychange', () => { if (!document.hidden && !busy) refresh(); });
  refresh(); setInterval(() => { if (!document.hidden && !busy) refresh(); }, 5000);
})();
