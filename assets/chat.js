/* LIVE CHAT: sticky LiveChat tab + WhatsApp style panel for the stall users, the stall-wise chat page of the Super Admin / Technical person,
   and the Emergency siren of the Technical person (looping Web Audio siren + red screen + Stop button; the push notification covers a closed browser). */
(function () {
  const C = window.CHAT; if (!C) return;
  const T = C.t || {};
  const csrf = () => document.querySelector('meta[name="csrf"]')?.content || '';
  const el = (tag, cls, txt) => { const n = document.createElement(tag); if (cls) n.className = cls; if (txt != null) n.textContent = txt; return n; };
  async function api(params, post) {
    try {
      const r = post ? await fetch(C.api, {method: 'POST', credentials: 'same-origin', headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrf()}, body: JSON.stringify(post)})
                     : await fetch(C.api + '?' + new URLSearchParams(params).toString(), {credentials: 'same-origin'});
      const j = await r.json().catch(() => ({ok: false}));
      if (r.status === 401) { location.href = C.login; return {ok: false}; }
      return j;
    } catch (e) { return {ok: false, net: true}; }
  }

  /* ---------- siren (Technical person only) ---------- */
  let ctx = null, osc = null, sirenTimer = null, vibTimer = null, sirenOn = false, overlay = null;
  const unlock = () => { try { ctx = ctx || new (window.AudioContext || window.webkitAudioContext)(); if (ctx.state === 'suspended') ctx.resume(); } catch (e) {} };
  if (C.tech) ['click', 'touchstart', 'keydown'].forEach(ev => document.addEventListener(ev, unlock, {passive: true}));
  function startSiren() {
    if (sirenOn) return; sirenOn = true;
    try {
      unlock(); osc = ctx.createOscillator(); const g = ctx.createGain(); osc.type = 'sawtooth'; g.gain.value = 0.6; osc.connect(g); g.connect(ctx.destination); osc.frequency.value = 700; osc.start();
      let up = true; sirenTimer = setInterval(() => { try { osc.frequency.linearRampToValueAtTime(up ? 1300 : 700, ctx.currentTime + 0.55); up = !up; if (ctx.state === 'suspended') ctx.resume(); } catch (e) {} }, 600);
    } catch (e) {}
    try { navigator.vibrate && (vibTimer = setInterval(() => navigator.vibrate([500, 200, 500]), 1500)); } catch (e) {}
  }
  function stopSiren() {
    sirenOn = false; clearInterval(sirenTimer); clearInterval(vibTimer);
    try { osc && osc.stop(); osc && osc.disconnect(); } catch (e) {} osc = null;
    try { navigator.vibrate && navigator.vibrate(0); } catch (e) {}
    if (overlay) { overlay.remove(); overlay = null; }
  }
  function showAlarms(list) {
    if (!C.tech) return;
    if (!list || !list.length) { if (sirenOn) stopSiren(); return; }
    if (!overlay) {
      overlay = el('div', 'tc-alarm'); overlay.setAttribute('role', 'alertdialog');
      overlay.append(el('div', 'tc-alarm-ico', '🚨'), el('h2', '', T.alarm_title), el('div', 'tc-alarm-list'));
      const b = el('button', 'tc-alarm-stop', '⏹ ' + T.stop); b.type = 'button';
      b.addEventListener('click', async () => { b.disabled = true; await api(null, {action: 'ack'}); stopSiren(); });
      overlay.append(b, el('p', 'tc-alarm-hint', T.tap_hint));
      overlay.addEventListener('click', unlock);
      document.body.append(overlay);
    }
    const box = overlay.querySelector('.tc-alarm-list'); box.textContent = '';
    list.forEach(a => box.append(el('div', 'tc-alarm-row', a.stall + ' — ' + a.user + ' (' + a.role_t + ')')));
    startSiren();
  }

  /* ---------- chat pane (header + bubbles + input) ---------- */
  const ini = s => ((s || '').replace(/^[^\p{L}\p{N}]+/u, '')[0] || '?').toUpperCase();
  function Pane(host, o) {
    const head = el('div', 'tc-head'); const av = el('span', 'tc-av', ini(o.title || T.title)); const ht = el('div', 'tc-ht'); const title = el('div', 'tc-title', o.title || T.title); const sub = el('div', 'tc-sub', o.sub || ''); ht.append(title, sub); head.append(av, ht);
    const hb = el('div', 'tc-head-btns');
    let emBtn = null;
    if (o.canAlarm) { const em = emBtn = el('button', 'tc-emg', '🚨 ' + T.emergency); em.type = 'button'; em.addEventListener('click', async () => { if (!confirm(T.emg_confirm)) return; em.disabled = true; const j = await api(null, {action: 'alarm', stall: st.stall}); em.disabled = false; if (!j.ok) { alert(j.error || T.err); return; } if (j.techs < 0) alert(T.no_tech); else alert(T.sent.replace('{n}', j.techs)); apply(j); }); hb.append(em); }
    if (o.onClose) { const x = el('button', 'tc-x', o.back ? '‹' : '✕'); x.type = 'button'; x.setAttribute('aria-label', T.close); x.addEventListener('click', o.onClose); hb.append(x); }
    head.append(hb);
    const msgs = el('div', 'tc-msgs'); msgs.setAttribute('aria-live', 'polite');
    const form = el('form', 'tc-form'); const inp = el('input'); inp.type = 'text'; inp.maxLength = 1000; inp.placeholder = T.placeholder; inp.autocomplete = 'off';
    const send = el('button', 'tc-send', '➤'); /* round send button */ send.type = 'submit'; send.setAttribute('aria-label', T.send); form.append(inp, send);
    host.append(head, msgs, form);
    const st = {stall: o.stall || 0, dm: 0, last: 0, day: ''};
    function bubble(m) {
      const d = m.time.slice(0, 10);
      if (d !== st.day) { st.day = d; msgs.append(el('div', 'tc-day', d)); }
      if (m.kind === 'alarm') { const a = el('div', 'tc-sys'); a.textContent = '🚨 ' + m.user + ' (' + m.role_t + ') — ' + m.body + '  ' + m.time.slice(11, 16); msgs.append(a); return; }
      const b = el('div', 'tc-b ' + (m.mine ? 'me' : 'other'));
      if (!m.mine) { const w = el('div', 'tc-who'); w.append(el('b', '', m.user), el('span', 'tc-tag r-' + m.role, m.role_t)); b.append(w); }
      b.append(el('div', 'tc-txt', m.body), el('div', 'tc-time', m.time.slice(11, 16)));
      msgs.append(b);
    }
    function apply(j) {
      if (!j || !j.ok) return j;
      if (j.messages && j.messages.length) {
        const stick = msgs.scrollHeight - msgs.scrollTop - msgs.clientHeight < 80 || st.last === 0;
        j.messages.forEach(m => { if (m.id > st.last) { bubble(m); st.last = m.id; } });
        if (stick) msgs.scrollTop = msgs.scrollHeight;
      }
      o.onData && o.onData(j);
      return j;
    }
    form.addEventListener('submit', async e => { e.preventDefault(); const v = inp.value.trim(); if (!v || !(st.stall || st.dm)) return; inp.value = ''; apply(await api(null, {action: 'send', stall: st.stall, dm: st.dm, body: v, after: st.last, open: 1})); inp.focus(); });
    return {
      el: host, st, apply, title: s => { title.textContent = s; av.textContent = ini(s); }, sub: s => { sub.textContent = s; },
      reset(stall, dm) { st.stall = stall; st.dm = dm || 0; st.last = 0; st.day = ''; msgs.textContent = ''; if (emBtn) emBtn.style.display = st.dm ? 'none' : ''; if (st.dm) msgs.append(el('div', 'tc-day', '🔒 ' + (o.dmNote ? o.dmNote(st.dm) : T.dm_note))); },
      params(open) { return {action: 'poll', stall: open ? st.stall : -1, dm: open ? st.dm : 0, after: open ? st.last : 0, open: open ? 1 : 0}; },
      focus() { inp.focus(); },
    };
  }

  /* ---------- the poller (one for the page) ---------- */
  let timer = null, getParams = null, onResult = null;
  function schedule(fast) {
    clearTimeout(timer);
    const ms = document.hidden ? (C.tech ? 10000 : 30000) : (fast ? 3000 : (C.tech ? 8000 : 25000));
    timer = setTimeout(tick, Math.round(ms * (0.8 + Math.random() * 0.4)));   // +-20% so devices do not ask in the same second
  }
  async function tick() { const gp = getParams(); if (!gp) return; const j = await api(gp); if (j.ok) { onResult(j); showAlarms(j.alarms); } const g2 = getParams(); if (g2) schedule(g2.open === 1); }   // getParams() = null: nothing to check (the LiveChat panel of a stall user is closed)
  function run(gp, or) { getParams = gp; onResult = or; tick(); document.addEventListener('visibilitychange', () => { if (!document.hidden) { clearTimeout(timer); tick(); } }); }

  /* ---------- A) the sticky LiveChat tab of a stall user ---------- */
  if (C.mode === 'widget') {
    const tab = el('button', 'tc-tab'); tab.type = 'button'; tab.setAttribute('aria-label', T.title); tab.append(el('span', 'tc-tab-t', T.tab), el('span', 'tc-badge'));
    const panel = el('div', 'tc-panel'); panel.hidden = true;
    document.body.append(tab, panel);
    let open = false;
    let mode = 0;   // 0 = stall group, 1 = private chat with the Super Admin (stall admin only)
    const sw = C.dm ? el('div', 'tc-sw') : null; let bG = null, bS = null;
    if (sw) { bG = el('button', 'tc-swb on', '👥 ' + T.grp); bS = el('button', 'tc-swb', '🔒 ' + T.sup); bG.type = bS.type = 'button'; sw.append(bG, bS); }
    const pane = Pane(panel, {stall: C.stall, title: C.stallName, sub: T.online, canAlarm: C.alarm !== false, dmNote: () => T.dm_note, onClose: () => setOpen(false), onData: j => {
      if (sw) { const g = mode ? (j.total || 0) : 0, d = mode ? 0 : (j.dm_total || 0); bG.textContent = '👥 ' + T.grp + (g ? ' (' + g + ')' : ''); bS.textContent = '🔒 ' + T.sup + (d ? ' (' + d + ')' : ''); }
      const n = open ? (sw ? (mode ? (j.total || 0) : (j.dm_total || 0)) : 0) : ((j.total || 0) + (j.dm_total || 0)); const b = tab.querySelector('.tc-badge'); b.textContent = n > 99 ? '99+' : n; b.style.display = n ? '' : 'none'; } });
    if (sw) { panel.insertBefore(sw, panel.querySelector('.tc-msgs')); const go = m => { mode = m; bG.classList.toggle('on', !m); bS.classList.toggle('on', !!m); pane.reset(C.stall, m ? C.dm : 0); pane.title(m ? T.sup : C.stallName); clearTimeout(timer); tick(); }; bG.addEventListener('click', () => go(0)); bS.addEventListener('click', () => go(1)); }
    // phone: the panel fits exactly the visible area (below the browser bar, above the keyboard); the page behind does not scroll
    const vv = window.visualViewport;
    function fitPanel() { if (!open) return; if (window.innerWidth > 760) { panel.style.top = panel.style.height = panel.style.maxHeight = ''; return; } const h = vv ? vv.height : window.innerHeight; panel.style.top = (vv ? vv.offsetTop : 0) + 'px'; panel.style.bottom = 'auto'; panel.style.height = h + 'px'; panel.style.maxHeight = h + 'px'; }
    if (vv) { vv.addEventListener('resize', fitPanel); vv.addEventListener('scroll', fitPanel); } window.addEventListener('resize', fitPanel);
    function setOpen(v) { open = v; panel.hidden = !v; tab.classList.toggle('on', v); document.documentElement.classList.toggle('tc-lock', v && window.innerWidth <= 760); if (v) { fitPanel(); window.scrollTo(0, 0); mode = 0; if (sw) { bG.classList.add('on'); bS.classList.remove('on'); pane.title(C.stallName); } pane.reset(C.stall); pane.focus(); clearTimeout(timer); tick(); } else clearTimeout(timer); }
    tab.addEventListener('click', () => setOpen(!open));
    run(() => open ? pane.params(true) : null, j => pane.apply(j));   // a stall user's page checks for messages ONLY while the chat panel is open
    tab.querySelector('.tc-badge').style.display = 'none';
  }

  /* ---------- B) the chat page of the Super Admin / Technical person: stall list on the left, the chat on the right ---------- */
  if (C.mode === 'page') {
    const root = document.getElementById('chatPage'); if (!root) return;
    document.documentElement.classList.add('tc-noscroll');   // the page itself does not scroll, only the chat inside the card
    const fit = () => { const top = root.getBoundingClientRect().top + window.scrollY; const h = Math.max(300, (window.innerHeight || document.documentElement.clientHeight) - top - 10) + 'px'; if (root.style.height !== h) root.style.height = h; if (window.scrollY) window.scrollTo(0, 0); };
    fit(); window.addEventListener('resize', fit); window.addEventListener('orientationchange', fit); window.addEventListener('load', fit); setTimeout(fit, 300); setTimeout(fit, 1200);
    // anything above the card that appears later (notification banner, flash message, wrapped header) pushes it down: refit whenever the page layout above changes
    let fq = 0; const refit = () => { cancelAnimationFrame(fq); fq = requestAnimationFrame(fit); };
    if (window.MutationObserver) new MutationObserver(refit).observe(document.body, {childList: true, subtree: true, attributes: true, attributeFilter: ['hidden', 'class', 'style']});
    if (window.ResizeObserver) { const ro = new ResizeObserver(refit); ro.observe(document.body); const hd = document.querySelector('header, .hdr, .topbar'); if (hd) ro.observe(hd); if (root.parentElement) Array.from(root.parentElement.children).forEach(c => { if (c !== root) ro.observe(c); }); }
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(fit);
    const left = el('div', 'tc-left'); const sw = el('div', 'tc-search'); const si = el('input'); si.type = 'search'; si.placeholder = T.search; sw.append(si);
    left.append(el('div', 'tc-left-h', T.title), sw); const list = el('div', 'tc-list'); left.append(list);
    const right = el('div', 'tc-right'); root.append(left, right);
    const rows = {}, arows = {}; let cur = 0, curDm = 0; const lastOf = {}, alastOf = {};
    const hm = t => { if (!t) return ''; const d = new Date().toISOString().slice(0, 10); return t.slice(0, 10) === d ? t.slice(11, 16) : t.slice(5, 10); };
    C.stalls.forEach(s => {
      const r = el('button', 'tc-row'); r.type = 'button'; const a = el('span', 'tc-av sec-' + s.sec, ini(s.name)); const mid = el('span', 'tc-row-m');
      const n = el('span', 'tc-row-n', (s.sec === 'book' ? '📚 ' : '🍽 ') + s.name); const pv = el('span', 'tc-row-p', T.no_msgs); mid.append(n, pv);
      const side = el('span', 'tc-row-s'); const tm = el('span', 'tc-row-t'); const u = el('span', 'tc-badge'); u.style.display = 'none'; side.append(tm, u);
      r.append(a, mid, side); r.addEventListener('click', () => pick(s.id)); list.append(r); rows[s.id] = {r, u, pv, tm, name: s.name, sec: s.sec};
    });
    // the private chats with the stall admins (Super Admin only): listed below the stall groups
    if ((C.admins || []).length) {
      list.append(el('div', 'tc-left-h tc-dm-h', '🔒 ' + T.dm_h));
      C.admins.forEach(a => {
        const r = el('button', 'tc-row'); r.type = 'button'; const av = el('span', 'tc-av sec-' + a.sec, ini(a.name)); const mid = el('span', 'tc-row-m');
        const n = el('span', 'tc-row-n', '🔒 ' + a.name); const pv = el('span', 'tc-row-p', a.stall_name); mid.append(n, pv);
        const side = el('span', 'tc-row-s'); const tm = el('span', 'tc-row-t'); const u = el('span', 'tc-badge'); u.style.display = 'none'; side.append(tm, u);
        r.append(av, mid, side); r.addEventListener('click', () => pickDm(a.id)); list.append(r); arows[a.id] = {r, u, pv, tm, name: a.name, stall_name: a.stall_name, sec: a.sec};
      });
    }
    const pane = Pane(right, {title: T.pick, sub: '', canAlarm: false, back: true, dmNote: id => (T.dm_note || '') + ' ' + ((arows[id] || {}).name || ''), onClose: () => root.classList.remove('show-chat'), onData: j => {
      Object.keys(arows).forEach(id => { const n = (+id === curDm) ? 0 : ((j.dm_unread && j.dm_unread[id]) || 0); arows[id].u.textContent = n; arows[id].u.style.display = n ? '' : 'none'; });
      if (j.dm_last) Object.keys(j.dm_last).forEach(id => { const a = arows[id]; if (!a) return; const l = j.dm_last[id]; alastOf[id] = l.time; a.pv.textContent = l.user + ': ' + l.body; a.tm.textContent = hm(l.time); });
      Object.keys(rows).forEach(id => { const n = (+id === cur && !curDm) ? 0 : ((j.unread && j.unread[id]) || 0); rows[id].u.textContent = n; rows[id].u.style.display = n ? '' : 'none'; });
      if (j.last) { Object.keys(j.last).forEach(id => { if (!rows[id]) return; const l = j.last[id]; lastOf[id] = l.time; rows[id].pv.textContent = (l.kind === 'alarm' ? '🚨 ' : '') + l.user + ': ' + l.body; rows[id].tm.textContent = hm(l.time); });
        Object.keys(rows).sort((a, b) => (lastOf[b] || '').localeCompare(lastOf[a] || '') || rows[a].name.localeCompare(rows[b].name)).forEach(id => list.append(rows[id].r)); } } });
    function mark() { Object.keys(rows).forEach(k => rows[k].r.classList.toggle('on', !curDm && +k === cur)); Object.keys(arows).forEach(k => arows[k].r.classList.toggle('on', +k === curDm)); }
    function pickDm(id) { cur = 0; curDm = id; mark(); pane.reset(0, id); pane.title('🔒 ' + arows[id].name); pane.sub(arows[id].stall_name); root.classList.add('show-chat'); clearTimeout(timer); tick(); pane.focus(); }
    function pick(id) { cur = id; curDm = 0; mark(); pane.reset(id); pane.title(rows[id].name); pane.sub(T.online); root.classList.add('show-chat'); clearTimeout(timer); tick(); pane.focus(); }
    si.addEventListener('input', () => { const q = si.value.trim().toLowerCase(); Object.keys(rows).forEach(id => { const r = rows[id]; r.r.style.display = !q || r.name.toLowerCase().includes(q) || r.pv.textContent.toLowerCase().includes(q) ? '' : 'none'; }); });
    if (!C.stalls.length) right.querySelector('.tc-msgs').append(el('div', 'tc-day', T.no_stalls));
    run(() => { const p = (cur || curDm) ? pane.params(true) : {action: 'poll', stall: -1, after: 0, open: 0}; p.list = 1; return p; }, j => pane.apply(j));
    const qs = new URLSearchParams(location.search); const first = +(qs.get('stall') || 0), firstDm = +(qs.get('dm') || 0); if (firstDm && arows[firstDm]) pickDm(firstDm); else if (first && rows[first]) pick(first);
  }

  /* ---------- C) any other page of a Technical person: only the alarm watcher ---------- */
  if (C.mode === 'watch') run(() => ({action: 'poll', stall: -1, after: 0, open: 0}), () => {});
})();
