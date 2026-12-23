/* Phone / browser notifications for Stall Admin (Web Push). Allowed once per device; works when the app is closed. Needs HTTPS. */
(() => {
  const C = window.PUSH; if (!C) return;
  const T = window.I18N_PUSH || {};
  const supported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
  const csrf = () => document.querySelector('meta[name="csrf"]')?.content || '';
  const u8 = s => { const p = '='.repeat((4 - s.length % 4) % 4), b = atob((s + p).replace(/-/g, '+').replace(/_/g, '/')); return Uint8Array.from(b, c => c.charCodeAt(0)); };
  const b64 = buf => btoa(String.fromCharCode(...new Uint8Array(buf))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  async function save(sub) {
    const j = sub.toJSON();
    await fetch(C.api, {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf()}, body: JSON.stringify({endpoint: j.endpoint, p256dh: j.keys.p256dh, auth: j.keys.auth})});
  }
  async function subscribe() {
    const reg = await navigator.serviceWorker.register(C.sw, {scope: C.scope}); await navigator.serviceWorker.ready;
    let sub = await reg.pushManager.getSubscription();
    if (sub && b64(sub.options.applicationServerKey || new Uint8Array()) !== C.key) { await sub.unsubscribe(); sub = null; }   // the server key changed
    if (!sub) sub = await reg.pushManager.subscribe({userVisibleOnly: true, applicationServerKey: u8(C.key)});
    await save(sub);
  }
  function banner(msg, btn, onclick) {
    const d = document.createElement('div'); d.className = 'push-bar';
    d.innerHTML = '<span></span><button type="button" class="btn btn-primary btn-sm"></button><button type="button" class="btn btn-ghost btn-sm" aria-label="x">✕</button>';
    d.children[0].textContent = msg; d.children[1].textContent = btn;
    d.children[1].onclick = async () => { try { await onclick(); d.remove(); } catch (e) { d.children[0].textContent = T.fail || 'Could not turn on notifications'; } };
    d.children[2].onclick = () => { try { sessionStorage.setItem('pushHide', '1'); } catch (e) {} d.remove(); };
    document.querySelector('main')?.prepend(d);
  }
  (async () => {
    if (!supported) { if (/iPhone|iPad/.test(navigator.userAgent) && !navigator.standalone) { try { if (sessionStorage.getItem('pushHide')) return; } catch (e) {} banner(T.ios || 'iPhone: Share → Add to Home Screen, then open from there', 'OK', async () => {}); } return; }
    try {
      if (Notification.permission === 'granted') {
        // this device is already allowed in the browser; if the server still has it registered for THIS user nothing to do,
        // otherwise (after the nightly reset, or another user logged in here) one tap on "Turn on" registers it for this user
        try {
          const reg0 = await navigator.serviceWorker.getRegistration(C.scope); const sub0 = reg0 && await reg0.pushManager.getSubscription();
          if (sub0) { const r = await fetch(C.api, {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf()}, body: JSON.stringify({action: 'has', endpoint: sub0.endpoint})}); const j = await r.json(); if (j.has) return; }
        } catch (e) {}
        try { if (sessionStorage.getItem('pushHide')) return; } catch (e) {}
        banner(T.ask || 'Get refund request notifications on this device', T.on || 'Turn on', async () => { await subscribe(); });
        return;
      }
      if (Notification.permission === 'denied') return;
      try { if (sessionStorage.getItem('pushHide')) return; } catch (e) {}
      banner(T.ask || 'Get refund request notifications on this device', T.on || 'Turn on', async () => { const p = await Notification.requestPermission(); if (p !== 'granted') throw new Error('no'); await subscribe(); });
    } catch (e) {}
  })();
  // badge on the menu: pending requests (refreshes while the app is open)
  const link = document.querySelector('a[data-rfreq]');
  if (link && C.poll) setTimeout(() => setInterval(async () => { if (document.hidden) return; try { const j = await (await fetch(C.poll, {credentials: 'same-origin'})).json(); link.textContent = link.textContent.replace(/\s*\(\d+\)$/, '') + (j.n > 0 ? ' (' + j.n + ')' : ''); } catch (e) {} }, 20000), Math.random() * 20000);
})();
