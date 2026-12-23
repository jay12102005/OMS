/* Cash entry: live amount per note, the coin amount and the grand total */
(() => {
  const {money} = OMS;
  const inputs = [...document.querySelectorAll('input[data-note]')];
  const coin = document.getElementById('coinIn');
  const calc = () => {
    let total = 0;
    inputs.forEach(i => {
      const note = +i.dataset.note, n = Math.max(0, parseInt(i.value, 10) || 0), amt = n * note;
      total += amt;
      document.querySelector(`[data-line="${note}"]`).textContent = money(amt);
    });
    const c = coin ? Math.max(0, parseFloat(coin.value) || 0) : 0;
    total += c;
    if (coin) document.getElementById('coinLine').textContent = money(c);
    document.getElementById('grandTotal').textContent = money(total);
  };
  inputs.forEach(i => i.addEventListener('input', calc));
  if (coin) coin.addEventListener('input', calc);
  calc();
})();
