/* Refund page: live refund amount, warning when delivered packets would be taken back, QR scan of the order code */
(() => {
  const {t, money} = OMS;
  const $ = id => document.getElementById(id);
  const form = $('rfForm');
  if (form) {
    const ins = [...form.querySelectorAll('input[data-price]')];
    const calc = () => {
      let tot = 0, pk = 0, warn = false;
      ins.forEach(i => {
        let n = Math.max(0, parseInt(i.value, 10) || 0); const q = +i.dataset.qty;
        if (n > q) { n = q; i.value = q; }
        const a = n * parseFloat(i.dataset.price); tot += a; pk += n * (parseFloat(i.dataset.pack) || 0);
        i.closest('tr').querySelector('[data-amt]').textContent = money(a);
        if (n > q - (+i.dataset.del)) warn = true;     // more than the undelivered packets: delivered ones are taken back
      });
      $('rfTotal').textContent = money(tot); if ($('rfPack')) { $('rfPack').textContent = money(pk); $('rfPackRow').hidden = pk <= 0; } $('rfWarn').hidden = !warn;
      return tot;
    };
    ins.forEach(i => i.addEventListener('input', calc));
    let sent = false;
    form.addEventListener('submit', e => {
      const tot = calc();
      if (sent || tot <= 0) { e.preventDefault(); return; }
      if (!confirm(t(window.PAGE?.rq ? 'js.rq_send' : 'js.rf_confirm', {amt: money(tot)}))) { e.preventDefault(); return; }
      sent = true; $('rfBtn').disabled = true;
    });
    calc();
  }
  // ---- scan ----
  const modal = $('scanModal'); let scanner = null;
  async function stopScan() { if (scanner) { try { await scanner.stop(); scanner.clear(); } catch (e) {} scanner = null; } }
  async function closeScan() { await stopScan(); modal.hidden = true; }
  async function startScan() {
    modal.hidden = false; $('scanMsg').textContent = '';
    if (!await OMS.libReady('Html5Qrcode')) { $('scanMsg').textContent = t('sales.scan_unavailable'); return; }
    try {
      scanner = new Html5Qrcode('reader'); let done = false;
      await scanner.start({facingMode: 'environment'}, {fps: 10, qrbox: {width: 230, height: 230}}, async text => {
        if (done) return;
        const code = String(text).trim();
        if (!/^[A-Za-z0-9]{6}$/.test(code)) { $('scanMsg').textContent = t('sales.scan_foreign'); return; }
        done = true; await closeScan();
        location.href = (window.PAGE?.base || '') + '/' + (window.PAGE?.rfUrl || 'user/refund.php') + '?code=' + encodeURIComponent(code);
      }, () => {});
      $('scanMsg').textContent = t('sales.scan_hold');
      OMS.camFocus(OMS.readerTrack, document.getElementById('reader'));   // auto focus (+ tap to focus)
    } catch (e) { scanner = null; $('scanMsg').textContent = t('sales.scan_nocam'); }
  }
  $('btnScan').addEventListener('click', startScan);
  modal.querySelector('[data-close]').addEventListener('click', closeScan);
  modal.addEventListener('click', e => { if (e.target === modal) closeScan(); });
})();

/* the cashier sees Accepted / Rejected without reloading: the list refreshes every 12 seconds */
(() => {
  if (!window.PAGE?.rq) return;
  const pull = async () => {
    if (document.hidden) return;   // a page that is not on the screen asks for nothing
    try { const h = await (await fetch(location.pathname, {credentials: 'same-origin'})).text(); const d = new DOMParser().parseFromString(h, 'text/html').getElementById('rqMine'), c = document.getElementById('rqMine'); if (d && c && d.innerHTML !== c.innerHTML) c.innerHTML = d.innerHTML; } catch (e) {}
  };
  setTimeout(() => setInterval(pull, 12000), Math.random() * 12000);   // random start so every screen asks at its own second
  document.addEventListener('visibilitychange', () => { if (!document.hidden) pull(); });   // back on this page: the new data comes at once
})();
