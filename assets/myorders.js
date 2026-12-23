/* My Orders: QR codes, print receipt, token search, QR scan */
(() => {
  const {t} = OMS;
  const $ = id => document.getElementById(id);
  // QR codes are drawn only when the card scrolls into view (hundreds of orders would otherwise freeze a phone)
  const qrNodes = [...document.querySelectorAll('[data-qr]')];
  if ('IntersectionObserver' in window) {
    const io = new IntersectionObserver(es => es.forEach(en => { if (en.isIntersecting) { io.unobserve(en.target); OMS.qr(en.target, en.target.dataset.qr, 84); } }), {rootMargin: '300px'});
    qrNodes.forEach(n => io.observe(n));
  } else qrNodes.forEach(n => OMS.qr(n, n.dataset.qr, 84));
  document.querySelectorAll('[data-print]').forEach(b =>
    b.addEventListener('click', () => OMS.printReceipt(PAGE.orders[+b.dataset.print])));

  const cards = [...document.querySelectorAll('.order-card')], none = $('myNone'), box = $('mySearch');
  function filter() {
    const q = box.value.trim().toLowerCase();
    let n = 0;
    cards.forEach(c => { const hit = !q || c.dataset.code.indexOf(q) !== -1; c.hidden = !hit; if (hit) n++; });
    none.hidden = !(q && cards.length && n === 0);
  }
  box.addEventListener('input', filter);

  // ---- QR scanner ----
  const modal = $('scanModal'); let scanner = null;
  async function stopScan() { if (scanner) { try { await scanner.stop(); scanner.clear(); } catch (e) {} scanner = null; } }
  async function closeScan() { await stopScan(); modal.hidden = true; }
  async function startScan() {
    modal.hidden = false; $('scanMsg').textContent = '';
    if (!await OMS.libReady('Html5Qrcode')) { $('scanMsg').textContent = t('sales.scan_unavailable'); return; }
    try {
      scanner = new Html5Qrcode('reader');
      let done = false;
      await scanner.start({facingMode: 'environment'}, {fps: 10, qrbox: {width: 230, height: 230}}, async text => {
        if (done) return;
        const code = String(text).trim();
        if (!/^[A-Za-z0-9]{6}$/.test(code)) { $('scanMsg').textContent = t('sales.scan_foreign'); return; }
        done = true;
        await closeScan();
        box.value = code.toUpperCase(); filter();
        const first = cards.find(c => !c.hidden); if (first) first.scrollIntoView({behavior: 'smooth', block: 'start'});
      }, () => {});
      $('scanMsg').textContent = t('sales.scan_hold');
      OMS.camFocus(OMS.readerTrack, document.getElementById('reader'));   // auto focus (+ tap to focus)
    } catch (e) { scanner = null; $('scanMsg').textContent = t('sales.scan_nocam'); }
  }
  $('btnScan').addEventListener('click', startScan);
  modal.querySelector('[data-close]').addEventListener('click', closeScan);
  modal.addEventListener('click', e => { if (e.target === modal) closeScan(); });
})();
