/* User panel - BARCODE system: scan the item barcodes (camera / scanner / typing), take cash or online, hand the items over (no seller) */
(() => {
  const {t, esc, money, toast, get, post} = OMS;
  const API = PAGE.api, LOW = 5;
  let ITEMS = PAGE.items, byId = {};
  const gv = OMS.giveInit('giveBox'); gv.set(PAGE.gives);   // Book: stock-only items the cashier may give with the order
  const $ = id => document.getElementById(id);
  const el = {input: $('bcInput'), msg: $('bcMsg'), list: $('bcList'), cart: $('bcCart'), qty: $('bcQty'), amt: $('bcAmt'), place: $('bcPlace'), done: $('bcDone'), modal: $('bcScanModal')};
  // the barcode text of a label can differ a little from the saved one: capital / small letters, a space at the end (Code 128 labels often have one), other dash signs
  // (also: digits typed by a scanner while the keyboard is Gujarati / Hindi, and the ]C1 / ]E0 mark some scanners put in front)
  const norm = s => String(s || '').replace(/[\u0966-\u096f\u0ae6-\u0aef]/g, c => (c.charCodeAt(0) & 0xff) - (c < '\u0a00' ? 0x66 : 0xe6)).replace(/^\s*\][A-Za-z]\d/, '').replace(/[\u2010-\u2015\u2212\uFE63\uFF0D]/g, '-').replace(/[\u0000-\u001f\u007f\u200b-\u200d\ufeff]/g, '').replace(/\s+/g, ' ').trim().toLowerCase();
  const loose = s => norm(s).replace(/[^a-z0-9]/g, '');
  // Every code of every item (barcode + ISBN of a Book stall) in three indexes: exact, without spaces / dashes, and as a number. One code can lead to more than one item.
  let ixExact = {}, ixLoose = {}, ixNum = {};
  const put = (ix, k, i) => { if (k) { const l = ix[k] = ix[k] || []; if (!l.includes(i)) l.push(i); } };
  // Number barcodes: the same number can be read / saved with or without leading zeros (EAN-13 / UPC-A), with or without its last check digit, and an ISBN as 10 or 13 digits.
  // A last digit is dropped only when it really IS the check digit, so two different numbers are never taken for the same item.
  const z0 = d => d.replace(/^0+/, '');
  const chk = d => { let n = 0; for (let k = d.length - 1, w = 3; k >= 0; k--, w = 4 - w) n += +d[k] * w; return String((10 - n % 10) % 10); };
  const isGtin = d => [8, 12, 13, 14].includes(d.length) && chk(d.slice(0, -1)) === d.slice(-1);
  const isIsbn10 = c => /^\d{9}[\dx]$/.test(c) && [...c].reduce((n, x, k) => n + (x === 'x' ? 10 : +x) * (10 - k), 0) % 11 === 0;
  const numKeys = raw => {
    const c = loose(raw), out = [];
    if (/^\d{6,}$/.test(c)) { out.push(z0(c)); if (isGtin(c)) out.push(z0(c.slice(0, -1))); }
    if (isIsbn10(c)) out.push('978' + c.slice(0, 9));
    return out;
  };
  const index = () => {
    byId = {}; ixExact = {}; ixLoose = {}; ixNum = {};
    ITEMS.forEach(i => { byId[i.id] = i; [i.barcode, i.isbn].forEach(c => { if (!c) return; put(ixExact, norm(c), i); put(ixLoose, loose(c), i); numKeys(c).forEach(k => put(ixNum, k, i)); }); });
  };
  const canSell = i => !i.stopped && i.stock > (cart[i.id] || 0);
  // the same code on two items: the one that can be sold wins (an empty item must never hide the item that is in stock)
  const pickExact = raw => { const l = ixExact[norm(raw)] || []; return l.find(canSell) || l.find(i => !i.stopped && i.stock > 0) || l[0] || null; };
  const only = l => l && l.length === 1 ? l[0] : null;   // not exactly the saved text: only when it is unambiguous
  const findItem = raw => pickExact(raw) || only(ixLoose[loose(raw)]);
  const findNum = raw => { const s = new Set(); numKeys(raw).forEach(k => (ixNum[k] || []).forEach(i => s.add(i))); return only([...s]); };
  const findAny = raw => findItem(raw) || findNum(raw);
  // several barcodes in one picture: an exact one that can be sold first, then any that can be sold, then the rest
  const findHit = texts => texts.find(x => { const i = pickExact(x); return i && canSell(i); }) || texts.find(x => { const i = findAny(x); return i && canSell(i); }) || texts.find(x => pickExact(x)) || texts.find(x => findAny(x));
  index();
  let lastOrder = null;
  let cart = {}, placing = false, lastJson = JSON.stringify([ITEMS, PAGE.combos || [], PAGE.gives || []]), scanner = null, curTotal = 0;

  // Book stall: combo GROUPS (same rules as the normal order page, assets/user.js and combo_split() in includes/cash.php): any N pieces of a group = one combo at the group discount %;
  // the pieces that do not fill a combo are sold at the item's own discount. The cashier picks the free coupon of each formed combo.
  const BOOK = !!PAGE.book, COUPONS = PAGE.coupons || [], LEFT = PAGE.left || 'low';
  // an item whose combo count is used up (left = 0) is no longer part of the group: it sells at its own item discount
  const prepCombos = cs => (cs || []).map(g => ({...g, items: g.items.filter(x => x.left !== 0 || x.req)})).filter(g => g.items.length);
  let COMBOS = prepCombos(PAGE.combos);
  const r2 = v => Math.round(v * 100) / 100;
  const sp = i => r2(i.price * (1 - Math.min(100, Math.max(0, i.discount_pct || 0)) / 100));
  const gOf = id => COMBOS.find(g => g.items.some(x => x.item_id === +id));
  // which pieces of the group stay INSIDE a combo (same algorithm as combo_split() / combo_alloc() in includes/cash.php). An item can be in SEVERAL groups: the groups are served one after the other
  // (menu order), each takes its pieces from what is still left in the cart. Compulsory items (x.req): a combo is formed only when every one of them is in the cart (each combo takes one of each).
  function splitG(g, rem) {
    const pr = {}, pcs = {}, req = [];
    g.items.forEach(x => { const q = rem[x.item_id] || 0; pcs[x.item_id] = x.left != null ? Math.min(q, x.left) : q; pr[x.item_id] = byId[x.item_id] ? byId[x.item_id].price : 0; if (x.req) req.push(x.item_id); });
    const ids = Object.keys(pcs).map(Number).sort((a, b) => a - b), inn = {}; let k = null;
    const all = ids.reduce((s, id) => s + pcs[id], 0);
    if (req.length) {
      k = Math.floor(all / g.pick); if (req.length > g.pick) k = 0; req.forEach(r => { k = Math.min(k, pcs[r] || 0); });
      if (k < 1) return {inn: {}, k: 0, left: all};
      req.forEach(r => { inn[r] = k; pcs[r] -= k; });
    }
    const pl = []; let n = 0; ids.forEach(id => { for (let c = 0; c < pcs[id]; c++) pl.push({id, p: pr[id], n: n++}); });
    const tot = pl.length, take = k === null ? tot - tot % g.pick : k * g.pick - k * req.length, r = tot - take;
    pl.sort((a, b) => b.p - a.p || a.n - b.n);
    const st = LEFT === 'high' ? 0 : LEFT === 'medium' ? Math.floor((tot - r) / 2) : tot - r;
    pl.forEach((x, c) => { if (c >= st && c < st + r) return; inn[x.id] = (inn[x.id] || 0) + 1; });
    const used = Object.values(inn).reduce((s, v) => s + v, 0);
    return {inn, k: Math.floor(used / g.pick), left: all - used};
  }
  let acache = null;
  const allocAll = () => {
    const key = JSON.stringify(cart) + '|' + COMBOS.length + '|' + LEFT;
    if (acache && acache.key === key) return acache.val;
    const rem = {...cart}, val = {};
    COMBOS.forEach(g => { const sc = splitG(g, rem); Object.keys(sc.inn).forEach(id => { rem[id] -= sc.inn[id]; }); val[g.id] = sc; });
    acache = {key, val}; return val;
  };
  const split = g => allocAll()[g.id] || {inn: {}, k: 0, left: 0};
  const piece = (i, g) => r2(i.price * (1 - g.disc / 100));   // one piece inside the combo g
  // free coupons: small cards above the items, one per coupon; a tap gives one (at most one per formed combo)
  let cc = {};
  try { cc = JSON.parse(sessionStorage.getItem('oms_cc') || '{}'); } catch (e) {}
  const totalK = () => COMBOS.reduce((s, g) => s + (g.items.some(x => cart[x.item_id]) ? split(g).k : 0), 0);
  const ccSum = () => Object.values(cc).reduce((a, b) => a + b, 0);
  const fitCc = () => { const K = totalK(); let sum = 0; Object.keys(cc).forEach(id => { const n = COUPONS.some(p => p.id === +id) ? Math.min(cc[id], Math.max(0, K - sum)) : 0; if (n > 0) { cc[id] = n; sum += n; } else delete cc[id]; }); return K; };
  const ccBuild = () => {   // [{id: group id, coupons: [...]}] : the given coupons are spread over the groups by the combos each formed
    const list = []; Object.keys(cc).forEach(id => { for (let k = 0; k < cc[id]; k++) list.push(+id); });
    const out = []; COMBOS.forEach(g => { const kg = g.items.some(x => cart[x.item_id]) ? split(g).k : 0; const take = list.splice(0, kg); if (take.length) out.push({id: g.id, coupons: take}); });
    return out;
  };
  // items with more than one price: a line of the cart is a key of mp ("12" or "12@60"), see OMS.multiPrice
  const mp = OMS.multiPrice({item: id => byId[id], cart: () => cart, left: LEFT, skey: '', render: () => render()});
  let cpBox = null;
  // desktop: above the items; phone / narrow screen (the summary sits under the items): right above the Order Summary
  function placeBox() { const sm = document.getElementById('summary'); if (window.matchMedia('(max-width:860px)').matches && sm) sm.parentNode.insertBefore(cpBox, sm); else el.list.parentNode.insertBefore(cpBox, el.list); }
  function renderCoupons() {
    if (!BOOK || !COMBOS.length) return;
    if (!cpBox) { cpBox = document.createElement('div'); cpBox.className = 'cp-cards'; placeBox(); try { matchMedia('(max-width:860px)').addEventListener('change', placeBox); } catch (x) {}
      cpBox.addEventListener('click', e => { const b = e.target.closest('[data-cc]'); if (!b || b.disabled) return; const id = b.dataset.cc, d = +b.dataset.d; if (d > 0 && ccSum() >= fitCc()) return; cc[id] = Math.max(0, (cc[id] || 0) + d); if (!cc[id]) delete cc[id]; try { sessionStorage.setItem('oms_cc', JSON.stringify(cc)); } catch (x) {} render(); }); }
    const K = fitCc(), g = ccSum();
    try { sessionStorage.setItem('oms_cc', JSON.stringify(cc)); } catch (x) {}
    if (!COUPONS.length) { cpBox.innerHTML = ''; return; }   // no free coupon set up: nothing to show
    cpBox.innerHTML = `<div class="cp-head">🎟 <b>${esc(t('js.cp_title'))}</b> <span class="badge ${K > g ? 'b-green' : 'b-blue'}">${esc(t('js.cp_given', {g, k: K}))}</span></div><div class="cp-row">`
      + COUPONS.map(p => { const n = cc[p.id] || 0; return `<div class="cp-card ${n ? 'on' : ''}"><button type="button" class="cp-add" data-cc="${p.id}" data-d="1" ${K > g ? '' : 'disabled'}><span class="cp-name">${esc(p.name)}</span>${n ? `<span class="cp-n">${n}</span>` : ''}</button>${n ? `<button type="button" class="cp-sub" data-cc="${p.id}" data-d="-1" aria-label="−">−</button>` : ''}</div>`; }).join('') + `</div>`;
  }

  const say = (m, bad) => { el.msg.textContent = m || ''; el.msg.style.color = bad ? '#b42318' : ''; };
  const noStock = i => i.stock < 1 ? t('js.bc_out', {name: i.name}) : t('js.only_n', {name: i.name, n: i.stock});   // really empty, or everything that is left is in the cart already
  function add(i, delta = 1, quiet = false, key = mp.pick(i.id)) {   // key = the line: the price picked on the card when nothing else is said
    mp.release(); delta = Math.max(delta, -mp.qty(key));
    let n = (cart[i.id] || 0) + delta;
    if (delta > 0 && i.stopped) { if (!quiet) toast(t(i.stopped === 2 ? 'api.no_price' : 'api.item_stopped', {name: i.name}), 'error'); return false; }
    if (delta > 0 && n > i.stock) { if (!quiet) toast(noStock(i), 'error'); return false; }
    n = Math.min(999, n); mp.add(key, n - (cart[i.id] || 0));
    if (n <= 0) delete cart[i.id]; else cart[i.id] = n;
    render(); return true;
  }
  // the quantity can be typed too (200 pieces = no 200 taps). A barcode scanned while the box is open is added as an item, never taken as a quantity
  const qb = OMS.qtyBox([el.cart, $('bcCart2')], {totals: [el.amt, $('bcAmt2')], redraw: () => renderCart(), scan: s => addByCode(s),
    set: (k, d) => { const i = byId[mp.id(k)]; if (!i) return false; const n = mp.qty(k) + d; return add(i, d, false, k) && mp.qty(k) === Math.max(0, n); },
    done: () => { if (window.matchMedia('(pointer:fine)').matches && el.modal.hidden) el.input.focus({preventScroll: true}); }});
  // the round button of a combo: all its books at once
  const cbAll = OMS.comboAll({combos: () => COMBOS, item: id => byId[id], cart: () => cart, done: () => { mp.fit(); el.done.hidden = true; render(); }});
  // a barcode (scanner / camera / typed): the item is added with quantity 1 more. lastRes tells the camera what happened: ok / unknown / stock
  let lastRes = {kind: 'unknown', item: null};
  function addByCode(raw) {
    const code = norm(raw); if (!code) return false;
    const i = findAny(raw);
    if (!i) { lastRes = {kind: 'unknown', item: null}; say(t('js.bc_unknown', {code: String(raw).trim()}), true); if (el.modal.hidden) toast(t('js.bc_unknown', {code: String(raw).trim()}), 'error'); return false; }
    if (add(i, 1, !el.modal.hidden)) { lastRes = {kind: 'ok', item: i}; say('✓ ' + i.name + ' × ' + cart[i.id]); el.done.hidden = true; return true; }
    lastRes = {kind: 'stock', item: i}; return false;
  }

  const stockTag = (s, stopped) => stopped ? `<span class="stock stock-out">${esc(t(stopped === 2 ? 'js.no_price' : 'js.stopped'))}</span>` : s < 1 ? `<span class="stock stock-out">${esc(t('js.stock_out'))}</span>` : s <= LOW ? `<span class="stock stock-low">${esc(t('js.stock_low', {n: s}))}</span>` : `<span class="stock stock-ok">${esc(t('js.stock_ok', {n: s}))}</span>`;
  function cardHtml(it, g) {
    const i = mp.at(mp.pick(it.id)) || it;   // the price picked on the card
    const n = cart[i.id] || 0, out = i.stock < 1 || !!i.stopped;
    const alone = BOOK && i.discount_pct > 0 ? `<s class="muted small">${money(i.price)}</s> ${money(sp(i))} <span class="badge b-green">−${+i.discount_pct}%</span>` : money(i.price);
    const rq = g && (g.items.find(x => x.item_id === i.id) || {}).req ? ` <span class="badge b-amber">✔ ${esc(t('js.combo_req_item'))}</span>` : '';
    const price = !BOOK ? `<span class="item-price">${money(i.price)}</span>`
      : g ? `<span class="item-price">${g.disc > 0 ? `<s class="muted small">${money(i.price)}</s> ${money(piece(i, g))} <span class="badge b-green">🎁 −${+g.disc}%</span>` : money(i.price)}</span><span class="item-alone muted small">${esc(t('js.combo_alone'))}: ${alone}</span>${rq}`
      : `<span class="item-price">${alone}</span>`;
    return mp.card(i, `<button type="button" class="item-card ${n ? 'in-cart' : ''} ${out ? 'is-out' : ''}" data-id="${i.id}" ${out ? 'disabled' : ''}>
        ${n ? `<span class="item-count">${n}</span>` : ''}
        ${i.barcode ? `<span class="item-counter mono">${esc(i.barcode)}</span>` : ''}
        <span class="item-name">${esc(i.name)}</span>${price}${stockTag(i.stock, i.stopped)}</button>`);
  }
  function renderList() {
    if (mp.hold()) return;
    const q = norm(el.input.value);
    const list = q ? ITEMS.filter(i => norm(i.name).includes(q) || norm(i.barcode).includes(q) || norm(i.isbn).includes(q)) : ITEMS;
    if (!BOOK || !COMBOS.length) { el.list.innerHTML = list.map(i => cardHtml(i, null)).join('') || (ITEMS.length ? `<p class="empty">${esc(t('js.bc_none'))}</p>` : ''); return; }
    let h = '';
    const shown = COMBOS.map(g => ({g, its: g.items.map(x => list.find(i => i.id === x.item_id)).filter(i => i && gOf(i.id) === g)})).filter(x => x.its.length || list.length === ITEMS.length);   // an item is shown ONCE (under the first combo it belongs to); every combo still works in the background (summary). The cards stand in the combo's own sequence
    if (shown.length) {   // ALL combo lines on top (side by side on a PC), then the items of the combos
      const on = cbAll.state(), head = g => { const sc = split(g); return `<div class="grp-head">${cbAll.html(g, on)}<b>🎁 ${esc(g.name)}</b> <span class="badge b-green">${esc(t('js.combo_pick', {n: g.pick, d: +g.disc}))}</span>${g.items.some(x => x.req) ? ` <span class="badge b-amber">${esc(t(g.items.every(x => x.req) ? 'js.combo_req_all' : 'js.combo_req_some'))}</span>` : ''}${sc.k ? ` <span class="badge b-blue">${esc(t('js.combo_formed', {n: sc.k}))}</span>` : ''}</div>`; };
      const cards = shown.map(x => x.its.map(i => cardHtml(i, COMBOS.filter(c => c.items.some(y => y.item_id === i.id)).length > 1 ? {...x.g, disc: 0} : x.g)).join('')).join('');
      h += `<div class="grp-row">${shown.map(x => head(x.g)).join('')}</div>` + (cards);
    }
    const rest = list.filter(i => !gOf(i.id));
    if (rest.length) h += `<div class="grp-head" style="grid-column:1/-1"><b>${esc(t('js.combo_other'))}</b></div>${rest.map(i => cardHtml(i, null)).join('')}`;
    el.list.innerHTML = h || (ITEMS.length ? `<p class="empty">${esc(t('js.bc_none'))}</p>` : '');
  }
  function renderCart() {
    if (mp.hold()) return;
    const pos = {}; ITEMS.forEach((i, n) => { pos[i.id] = n; }); const ids = Object.keys(cart).sort((a, b) => (pos[a] ?? 1e9) - (pos[b] ?? 1e9)).flatMap(id => mp.keys(id)); let tq = 0, ta = 0, ls = 0;
    const sel = {};
    if (BOOK) COMBOS.forEach(g => { if (g.items.some(x => cart[x.item_id])) { const sc0 = split(g); if (sc0.k > 0) sel[g.id] = sc0; } });   // only the combos that are really formed are shown; the rest is sold as plain items
    const outRows = [];   // Book: pieces sold outside the combo, shown below the combo block
    const qtyBtns = (id, n, i, shown = n) => `<div class="qty qty-sm"><button data-act="dec" data-id="${id}" aria-label="−">−</button>${qb.html(id, shown, n)}<button data-act="inc" data-id="${id}" aria-label="+" ${(cart[i.id] || 0) >= i.stock ? 'disabled' : ''}>+</button></div>`;
    const dist = {}; if (BOOK) Object.keys(cart).forEach(id => Object.assign(dist, mp.spread(id, COMBOS.filter(g => sel[g.id]).map(g => [g.id, sel[g.id].inn[id] || 0]))));   // the pieces of every line inside every combo
    const seen = {}, inOf = (g, id) => (dist[id] || {})[g.id] || 0, totIn = id => Object.values(dist[id] || {}).reduce((a, b) => a + b, 0);
    const line = (id, g) => {   // id = the key of the line
      const i = mp.at(id), n = mp.qty(id);
      const code = i.barcode ? esc(i.barcode) + ' · ' : '';
      if (g) {   // item of a combo group (it can be in several groups): the part inside THIS combo at the group discount, the rest at the item's own discount
        const inC = inOf(g, id), tin = totIn(id), out = n - tin, pin = piece(i, g), pout = sp(i), first = !seen[id];
        const disc = i.discount_pct > 0 ? ' (−' + (+i.discount_pct) + '%)' : '';
        if (first) {
          seen[id] = 1; tq += n; ls += n * i.price; ta += out * pout;
          // the pieces OUTSIDE every combo (leftover or the item's combo count is used up) are shown as a separate line, with the item's own discount
          if (out > 0) outRows.push(`<div class="cart-line cart-out"><div class="cl-name">${esc(i.name)} <span class="badge b-grey">${esc(t('js.out_combo'))}</span><small>${code}${money(pout)} × ${out}${disc}</small>${inC ? '' : mp.line(id)}</div>${qtyBtns(id, n, i, out)}<div class="cl-total">${money(out * pout)}</div></div>`);
        }
        ta += inC * pin;
        if (!inC) return '';
        return `<div class="cart-line"><div class="cl-name">${esc(i.name)} <span class="badge b-green">🎁 ${esc(t('js.in_combo'))}</span><small>${code}${money(pin)} × ${inC}${out ? ' · ' + n + ' = ' + tin + ' 🎁 + ' + out : ''}</small>${mp.line(id)}</div>
          ${qtyBtns(id, n, i, inC)}<div class="cl-total">${money(inC * pin)}</div></div>`;
      }
      tq += n; ls += n * i.price;
      const up = BOOK ? sp(i) : i.price; ta += n * up;
      return `<div class="cart-line"><div class="cl-name">${esc(i.name)}<small>${code}${money(up)} × ${n}${BOOK && i.discount_pct > 0 ? ' (−' + (+i.discount_pct) + '%)' : ''}</small>${mp.line(id)}</div>
        ${qtyBtns(id, n, i)}<div class="cl-total">${money(up * n)}</div></div>`;
    };
    let h = '';
    if (BOOK) COMBOS.forEach(g => {   // one block per group that has pieces in the cart: its items, how many combos are formed, a free coupon for each
      if (!sel[g.id]) return;
      const sc = sel[g.id];
      h += `<div class="grp-cart"><div class="grp-cart-h">🎁 <b>${esc(g.name)}</b> <span class="badge b-green">${esc(t('js.combo_pick', {n: g.pick, d: +g.disc}))}</span></div>`
        + g.items.flatMap(x => cart[x.item_id] ? mp.keys(x.item_id).filter(k => inOf(g, k)) : []).map(k => line(k, g)).join('')
        + `<div class="grp-note">${sc.k ? esc(t('js.combo_formed', {n: sc.k})) : esc(g.items.some(x => x.req) ? t('js.combo_need_req', {n: g.pick, items: g.items.filter(x => x.req).map(x => x.name).join(', ')}) : t('js.combo_need', {n: g.pick}))}${sc.left && sc.k ? ' · ' + esc(t('js.combo_left', {n: sc.left})) : ''}</div></div>`;
    });
    h += outRows.join('');
    h += ids.filter(id => !(BOOK && totIn(id) > 0)).map(id => line(id)).join('');   // not inside any formed combo = a plain item (its own discount)
    if (BOOK) { fitCc(); const gv = COUPONS.filter(p => cc[p.id]).map(p => `${esc(p.name)} × ${cc[p.id]}`).join(', '); if (gv) h += `<div class="grp-note">🎟 ${gv}</div>`; }
    if (BOOK && !(window.PAGE && window.PAGE.exact)) {   // the whole cart in full rupees, same rule as cart_round() on the server: 120.50 -> 121.00
      const full = Math.floor(r2(ta) + 0.5), d = r2(full - ta); ta = full;
      if (Math.abs(d) > 0.004) h += `<div class="cart-line"><div class="cl-name"><small>${esc(t('js.round_off'))}</small></div><div class="cl-total">${d > 0 ? '+' : '−'}${money(Math.abs(d))}</div></div>`;
    }
    if (BOOK && h && ls - ta > 0.004) h += `<div class="save-note">💚 ${esc(t('rec.you_saved'))}: <b>${money(ls - ta)}</b></div>`;
    const typing = qb.hold();
    el.cart.innerHTML = h || `<p class="empty">${esc(t('sum.empty'))}</p>`;
    curTotal = ta;
    el.qty.textContent = tq; el.amt.textContent = money(ta); el.place.disabled = !ids.length || placing;
    $('bcCart2').innerHTML = el.cart.innerHTML; $('bcQty2').textContent = tq; $('bcAmt2').textContent = money(ta);   // the same list under the camera (phone view)
    qb.back(typing);
    renderCoupons();
  }
  function render() { renderList(); renderCart(); }
  // phone / tablet: the scanned items are a dropdown (closed) so Place order and the totals stay in view; on a wide screen the list is always open

  // clicks: item card = +1, cart buttons
  el.list.addEventListener('click', e => { const a = e.target.closest('[data-cball]'); if (a) { if (!placing) cbAll.toggle(+a.dataset.cball); return; } const b = e.target.closest('[data-id]'); if (b && byId[b.dataset.id]) { add(byId[b.dataset.id]); el.done.hidden = true; } });
  const cartClick = e => { const b = e.target.closest('[data-act]'), i = b && byId[mp.id(b.dataset.id)]; if (i) add(i, b.dataset.act === 'inc' ? 1 : -1, false, b.dataset.id); };
  el.cart.addEventListener('click', cartClick); $('bcCart2').addEventListener('click', cartClick);

  // typing / USB or Bluetooth scanner (it "types" the code and presses Enter)
  let idle = null;
  el.input.addEventListener('input', () => {
    renderList(); clearTimeout(idle);
    const v = el.input.value, exact = findItem(v), it = exact || findNum(v);   // some scanners send no Enter: a complete barcode that stays unchanged for a moment is added
    if (it) { const longer = !exact || ITEMS.some(x => x !== it && ((x.barcode && norm(x.barcode).startsWith(norm(v))) || (x.isbn && norm(x.isbn).startsWith(norm(v))))); idle = setTimeout(() => { if (el.input.value === v && addByCode(v)) { el.input.value = ''; renderList(); } }, longer ? 900 : 250); }
  });
  el.input.addEventListener('keydown', e => {
    if (e.key !== 'Enter') return; e.preventDefault();
    const v = el.input.value;
    if (addByCode(v)) { el.input.value = ''; renderList(); }
    else {   // not a barcode: if the typed text matches exactly one item name, add that
      const m = ITEMS.filter(i => norm(i.name).includes(norm(v)));
      if (norm(v) && m.length === 1) { add(m[0]); say('✓ ' + m[0].name + ' × ' + cart[m[0].id]); el.input.value = ''; renderList(); }
    }
    el.input.value = ''; renderList(); el.input.focus({preventScroll: true});   // always empty again: the next scan must not be added to old text
  });

  // feedback of the camera scan: big message on the picture + beep + vibration
  let actx = null;
  function beep(ok) {
    try { if (navigator.vibrate) navigator.vibrate(ok ? 70 : [120, 60, 120]); } catch (e) {}
    try {
      actx = actx || new (window.AudioContext || window.webkitAudioContext)(); if (actx.state === 'suspended') actx.resume();
      const o = actx.createOscillator(), g = actx.createGain(); o.type = 'sine'; o.frequency.value = ok ? 900 : 220; g.gain.value = 0.15;
      o.connect(g); g.connect(actx.destination); o.start(); o.stop(actx.currentTime + (ok ? 0.12 : 0.35));
    } catch (e) {}
  }
  const flashEl = $('bcFlash'); let flashT = null;
  function flash(text, kind) { flashEl.textContent = text; flashEl.className = 'bc-flash ' + kind; flashEl.hidden = false; clearTimeout(flashT); flashT = setTimeout(() => { flashEl.hidden = true; }, 3500); }
  const COOL_OK = 4000, COOL_BAD = 2000;   // after a scan the camera stays on, but the next scan is taken only after this time
  let coolUntil = 0;

  // camera scan: own decoder (ZXing, runs in the browser; reads Code 128 / Code 39 / EAN / UPC / QR ...); the phone's own BarcodeDetector is used first when it has one
  const FORMATS = ['Code128', 'Code39', 'Code93', 'EAN13', 'EAN8', 'UPCA', 'UPCE', 'ITF', 'Codabar', 'QRCode'];
  const NATIVE = ['code_128', 'code_39', 'code_93', 'ean_13', 'ean_8', 'upc_a', 'upc_e', 'itf', 'codabar', 'qr_code'];
  let stream = null, loop = null, detector = null, zxReady = false, canvas = null;
  const video = $('bcVideo');
  async function prepDecoder() {
    if (detector !== null || zxReady) return;
    if ('BarcodeDetector' in window) {
      try { const sup = await BarcodeDetector.getSupportedFormats(); const f = NATIVE.filter(x => sup.includes(x)); if (f.includes('code_128')) { detector = new BarcodeDetector({formats: f}); return; } } catch (e) {}
    }
    detector = false;
    if (window.ZXingWASM) { ZXingWASM.setZXingModuleOverrides({locateFile: p => PAGE.zx + p}); zxReady = true; }
  }
  async function decodeFrame() {
    if (detector) { const r = await detector.detect(video); return r.map(x => x.rawValue).filter(Boolean); }   // every barcode in the picture (a pack can carry more than one)
    if (!zxReady || !video.videoWidth) return [];
    canvas = canvas || document.createElement('canvas');
    const w = video.videoWidth, h = video.videoHeight; canvas.width = w; canvas.height = h;
    const cx = canvas.getContext('2d', {willReadFrequently: true}); cx.drawImage(video, 0, 0, w, h);
    const r = await ZXingWASM.readBarcodesFromImageData(cx.getImageData(0, 0, w, h), {formats: FORMATS, tryHarder: true, maxNumberOfSymbols: 4});
    return r.map(x => x.text).filter(Boolean);
  }
  async function stopScan() {
    clearTimeout(loop); loop = null;
    if (stream) { stream.getTracks().forEach(tr => tr.stop()); stream = null; }
    video.srcObject = null;
  }
  async function closeScan() { await stopScan(); el.modal.hidden = true; el.input.focus({preventScroll: true}); }
  // Which camera: some phones have several back lenses and the browser can pick one WITHOUT auto focus (blurry picture). The 📷 button next to Close goes through the back cameras;
  // the one the cashier stops at is remembered on this phone and used the next time. (Only shown when the phone has more than one back camera.)
  const CAMKEY = 'oms_bc_cam';
  const savedCam = () => { try { return localStorage.getItem(CAMKEY) || ''; } catch (e) { return ''; } };
  const saveCam = id => { try { if (id) localStorage.setItem(CAMKEY, id); else localStorage.removeItem(CAMKEY); } catch (e) {} };
  async function backCams() {
    try { const all = await navigator.mediaDevices.enumerateDevices(); return all.filter(d => d.kind === 'videoinput' && !/front|user|selfie|face/i.test(d.label || '')); } catch (e) { return []; }
  }
  async function openStream(devId) {
    const size = {width: {ideal: 1280}, height: {ideal: 720}};
    if (devId) { try { return await navigator.mediaDevices.getUserMedia({video: Object.assign({deviceId: {exact: devId}}, size), audio: false}); } catch (e) { saveCam(''); } }   // that camera is gone: forget it, use the normal choice
    return await navigator.mediaDevices.getUserMedia({video: Object.assign({facingMode: {ideal: 'environment'}}, size), audio: false});
  }
  async function startScan(devId) {
    el.modal.hidden = false; const msg = $('bcScanMsg'); msg.textContent = ''; const sw = $('bcCamSwitch'); sw.hidden = true;
    try { actx = actx || new (window.AudioContext || window.webkitAudioContext)(); actx.resume && actx.resume(); } catch (e) {}   // sound needs a tap first: this is the tap
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) { msg.textContent = t('js.bc_scan_nocam'); return; }
    try {
      await prepDecoder();
      if (!detector && !zxReady) { msg.textContent = t('js.bc_scan_unavailable'); return; }
      stream = await openStream(typeof devId === 'string' ? devId : savedCam());
      video.srcObject = stream; await video.play();
      backCams().then(list => {   // (labels are known only now that the camera is allowed)
        if (!stream || list.length < 2) return;
        const cur = stream.getVideoTracks()[0].getSettings().deviceId; const i = Math.max(0, list.findIndex(d => d.deviceId === cur));
        sw.textContent = '📷 ' + (i + 1) + '/' + list.length; sw.hidden = false;
        sw.onclick = async () => { const nx = list[(i + 1) % list.length].deviceId; saveCam(nx); await stopScan(); startScan(nx); };
      });
      let fi = $('bcFocusInfo'); if (!fi) { fi = document.createElement('p'); fi.id = 'bcFocusInfo'; fi.className = 'muted small center'; msg.after(fi); } fi.textContent = '';
      OMS.camFocus(() => stream && stream.getVideoTracks()[0], video, k => { fi.textContent = t('js.focus_' + k); });   // auto focus / lens sweep + tap on the picture to focus
      msg.textContent = t('js.bc_scan_hold');
      let busy = false, badN = 0, badTxt = ''; coolUntil = 0; flashEl.hidden = true;
      const tick = async () => {
        if (!stream) return;
        const left = coolUntil - Date.now();
        if (left > 0) { msg.textContent = t('js.bc_next', {n: Math.ceil(left / 1000)}); }
        else if (!busy) {
          busy = true;
          try {
            const texts = await decodeFrame();
            if (texts.length) {
              const hit = findHit(texts);   // the barcode that belongs to an item wins, whatever else the camera sees
              if (hit && addByCode(hit)) { flash(t('js.bc_added', {name: lastRes.item.name, n: cart[lastRes.item.id]}), 'ok'); beep(true); coolUntil = Date.now() + COOL_OK; badN = 0; badTxt = ''; }
              else if (hit && lastRes.kind === 'stock') { flash(lastRes.item.stopped ? t(lastRes.item.stopped === 2 ? 'api.no_price' : 'api.item_stopped', {name: lastRes.item.name}) : noStock(lastRes.item), 'bad'); beep(false); coolUntil = Date.now() + COOL_BAD; }
              else if (!hit) {   // not an item: a half-read barcode looks different every frame, so "unknown" is shown only when the SAME text is read 3 times in a row
                const tx = String(texts[0]).trim(); badN = tx === badTxt ? badN + 1 : 1; badTxt = tx;
                if (badN >= 3) { flash(t('js.bc_na', {code: tx}), 'bad'); beep(false); coolUntil = Date.now() + COOL_BAD; badN = 0; badTxt = ''; } else msg.textContent = t('js.bc_scan_hold');
              }
            } else { msg.textContent = t('js.bc_scan_hold'); }
          } catch (e) {}
          busy = false;
        }
        loop = setTimeout(tick, 120);
      };
      tick();
    } catch (e) { await stopScan(); $('bcScanMsg').textContent = t('js.bc_scan_nocam'); }
  }
  $('bcCam').addEventListener('click', () => startScan());
  $('bcNext').addEventListener('click', closeScan);   // phone: done scanning -> back to the normal page (summary + place order)
  el.modal.querySelector('[data-close]').addEventListener('click', closeScan);
  el.modal.addEventListener('click', e => { if (e.target === el.modal) closeScan(); });

  // payment taken -> order is created and handed over at once
  el.place.addEventListener('click', async () => {
    if (placing || !qb.flush() || !Object.keys(cart).length) return;
    const pay = document.querySelector('input[name=payment]:checked'); if (!pay) return toast(t('api.pick_payment'), 'error');
    const total = curTotal;
    if (!confirm(t('js.bc_confirm', {amt: money(total), pay: t('pay.' + pay.value)}))) return;
    placing = true; el.place.disabled = true;
    try {
      const r = await post(API + '?action=bc_place', {payment: pay.value, items: mp.send(), combos: BOOK ? ccBuild() : [], give: gv.build()});
      cart = {}; cc = {}; mp.clear(); gv.clear(); lastOrder = r.order; $('bcPrint').disabled = false; el.done.hidden = false; el.done.textContent = '✓ ' + t('js.bc_placed', {amt: money(r.order.total_amount), pay: t('pay.' + r.order.payment), code: r.order.code});
      say(''); await refresh();
    } catch (e) { toast(e.message, 'error'); await refresh(); }
    placing = false; render(); el.input.focus({preventScroll: true});
  });

  $('bcPrint').addEventListener('click', () => { const b = $('bcPrint'); if (lastOrder && !b.disabled) { b.disabled = true; OMS.printReceipt(lastOrder); } });   // one print per order   // barcode order: summary slip + one QR page

  async function refresh() {
    try {
      const r = await get(API + '?action=bc_items'); const j = JSON.stringify([r.items, r.combos || [], r.gives || []]); if (j === lastJson) return;
      lastJson = j; gv.set(r.gives); ITEMS = r.items; COMBOS = prepCombos(r.combos); acache = null; index();
      Object.keys(cart).forEach(id => { const i = byId[id]; if (!i || i.stock < 1 || i.stopped) delete cart[id]; else if (cart[id] > i.stock) cart[id] = i.stock; }); mp.fit();
      render();
    } catch (e) {}
  }
  setTimeout(() => setInterval(() => { if (!document.hidden) refresh(); }, 8000), Math.random() * 8000);   // random start: all cashiers do not ask in the same second (the gap stays 8 s)   // a page that is not on the screen (other tab / screen off) asks for nothing ...
  document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });   // ... and when it is back the new items / stock come at once
  render(); el.input.focus({preventScroll: true});
  // items list dropdown (phone only): on a wide screen the <details> must stay OPEN, otherwise new browsers hide the whole list even though the CSS shows it
  (() => { const d = $('listDd'); if (!d) return; const mq = window.matchMedia('(max-width:700px)'); const sync = () => { if (!mq.matches) d.open = true; }; sync(); (mq.addEventListener ? mq.addEventListener('change', sync) : mq.addListener(sync)); })();
  const setHdr = () => { const h = document.querySelector('.topbar'); if (h) document.documentElement.style.setProperty('--hdr', h.offsetHeight + 'px'); };
  setHdr(); window.addEventListener('resize', setHdr); window.addEventListener('load', setHdr);
})();
