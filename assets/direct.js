/* Direct collection: cash as notes + coin, online as an amount; live totals; the button works only once */
(() => {
  const form = document.getElementById('dcForm'); if (!form) return;
  const {money} = OMS;
  const notes = [...form.querySelectorAll('input[data-note]')];
  const coin = document.getElementById('dcCoin'), online = document.getElementById('dcOnline'); if (!coin || !online) return;
  const num = el => Math.max(0, parseFloat(el.value) || 0);
  const calc = () => {
    let cash = 0;
    notes.forEach(i => { const a = Math.max(0, parseInt(i.value, 10) || 0) * +i.dataset.note; cash += a; form.querySelector(`[data-line="${i.dataset.note}"]`).textContent = money(a); });
    const c = num(coin), o = num(online); cash += c;
    document.getElementById('dcCoinAmt').textContent = money(c);
    document.getElementById('dcOnlineAmt').textContent = money(o);
    document.getElementById('dcCash').textContent = money(cash);
    document.getElementById('dcGrand').textContent = money(cash + o);
    return cash + o;
  };
  [...notes, coin, online].forEach(i => i.addEventListener('input', calc));
  let sent = false;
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
    sent = true; document.getElementById('dcBtn').disabled = true;
  });
  applyMode();
})();
