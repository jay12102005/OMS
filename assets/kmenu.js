/* Menu page of the stall admin: the switches "Kitchen" and "Number" are saved without loading the page again (a long list stays where it is) */
(() => {
  const {toast, t} = OMS;
  const show = (f, on) => { const b = f.querySelector('.sw'); b.className = 'sw ' + (on ? 'sw-on' : 'sw-off'); b.setAttribute('aria-pressed', on); b.querySelector('span').textContent = on ? PAGE.on : PAGE.off; f.elements.on.value = on ? '0' : '1'; };
  const row = (tr, on) => { const n = tr.querySelector('.kt-nbox'); if (n) n.hidden = !on; };   // the number belongs to the kitchen: no kitchen, no number
  document.addEventListener('submit', async e => {
    const f = e.target.closest('.kt-f'); if (!f) return;
    e.preventDefault(); const b = f.querySelector('button'); if (b.disabled) return;
    const on = f.elements.on.value === '1', what = f.elements.do.value, d = new FormData(f); d.append('ajax', '1'); b.disabled = true;
    try {
      const r = await fetch(location.href, {method: 'POST', body: d, credentials: 'same-origin'}), ct = r.headers.get('content-type') || '';
      if (!ct.includes('json')) { location.reload(); return; }   // logged out meanwhile
      const j = await r.json(); if (!j.ok) throw new Error(j.error || t('err.generic'));
      if (what === 'kitchen_all') f.closest('section').querySelectorAll('tbody tr').forEach(tr => { const k = [...tr.querySelectorAll('.kt-f')].find(x => x.elements.do.value === 'kitchen'); if (k) { show(k, on); row(tr, on); } });
      else { show(f, on); if (what === 'kitchen') row(f.closest('tr'), on); }
      toast(j.msg, 'success');
    } catch (err) { toast(err instanceof TypeError ? t('err.network') : err.message, 'error'); }
    b.disabled = false;
  });
})();
