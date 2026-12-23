/* Login page: when the splash (in the iframe #lxSplash) ends, it breaks into tiny pixels that fly all around; then (new) the pixels join into a fine outline
 * of a picture (assets/lg-ol-m.bin on phones, lg-ol-d.bin on wide screens), hold it for a moment; then every pixel flows into the Bhakti logo
 * and, as they go in, the (dark) login page gets brighter. About 3.4 s after the splash. If the outline file is not ready / fails, the old flow (no outline)
 * runs exactly as before. If anything else fails, the splash just fades away. */
(function () {
  var frame = document.getElementById('lxSplash'), card = document.getElementById('lxCard'), logo = document.getElementById('lxLogo'), root = document.getElementById('lxw');
  if (!frame || !card) return;
  var started = false, DIM = 0.96;
  // outline points of the picture (phone file + wide-screen file): loaded while the splash is still playing; a missing one = old flow without outline
  var OLs = {}, OLp = null;
  try {
    var me = document.currentScript || document.querySelector('script[src*="login-fx.js"]'), base = me && me.src ? me.src.replace(/login-fx\.js.*$/, '') : '';
    if (base && window.fetch) OLp = Promise.all(['m', 'd'].map(function (md) {
      return fetch(base + 'lg-ol-' + md + '.bin').then(function (r) { return r.ok ? r.arrayBuffer() : null; }).then(function (b) {
        if (b && b.byteLength > 400) { var h = new Uint16Array(b, 0, 2); OLs[md] = { a: h[0] / h[1], p: new Uint16Array(b, 4, (b.byteLength - 4) >> 1) }; }
      }).catch(function () {});
    }));
  } catch (e) { OLp = null; }
  try { card.inert = true; } catch (e) {}
  card.setAttribute('aria-hidden', 'true');
  var dim = document.createElement('div'); dim.className = 'lx-dim'; dim.style.opacity = DIM; root.appendChild(dim);

  function finish(popLogo) {
    var c = document.getElementById('lxFx'); if (c) c.remove();
    if (dim.parentNode) dim.remove(); if (frame.parentNode) frame.remove();
    try { card.inert = false; } catch (e) {} card.removeAttribute('aria-hidden');
    document.documentElement.classList.remove('lx-anim');
    if (popLogo && logo) { logo.classList.add('lx-pop'); }
    var u = document.getElementById('lgUser'); if (u) { try { u.focus({preventScroll: true}); } catch (e) { u.focus(); } }
  }
  function fallback() {   // no pixel effect possible: the splash fades away, the dim lifts
    frame.style.transition = 'opacity .5s'; frame.style.opacity = 0; dim.style.transition = 'opacity .5s'; dim.style.opacity = 0;
    setTimeout(function () { finish(false); }, 560);
  }
  function start() {
    if (started) return; started = true;
    var go = function () { try { shatter(); } catch (e) { fallback(); } };
    if (OLp && !OLs.m && !OLs.d) { var gone = false, once = function () { if (!gone) { gone = true; go(); } }; OLp.then(once); setTimeout(once, 1500); } else go();
  }
  window.addEventListener('message', function (e) { if (e.origin === location.origin && e.data && e.data.oms === 'splash-done') start(); });
  setTimeout(function () { if (!started) { started = true; fallback(); } }, 7000);   // the splash never reported: do not keep the visitor waiting

  var easeOut = function (u) { return 1 - Math.pow(1 - u, 3); };
  var easeIO = function (u) { return u < .5 ? 4 * u * u * u : 1 - Math.pow(-2 * u + 2, 3) / 2; };

  function shatter() {
    var W = innerWidth, H = innerHeight, dpr = Math.min(window.devicePixelRatio || 1, 2);
    var snap = frame.contentWindow.__snap(W, H), d = snap.getContext('2d').getImageData(0, 0, W, H).data;
    var cell = Math.max(6, Math.min(14, Math.round(Math.sqrt(W * H / 9000)))), cols = Math.ceil(W / cell), rows = Math.ceil(H / cell), N = cols * rows;
    var hx = new Float32Array(N), hy = new Float32Array(N), sx = new Float32Array(N), sy = new Float32Array(N), tx = new Float32Array(N), ty = new Float32Array(N),
        kx = new Float32Array(N), ky = new Float32Array(N), dA = new Float32Array(N), tB0 = new Float32Array(N), dur = new Float32Array(N), col = new Array(N),
        gh = new Uint8Array(N), bx = new Float32Array(N), by = new Float32Array(N), oS = new Float32Array(N), oxx = new Float32Array(N), oyy = new Float32Array(N),
        EX = [new Float32Array(N * 2), new Float32Array(N * 2)], xm = new Uint8Array(N);   // up to 2 extra tiny dots per pixel (finer outline)
    var lr = logo.getBoundingClientRect(), lx = lr.left + lr.width / 2, ly = lr.top + lr.height / 2, R = Math.min(lr.width, lr.height) * 0.36;
    var cx0 = W / 2, cy0 = H / 2, maxLen = Math.hypot(cx0, cy0), fling = 0.34 * Math.max(W, H), T_A = 0.5, i, r, c;
    // outline target: the picture fits the screen (with a small margin); every pixel gets one outline point
    var OL = OLs[W >= 900 ? 'd' : 'm'], hasO = !!(OL && OL.p.length >= 2000), OM = hasO ? OL.p.length >> 1 : 0, OW = 0, OH = 0, OX0 = 0, OY0 = 0,
        OD = 0.56, T_HOLD = 1.64, so = W >= 900 ? Math.max(1.1, Math.min(1.7, cell * 0.2)) : 1.6, CREAM = '#ffe9c9';   // phone: fewer, clearer, slightly bigger dots
    if (hasO) { var bw = W * (W >= 900 ? 0.94 : 0.97), bh = H * (W >= 900 ? 0.94 : 0.96); if (bw / bh > OL.a) { OH = bh; OW = bh * OL.a; } else { OW = bw; OH = bw / OL.a; } OX0 = (W - OW) / 2; OY0 = (H - OH) / 2; }
    function px(x, y) { x = Math.max(0, Math.min(W - 1, x | 0)); y = Math.max(0, Math.min(H - 1, y | 0)); var k = (y * W + x) * 4; return [d[k], d[k + 1], d[k + 2]]; }
    for (r = 0; r < rows; r++) for (c = 0; c < cols; c++) {
      i = r * cols + c; var x = Math.min(W, c * cell + cell / 2), y = Math.min(H, r * cell + cell / 2); hx[i] = x; hy[i] = y;
      var a = px(x, y), b = px(x - cell / 4, y - cell / 4), e = px(x + cell / 4, y + cell / 4);   // a little average: thin lines (the bar, the text) keep their colour
      col[i] = 'rgb(' + Math.round((a[0] * 2 + b[0] + e[0]) / 4) + ',' + Math.round((a[1] * 2 + b[1] + e[1]) / 4) + ',' + Math.round((a[2] * 2 + b[2] + e[2]) / 4) + ')';
      var vx = x - cx0, vy = y - cy0, len = Math.hypot(vx, vy), ang = len < 1 ? Math.random() * 6.283 : Math.atan2(vy, vx);
      ang += (Math.random() - .5) * 0.9;   // every pixel flies a little off the straight line
      var dist = fling * (0.35 + Math.random() * 0.95); sx[i] = x + Math.cos(ang) * dist; sy[i] = y + Math.sin(ang) * dist;
      dA[i] = (len / maxLen) * 0.22 + Math.random() * 0.06;   // the break spreads from the middle outwards
      var ta = Math.random() * 6.283, tr = R * Math.sqrt(Math.random()); tx[i] = lx + Math.cos(ta) * tr; ty[i] = ly + Math.sin(ta) * tr;
      if (hasO) {
        var oi = i < OM ? i : (i * 7919) % OM; if (i >= OM) gh[i] = 1;   // more pixels than outline points: the spare pixels melt into the outline (no crowding) and come out again
        oxx[i] = OX0 + OL.p[oi * 2] / 65535 * OW; oyy[i] = OY0 + OL.p[oi * 2 + 1] / 65535 * OH;
        for (var kk = 0; kk < 2; kk++) { var oj = (kk + 1) * N + i; if (oj < OM) { xm[i] |= 1 << kk; EX[kk][i * 2] = OX0 + OL.p[oj * 2] / 65535 * OW; EX[kk][i * 2 + 1] = OY0 + OL.p[oj * 2 + 1] / 65535 * OH; } }   // extra tiny dots split off the pixel
        bx[i] = oxx[i]; by[i] = oyy[i]; oS[i] = dA[i] + T_A + Math.random() * 0.12;
        tB0[i] = T_HOLD + dA[i] * 0.5 + Math.random() * 0.2;   // all pixels have joined the outline, it holds a moment, then they leave for the logo
      } else { bx[i] = sx[i]; by[i] = sy[i]; tB0[i] = dA[i] + T_A + Math.random() * 0.25; }
      var mx = (bx[i] + tx[i]) / 2, my = (by[i] + ty[i]) / 2, ddx = tx[i] - bx[i], ddy = ty[i] - by[i], sw = (Math.random() < .5 ? -1 : 1) * (0.12 + Math.random() * 0.28);
      kx[i] = mx - ddy * sw; ky[i] = my + ddx * sw;   // curved way into the logo
      dur[i] = 1.1 + Math.random() * 0.4;
    }
    var ends = new Float32Array(N), maxT = 0; for (i = 0; i < N; i++) { ends[i] = tB0[i] + dur[i]; if (ends[i] > maxT) maxT = ends[i]; } ends.sort();
    var cv = document.createElement('canvas'); cv.id = 'lxFx'; cv.className = 'lx-fxc'; cv.width = Math.round(W * dpr); cv.height = Math.round(H * dpr); root.appendChild(cv);
    var ctx = cv.getContext('2d'); ctx.scale(dpr, dpr);
    var t0 = 0, done = 0, hidden = false, lastNow = 0, slowN = 0, slowSum = 0;
    var lvl = (navigator.hardwareConcurrency && navigator.hardwareConcurrency <= 2) || (navigator.deviceMemory && navigator.deviceMemory <= 2) ? 1 : 2;   // how many extra dots per pixel; goes down by itself if the phone is slow
    var ALPHAS = [.25, .5, .75, 1];
    function draw(t) {
      ctx.clearRect(0, 0, W, H);
      var P = hasO && lvl > 0 && window.Path2D ? [new Path2D(), new Path2D(), new Path2D(), new Path2D()] : null;
      for (var i = 0; i < N; i++) {
        var x, y, s, al = 1, da = dA[i], ca = 0;
        if (t < da) { x = hx[i]; y = hy[i]; s = cell + .6; }
        else if (t < da + T_A) { var u = easeOut((t - da) / T_A); x = hx[i] + (sx[i] - hx[i]) * u; y = hy[i] + (sy[i] - hy[i]) * u; s = (cell + .6) * (1 - .4 * u); }
        else if (hasO && t < oS[i]) { var w0 = t - da - T_A; x = sx[i] + Math.sin(w0 * 7 + i) * 1.2; y = sy[i] + Math.cos(w0 * 6 + i) * 1.2; s = cell * .6; }
        else if (hasO && t < oS[i] + OD) { var uo = easeIO((t - oS[i]) / OD); x = sx[i] + (oxx[i] - sx[i]) * uo; y = sy[i] + (oyy[i] - sy[i]) * uo; s = cell * .6 + (so - cell * .6) * uo; ca = uo; if (gh[i]) al = 1 - uo; }
        else if (hasO && t < tB0[i]) { if (gh[i]) continue; x = oxx[i] + Math.sin(t * 5 + i) * 0.35; y = oyy[i] + Math.cos(t * 4 + i) * 0.35; s = so; ca = 1; }
        else if (!hasO && t < tB0[i]) { var w = t - da - T_A; x = sx[i] + Math.sin(w * 7 + i) * 1.2; y = sy[i] + Math.cos(w * 6 + i) * 1.2; s = cell * .6; }
        else {
          var uu = (t - tB0[i]) / dur[i]; if (uu >= 1) continue; var e = easeIO(uu), m = 1 - e;
          x = m * m * bx[i] + 2 * m * e * kx[i] + e * e * tx[i]; y = m * m * by[i] + 2 * m * e * ky[i] + e * e * ty[i];
          s = cell * .6 * (1 - .78 * e); if (uu > .86) al = (1 - uu) / .14;
          if (hasO) { s = (so + (cell * .6 - so) * Math.min(1, uu / 0.2)) * (1 - .78 * e); ca = Math.max(0, 1 - uu / 0.25); if (gh[i]) al = Math.min(al, uu / 0.12); }
        }
        ctx.globalAlpha = al; ctx.fillStyle = col[i]; ctx.fillRect(x - s / 2, y - s / 2, s, s);
        if (ca > 0.02) { ctx.globalAlpha = al * ca; ctx.fillStyle = CREAM; ctx.fillRect(x - s / 2, y - s / 2, s, s); }   // the outline pixels glow cream
        if (P && xm[i] && t >= oS[i] && t < tB0[i] + 0.3) {   // the extra dots: split off the pixel, join the outline, and melt away when the pixels leave
          for (var k = 0; k < lvl; k++) if (xm[i] & (1 << k)) {
            var x2, y2, a2 = 1, ex = EX[k][i * 2], ey = EX[k][i * 2 + 1];
            if (t < oS[i] + OD) { var u2 = easeIO((t - oS[i]) / OD); x2 = sx[i] + (ex - sx[i]) * u2; y2 = sy[i] + (ey - sy[i]) * u2; a2 = u2; }
            else { x2 = ex + Math.sin(t * 5 + i * 3 + k) * 0.35; y2 = ey + Math.cos(t * 4 + i * 3 + k) * 0.35; if (t > tB0[i]) a2 = 1 - (t - tB0[i]) / 0.3; }
            if (a2 > 0.1) P[Math.min(3, (a2 * 4) | 0)].rect(x2 - so / 2, y2 - so / 2, so, so);
          }
        }
      }
      if (P) { ctx.fillStyle = CREAM; for (var b = 0; b < 4; b++) { ctx.globalAlpha = ALPHAS[b]; ctx.fill(P[b]); } }   // one fill per brightness: fast even with tens of thousands of dots
      ctx.globalAlpha = 1;
    }
    function frameFn(now) {
      if (!t0) t0 = now; var t = (now - t0) / 1000;
      while (done < N && ends[done] <= t) done++;
      dim.style.opacity = (DIM * (1 - done / N)).toFixed(3);   // the login page gets brighter as the pixels go in
      if (t >= maxT) { finish(true); return; }
      if (hasO && lvl > 0 && t > 0.9 && t < T_HOLD + 0.3 && lastNow) {   // slow phone: after a few slow frames use fewer extra dots
        slowSum += now - lastNow; slowN++;
        if (slowN >= 8) { if (slowSum / slowN > 36) lvl--; slowN = 0; slowSum = 0; }
      }
      lastNow = now;
      draw(t);
      if (!hidden) { hidden = true; frame.style.visibility = 'hidden'; }   // the pixels look exactly like the splash: swap in the same frame
      requestAnimationFrame(frameFn);
    }
    draw(0); frame.style.visibility = 'hidden'; hidden = true;
    requestAnimationFrame(frameFn);
  }
})();
