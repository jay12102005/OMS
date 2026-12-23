/* User cash collection: live amounts (notes, coins, online) and the totals; the button works only once */
(() => {
  const {money} = OMS;
  const notes = [...document.querySelectorAll('input[data-note]')];
  const coin = document.getElementById('ucCoin'), online = document.getElementById('ucOnline');
  const num = el => Math.max(0, parseFloat(el.value) || 0);
  const calc = () => {
    let cash = 0;
    notes.forEach(i => { const a = Math.max(0, parseInt(i.value, 10) || 0) * +i.dataset.note; cash += a; document.querySelector(`[data-line="${i.dataset.note}"]`).textContent = money(a); });
    const c = num(coin), o = num(online); cash += c;
    document.getElementById('ucCoinAmt').textContent = money(c);
    document.getElementById('ucOnlineAmt').textContent = money(o);
    document.getElementById('ucCash').textContent = money(cash);
    document.getElementById('ucGrand').textContent = money(cash + o);
    return cash + o;
  };
  [...notes, coin, online].forEach(i => i.addEventListener('input', calc));
  const form = document.getElementById('ucForm'); let sent = false;
  // Cash: notes + coin. Online: only the amount (no notes).
  const mode = () => (form.querySelector('input[name=mode]:checked') || {}).value || 'cash';
  const applyMode = () => {
    const on = mode() === 'online';
    form.querySelectorAll('.m-cash').forEach(r => { r.hidden = on; if (on) r.querySelectorAll('input').forEach(i => { i.value = ''; }); });
    form.querySelectorAll('.m-online').forEach(r => { r.hidden = !on; if (!on) r.querySelectorAll('input').forEach(i => { i.value = ''; }); });
    calc();
  };
  form.querySelectorAll('input[name=mode]').forEach(r => r.addEventListener('change', applyMode));
  form.addEventListener('submit', e => {
    const g = calc();
    if (sent || g <= 0) { e.preventDefault(); return; }
    if (!confirm(OMS.t('js.uc_confirm', {amt: money(g)}))) { e.preventDefault(); return; }
    sent = true; document.getElementById('ucBtn').disabled = true;
  });
  applyMode();
})();
