/* Online collection: the amount has to be typed twice (two-step check) before Submit becomes active */
(() => {
  const {money} = OMS;
  const a = document.getElementById('oAmt'), b = document.getElementById('oAmt2'), btn = document.getElementById('oBtn'), msg = document.getElementById('oMsg'), form = document.getElementById('onlineForm');
  if (!a || !b) return;
  const ok = v => /^\d{1,9}(\.\d{1,2})?$/.test(v.trim()) && parseFloat(v) > 0;
  const check = () => {
    const first = ok(a.value);
    b.disabled = !first;
    if (!first) { b.value = ''; msg.textContent = ''; msg.className = 'muted small'; btn.disabled = true; return; }
    if (!b.value.trim()) { msg.textContent = ''; msg.className = 'muted small'; btn.disabled = true; return; }
    const same = ok(b.value) && Math.abs(parseFloat(a.value) - parseFloat(b.value)) < 0.001;
    msg.textContent = same ? PAGE.match + ' · ' + money(a.value) : PAGE.mismatch;
    msg.className = same ? 'small ok-text' : 'small err-text';
    btn.disabled = !same;
  };
  a.addEventListener('input', check); b.addEventListener('input', check);
  form.addEventListener('submit', e => {
    const box = document.getElementById('onlineBox');
    if (!confirm(PAGE.dlg.split('{amt}').join(money(a.value)).split('{date}').join(box.dataset.date))) e.preventDefault();
  });
  check();
})();
