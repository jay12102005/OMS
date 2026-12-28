/* User panel: items (live stock), cart, summary, order ID + QR, place order, print receipt */
(() => {
  const {t, esc, money, weight, wtSep, toast, get, postSafe, newRid, qr, printReceipt} = OMS;
  const API = PAGE.api, LOW = PAGE.low || 5, QS = PAGE.qs || '', SK = PAGE.skey || '';   // QS / SK: only the Self order page (its date, its own cart)
  let ITEMS = PAGE.items, byId = {};
  const gv = OMS.giveInit('giveBox'); gv.set(PAGE.gives);   // Book: stock-only items the cashier may give with the order
  const index = () => { byId = {}; ITEMS.forEach(i => byId[i.id] = i); };
  index();

  let cart = {};
  try { cart = JSON.parse(sessionStorage.getItem('oms_cart' + SK) || '{}'); } catch (e) {}

  // Book stall: combo GROUPS. Any N pieces of a group (one item N times or different items) = one combo at the group discount %; the pieces that do not fill a combo
  // are sold at the item's own discount. The cashier only picks the free coupon of each formed combo (group id -> [coupon id or 0, ...]).
  const BOOK = !!PAGE.book, COUPONS = PAGE.coupons || [], LEFT = PAGE.left || 'low';
  // an item whose combo count is used up (left = 0) is no longer part of the group: it sells at its own item discount
  const prepCombos = cs => (cs || []).map(g => ({...g, items: g.items.filter(x => x.left !== 0 || x.req)})).filter(g => g.items.length);
  let COMBOS = prepCombos(PAGE.combos);
  const r2 = v => Math.round(v * 100) / 100;
  const sp = i => r2(i.price * (1 - Math.min(100, Math.max(0, i.discount_pct || 0)) / 100));   // price of one piece after the item discount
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
  try { cc = JSON.parse(sessionStorage.getItem('oms_cc' + SK) || '{}'); } catch (e) {}
  const totalK = () => COMBOS.reduce((s, g) => s + (g.items.some(x => cart[x.item_id]) ? split(g).k : 0), 0);
  const ccSum = () => Object.values(cc).reduce((a, b) => a + b, 0);
  const fitCc = () => { const K = totalK(); let sum = 0; Object.keys(cc).forEach(id => { const n = COUPONS.some(p => p.id === +id) ? Math.min(cc[id], Math.max(0, K - sum)) : 0; if (n > 0) { cc[id] = n; sum += n; } else delete cc[id]; }); return K; };
  const ccBuild = () => {   // [{id: group id, coupons: [...]}] : the given coupons are spread over the groups by the combos each formed
    const list = []; Object.keys(cc).forEach(id => { for (let k = 0; k < cc[id]; k++) list.push(+id); });
    const out = []; COMBOS.forEach(g => { const kg = g.items.some(x => cart[x.item_id]) ? split(g).k : 0; const take = list.splice(0, kg); if (take.length) out.push({id: g.id, coupons: take}); });
    return out;
  };
  let cpBox = null;
  // desktop: above the items; phone / narrow screen (the summary sits under the items): right above the Order Summary
  function placeBox() { const sm = document.getElementById('summary'); if (window.matchMedia('(max-width:860px)').matches && sm) sm.parentNode.insertBefore(cpBox, sm); else el.list.parentNode.insertBefore(cpBox, el.list); }
  function renderCoupons() {
    if (!BOOK || !COMBOS.length) return;
    if (!cpBox) { cpBox = document.createElement('div'); cpBox.className = 'cp-cards'; placeBox(); try { matchMedia('(max-width:860px)').addEventListener('change', placeBox); } catch (x) {}
      cpBox.addEventListener('click', e => { const b = e.target.closest('[data-cc]'); if (!b || b.disabled) return; const id = b.dataset.cc, d = +b.dataset.d; if (d > 0 && ccSum() >= fitCc()) return; cc[id] = Math.max(0, (cc[id] || 0) + d); if (!cc[id]) delete cc[id]; try { sessionStorage.setItem('oms_cc' + SK, JSON.stringify(cc)); } catch (x) {} render(); }); }
    const K = fitCc(), g = ccSum();
    try { sessionStorage.setItem('oms_cc' + SK, JSON.stringify(cc)); } catch (x) {}
    if (!COUPONS.length) { cpBox.innerHTML = ''; return; }   // no free coupon set up: nothing to show
    cpBox.innerHTML = `<div class="cp-head">🎟 <b>${esc(t('js.cp_title'))}</b> <span class="badge ${K > g ? 'b-green' : 'b-blue'}">${esc(t('js.cp_given', {g, k: K}))}</span></div><div class="cp-row">`
      + COUPONS.map(p => { const n = cc[p.id] || 0; return `<div class="cp-card ${n ? 'on' : ''}"><button type="button" class="cp-add" data-cc="${p.id}" data-d="1" ${K > g ? '' : 'disabled'}><span class="cp-name">${esc(p.name)}</span>${n ? `<span class="cp-n">${n}</span>` : ''}</button>${n ? `<button type="button" class="cp-sub" data-cc="${p.id}" data-d="-1" aria-label="−">−</button>` : ''}</div>`; }).join('') + `</div>`;
  }

  // items with more than one price: a line of the cart is a key of mp ("12" or "12@60"), see OMS.multiPrice
  const mp = OMS.multiPrice({item: id => byId[id], cart: () => cart, left: LEFT, skey: SK || '_', render: () => render()});
  let pack = {};   // item id -> true when the user ticked packaging
  try { pack = JSON.parse(sessionStorage.getItem('oms_pack' + SK) || '{}'); } catch (e) {}
  let lastOrder = null, placing = false, lastStockJson = JSON.stringify([ITEMS, COMBOS, PAGE.gives || []]);
  const $ = id => document.getElementById(id);
  // the sticky summary starts right below the header (header height goes into a CSS variable)
  const setHdr = () => { const h = document.querySelector('.topbar'); if (h) document.documentElement.style.setProperty('--hdr', h.offsetHeight + 'px'); };
  setHdr(); window.addEventListener('resize', setHdr);
  const el = {list: $('itemList'), lines: $('cartLines'), qty: $('tQty'), wt: $('tWeight'), amt: $('tAmount'),
              code: $('orderCode'), qr: $('qrBox'), place: $('btnPlace'), print: $('btnPrint'), placed: $('placedBox'), search: $('search')};

  const save = () => { try { sessionStorage.setItem('oms_cart' + SK, JSON.stringify(cart)); sessionStorage.setItem('oms_pack' + SK, JSON.stringify(pack)); } catch (e) {} };
  const pk = i => (pack[i.id] && i.pack_charge > 0 ? i.pack_charge : 0);   // packing is added after the discount (never discounted)
  const unitPrice = i => (BOOK ? sp(i) : i.price) + pk(i);

  // Adjusts the cart to the stock (item removed / stock decreased). Returns true if anything changed.
  function clampCart() {
    let changed = false;
    Object.keys(cart).forEach(k => {
      const i = byId[k];
      if (!i || i.stock < 1 || i.stopped || !(cart[k] > 0)) { delete cart[k]; changed = true; }
      else if (cart[k] > i.stock) { cart[k] = i.stock; changed = true; }
    });
    Object.keys(pack).forEach(k => { if (!cart[k] || !byId[k] || !(byId[k].pack_charge > 0)) { delete pack[k]; changed = true; } });
    if (mp.fit()) changed = true;
    if (changed) save();
    return changed;
  }

  // An order whose answer was lost: pressing the button again with the same cart is the SAME order, not a second one. It is kept in the tab like the cart itself,
  // so it is still the same order after the page was refreshed (the order number of the try, the payment type and the cart it belongs to).
  const TK = 'oms_try' + SK, cartKey = () => JSON.stringify(mp.any() ? [cart, pack, mp.sig()] : [cart, pack]);
  let lastTry = null;
  const setTry = v => { lastTry = v; try { if (v) sessionStorage.setItem(TK, JSON.stringify(v)); else sessionStorage.removeItem(TK); } catch (e) {} };
  try { lastTry = JSON.parse(sessionStorage.getItem(TK) || 'null'); } catch (e) {}
  if (lastTry && (lastTry.cart !== cartKey() || !Object.keys(cart).length || Object.keys(cart).some(k => !byId[k]))) setTry(null);   // another cart: a new order
  if (lastTry) { const p = [...document.querySelectorAll('input[name="payment"]')].find(x => x.value === lastTry.pay); if (p) p.checked = true; }   // the cart stays exactly as it was sent (its own packets may already be counted in the stock)
  else clampCart();

  function change(key, delta) {   // key = item id, or item id @ price
    const id = mp.id(key), i = byId[id]; if (!i) return;
    mp.release(); delta = Math.max(delta, -mp.qty(key));
    let n = (cart[id] || 0) + delta;
    if (delta > 0 && i.stopped) return toast(t(i.stopped === 2 ? 'api.no_price' : 'api.item_stopped', {name: i.name}), 'error');
    if (delta > 0 && n > i.stock) return toast(t('js.only_n', {name: i.name, n: i.stock}), 'error');
    n = Math.min(999, n); mp.add(key, n - (cart[id] || 0));
    if (n <= 0) { delete cart[id]; delete pack[id]; } else cart[id] = n;
    if (!Object.keys(cart).length) setTry(null);   // emptied: what comes now is another customer, never the order whose answer was lost (else two customers get one code)
    nextCode();                      // the next customer started: the code of the customer before goes away
    save(); render();
  }

  // the quantity can be typed too (200 pieces = no 200 taps)
  const qb = OMS.qtyBox([el.lines], {totals: [el.amt], redraw: () => renderCart(), set: (k, d) => { const n = mp.qty(k) + d; change(k, d); return mp.qty(k) === Math.max(0, n); }});

  // the round button of a combo: all its books at once
  const cbAll = OMS.comboAll({combos: () => COMBOS, item: id => byId[id], cart: () => cart, done: () => {
    mp.fit(); Object.keys(pack).forEach(k => { if (!cart[k]) delete pack[k]; });
    if (!Object.keys(cart).length) setTry(null);
    nextCode();
    save(); render();
  }});

  // Card badges: "Stall stock" (the stall's real stock) and "Unsold" (ordered, not yet delivered). The colour follows what can still be ordered (stock - unsold).
  const stockTag = (s, stopped, total, unsold) => {
    if (stopped) return `<span class="stock stock-out">${esc(t(stopped === 2 ? 'js.no_price' : 'js.stopped'))}</span>`;
    const cls = s < 1 ? 'stock-out' : s <= LOW ? 'stock-low' : 'stock-ok';
    if (PAGE.wh) return `<span class="stock ${cls}">${esc(t('js.wh_stock', {n: s}))}</span>`;   // POS / Use for godown of the Godown Admin
    return `<span class="stock ${cls}">${esc(t('js.stall_stock', {n: total}))}</span><span class="stock stock-unsold">${esc(t('js.unsold', {n: unsold}))}</span>`;
  };

  // Item card = one button: every click adds 1 quantity to the cart (count in the card corner + in the summary)
  const cardHtml = (it, inGroup) => {
    const key = mp.pick(it.id), i = mp.at(key) || it;   // the price picked on the card
    const n = cart[i.id] || 0, out = i.stock < 1 || !!i.stopped;
    const g = inGroup && typeof inGroup === 'object' ? inGroup : null;
    const alone = i.discount_pct > 0 ? `<s class="muted small">${money(i.price)}</s> ${money(sp(i))} <span class="badge b-green">−${+i.discount_pct}%</span>` : money(i.price);
    const rq = g && (g.items.find(x => x.item_id === i.id) || {}).req ? ` <span class="badge b-amber">✔ ${esc(t('js.combo_req_item'))}</span>` : '';
    const price = !BOOK ? `<span class="item-price">${money(i.price)}</span>`
      : g ? `<span class="item-price">${g.disc > 0 ? `<s class="muted small">${money(i.price)}</s> ${money(piece(i, g))} <span class="badge b-green">🎁 −${+g.disc}%</span>` : money(i.price)}</span><span class="item-alone muted small">${esc(t('js.combo_alone'))}: ${alone}</span>${rq}`
      : `<span class="item-price">${alone}</span>`;
    return mp.card(i, `<button type="button" class="item-card ${n ? 'in-cart' : ''} ${out ? 'is-out' : ''}" data-act="inc" data-id="${key}" ${out ? 'disabled' : ''}
          aria-label="${esc(t('shop.add_aria', {name: i.name}) + (n ? ', ' + t('shop.in_cart', {n}) : ''))}">
        ${n ? `<span class="item-count">${n}</span>` : ''}
        ${(i.counters || []).length ? `<span class="item-counter">${esc((i.counters.length > 1 ? t('th.counters') : t('th.counter')) + ' ' + i.counters.join(', '))}</span>` : ''}
        ${i.code ? `<span class="item-counter mono">${esc(i.code)}</span>` : ''}
        <span class="item-name">${esc(i.name)}</span>
        ${price}
        ${stockTag(i.stock, i.stopped, i.stall_stock ?? i.stock, i.unsold || 0)}
      </button>`);
  };
  // a cashier with several categories: the items are shown category by category (a heading + its items), not mixed
  const MULTI = PAGE.catn && Object.keys(PAGE.catn).length > 1;
  const byCat = arr => Object.keys(PAGE.catn).map(c => {
    const its = arr.filter(i => i.category === c);
    return its.length ? `<div class="grp-head cat-head"><b>${esc(PAGE.catn[c])}</b></div><div class="grp-items">${its.map(i => cardHtml(i, false)).join('')}</div>` : '';
  }).join('');
  function renderItems() {
    if (mp.hold()) return;
    const q = el.search.value.trim().toLowerCase();
    const list = ITEMS.filter(i => i.name.toLowerCase().includes(q) || (i.code || '').toLowerCase().includes(q));   // code = barcode (only the pages of the Godown Admin send it)
    if (!BOOK || !COMBOS.length) {
      el.list.innerHTML = (MULTI ? byCat(list) : list.map(i => cardHtml(i, false)).join('')) || (ITEMS.length ? `<p class="empty">${esc(t('shop.none_found'))}</p>` : '');
      return;
    }
    // Book: every item of the menu is shown - the items of a combo group together under their group, the other items below
    let h = '';
    const shown = COMBOS.map(g => ({g, its: g.items.map(x => list.find(i => i.id === x.item_id)).filter(i => i && gOf(i.id) === g)})).filter(x => x.its.length || list.length === ITEMS.length);   // an item is shown ONCE (under the first combo it belongs to); every combo still works in the background (summary). The cards stand in the combo's own sequence
    if (shown.length) {   // ALL combo lines on top (side by side on a PC), then the items of the combos
      const on = cbAll.state(), head = g => { const sc = split(g); return `<div class="grp-head">${cbAll.html(g, on)}<b>🎁 ${esc(g.name)}</b> <span class="badge b-green">${esc(t('js.combo_pick', {n: g.pick, d: +g.disc}))}</span>${g.items.some(x => x.req) ? ` <span class="badge b-amber">${esc(t(g.items.every(x => x.req) ? 'js.combo_req_all' : 'js.combo_req_some'))}</span>` : ''}${sc.k ? ` <span class="badge b-blue">${esc(t('js.combo_formed', {n: sc.k}))}</span>` : ''}</div>`; };
      const cards = shown.map(x => x.its.map(i => cardHtml(i, COMBOS.filter(c => c.items.some(y => y.item_id === i.id)).length > 1 ? {...x.g, disc: 0} : x.g)).join('')).join('');
      h += `<div class="grp-row">${shown.map(x => head(x.g)).join('')}</div>` + (`<div class="grp-items">${cards}</div>`);
    }
    const rest = list.filter(i => !gOf(i.id));
    if (rest.length) h += (COMBOS.length ? `<div class="grp-head"><b>${esc(t('js.combo_other'))}</b></div>` : '') + (MULTI ? byCat(rest) : `<div class="grp-items">${rest.map(i => cardHtml(i, false)).join('')}</div>`);
    el.list.innerHTML = h || (ITEMS.length ? `<p class="empty">${esc(t('shop.none_found'))}</p>` : '');
  }

  function renderCart() {
    if (mp.hold()) return;
    const pos = {}; ITEMS.forEach((i, n) => { pos[i.id] = n; }); const ids = Object.keys(cart).sort((a, b) => (pos[a] ?? 1e9) - (pos[b] ?? 1e9)).flatMap(id => mp.keys(id));   // the summary in the sequence of the list (barcode)
    let tq = 0, tw = 0, ta = 0, ls = 0;   // ls = the same cart at list prices (for the 'you saved' line)
    const sel = {};   // group id -> split result
    if (BOOK) COMBOS.forEach(g => { if (g.items.some(x => cart[x.item_id])) { const sc0 = split(g); if (sc0.k > 0) sel[g.id] = sc0; } });   // only the combos that are really formed are shown; the rest is sold as plain items
    const outRows = [];   // Book: pieces sold outside the combo, shown below the combo block
    const qtyBtns = (id, n, i, shown = n) => `<div class="qty qty-sm"><button data-act="dec" data-id="${id}" aria-label="${esc(t('sum.dec'))}">−</button>${qb.html(id, shown, n)}<button data-act="inc" data-id="${id}" aria-label="${esc(t('sum.inc'))}" ${(cart[i.id] || 0) >= i.stock ? 'disabled' : ''}>+</button></div>`;
    const dist = {}; if (BOOK) Object.keys(cart).forEach(id => Object.assign(dist, mp.spread(id, COMBOS.filter(g => sel[g.id]).map(g => [g.id, sel[g.id].inn[id] || 0]))));   // the pieces of every line inside every combo
    const seen = {}, inOf = (g, id) => (dist[id] || {})[g.id] || 0, totIn = id => Object.values(dist[id] || {}).reduce((a, b) => a + b, 0);
    const line = (id, g) => {   // id = the key of the line
      const i = mp.at(id), n = mp.qty(id);
      if (g) {   // item of a combo group (it can be in several groups): the part inside THIS combo at the group discount, the rest at the item's own discount
        const inC = inOf(g, id), tin = totIn(id), out = n - tin, pp = pk(i), pin = piece(i, g) + pp, pout = sp(i) + pp, hasPk = i.pack_charge > 0, first = !seen[id];
        const disc = i.discount_pct > 0 ? ' (−' + (+i.discount_pct) + '%)' : '';
        if (first) {
          seen[id] = 1; tq += n; tw += n * i.weight; ta += out * pout; ls += n * (i.price + pp);
          // the pieces OUTSIDE every combo (leftover or the item's combo count is used up) are shown as a separate line, with the item's own discount
          if (out > 0) outRows.push(`<div class="cart-line cart-out"><div class="cl-name">${esc(i.name)} <span class="badge b-grey">${esc(t('js.out_combo'))}</span><small>${money(pout)} × ${out}${disc}</small>${inC ? '' : mp.line(id)}</div>${qtyBtns(id, n, i, out)}<div class="cl-total">${money(out * pout)}</div></div>`);
        }
        ta += inC * pin;
        if (!inC) return '';
        const packLbl = hasPk && first ? `<label class="pack-chk"><input type="checkbox" data-pack="${i.id}" ${pack[i.id] ? 'checked' : ''}> 📦 ${esc(t('sum.pack', {amt: money(i.pack_charge)}))}</label>` : '';
        return `<div class="cart-line">
          <div class="cl-name">${esc(i.name)} <span class="badge b-green">🎁 ${esc(t('js.in_combo'))}</span><small>${money(pin)} × ${inC}${out ? ' · ' + n + ' = ' + tin + ' 🎁 + ' + out : ''}${first ? wtSep(i.weight * n) : ''}</small>${mp.line(id)}${packLbl}</div>
          ${qtyBtns(id, n, i, inC)}<div class="cl-total">${money(inC * pin)}</div></div>`;
      }
      const up = unitPrice(i), hasPack = i.pack_charge > 0;
      tq += n; tw += n * i.weight; ta += n * up; ls += n * (i.price + pk(i));
      return `<div class="cart-line">
        <div class="cl-name">${esc(i.name)}<small>${money(up)} × ${n}${wtSep(i.weight * n)}</small>${mp.line(id)}${hasPack ? `<label class="pack-chk"><input type="checkbox" data-pack="${i.id}" ${pack[i.id] ? 'checked' : ''}> 📦 ${esc(t('sum.pack', {amt: money(i.pack_charge)}))}</label>` : ''}</div>
        ${qtyBtns(id, n, i)}<div class="cl-total">${money(up * n)}</div>
      </div>`;
    };
    let h = '';
    if (BOOK) COMBOS.forEach(g => {   // one block per group that has pieces in the cart: its items, then how many combos are formed (+ a free coupon for each)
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
    el.lines.innerHTML = h || `<p class="empty">${esc(t('sum.empty'))}</p>`;
    el.qty.textContent = tq; el.wt.textContent = weight(tw); el.amt.textContent = money(ta);
    qb.back(typing);
    el.place.disabled = !ids.length || placing;
    renderCoupons();
  }

  function render() { renderItems(); renderCart(); }

  // Live refresh of stock/price (the count stays correct after other users' orders)
  async function refreshStock(announce = true) {
    try {
      const r = await get(API + '?action=stock' + QS);
      const json = JSON.stringify([r.items, r.combos || [], r.gives || []]);
      if (json === lastStockJson) return;
      lastStockJson = json; gv.set(r.gives); ITEMS = r.items; COMBOS = prepCombos(r.combos); acache = null; index();
      if (clampCart() && announce) toast(t('js.cart_adjusted'), 'error');
      render();
    } catch (e) { /* network issue: try again on the next poll */ }
  }

  // Only the code of an order that is really PLACED is shown, until the next cart is started. (The code of the NEXT order used to stand here right after placing: a customer who took a photo
  // of the screen had the next customer's code, and that one was "already delivered" at his first scan.)
  let shownCode = '', preCode = '', preAsk = 0;
  function setCode(c) { shownCode = c; el.code.closest('.sum-id').classList.toggle('is-pre', !!c && c === preCode); el.code.textContent = c || '······'; if (c) qr(el.qr, c, 96); else { el.qr.innerHTML = ''; delete el.qr.dataset.qrText; } }

  // Stall with a Kitchen person (PAGE.pre): the code is shown BEFORE Place Order too. It is reserved for the cart on the screen and sent with it, so the order gets this very code. After Place Order it stays
  // until the next customer's first item; only then a new one comes. An emptied cart gets a new code as well: never one code for two customers. Kept in the tab, so a refresh shows the same code.
  const PRE = !!PAGE.pre, PK = 'oms_pre' + SK;
  function setPre(c) { preCode = c; try { if (c) sessionStorage.setItem(PK, c); else sessionStorage.removeItem(PK); } catch (e) {} }
  async function askPre() {
    if (!PRE || placing || shownCode) return;
    const n = ++preAsk;
    try { const r = await get(API + '?action=new_code' + QS); if (n === preAsk && !placing && !shownCode) { setPre(r.code); setCode(r.code); } } catch (e) { /* asked again with the next stock check; without it the order gets its code when it is placed */ }
  }
  function nextCode() {
    if (PRE && shownCode && shownCode === preCode && Object.keys(cart).length) return;   // still the same customer
    if (shownCode) { setPre(''); setCode(''); }
    askPre();
  }

  document.addEventListener('click', e => {
    const b = e.target.closest('[data-act]');
    if (b && !b.disabled) change(b.dataset.id, b.dataset.act === 'inc' ? 1 : -1);
    const a = e.target.closest('[data-cball]'); if (a && !placing) cbAll.toggle(+a.dataset.cball);
  });
  document.addEventListener('change', e => {
    const c = e.target.closest('[data-pack]'); if (!c) return;
    if (c.checked) pack[c.dataset.pack] = true; else delete pack[c.dataset.pack];
    save(); renderCart();
  });
  el.search.addEventListener('input', renderItems);
  if ($('tableNo')) $('tableNo').addEventListener('input', e => { e.target.value = e.target.value.replace(/[^\d૦-૯०-९]/g, ''); e.target.classList.remove('bad'); });

  el.place.addEventListener('click', async () => {
    if (placing || !qb.flush()) return;
    const lines = mp.send();
    const combos = BOOK ? ccBuild() : [];
    if (!lines.length) return toast(t('js.cart_empty'), 'error');
    const payment = document.querySelector('input[name="payment"]:checked')?.value;
    if (!payment) return toast(t('js.pick_payment'), 'error');
    const tb = $('tableNo'), table = tb ? tb.value.trim() : '';   // a stall with table numbers: no order without one
    if (tb && !/^\d{1,4}$/.test(table.replace(/[૦-૯]/g, d => d.charCodeAt(0) - 0xAE6).replace(/[०-९]/g, d => d.charCodeAt(0) - 0x966))) { tb.classList.add('bad'); tb.focus(); return toast(t('js.kt_type_table'), 'error'); }
    placing = true; el.place.disabled = true; el.place.textContent = t('js.placing');
    lastOrder = null; el.print.disabled = true; el.placed.hidden = true;   // the coupon of the previous customer can not be printed for this one (My Orders prints it again)
    try {
      const body = {payment, items: lines, combos, give: gv.build(), pack: Object.keys(pack).filter(k => cart[k]), ...(tb ? {table} : {})}, sig = JSON.stringify(body);
      if (!lastTry || lastTry.sig !== sig) setTry({sig, rid: newRid(), pay: payment, cart: cartKey()});   // saved before it is sent: a refresh while it is on the way is safe too
      const r = await postSafe(API + '?action=place' + QS, {...body, rid: lastTry.rid, ...(preCode ? {code: preCode} : {})});
      setTry(null); if (tb) tb.value = '';
      preAsk++; setPre(''); lastOrder = r.order; setCode(lastOrder.code);   // the same code as on the printed coupon
      cart = {}; pack = {}; cc = {}; mp.clear(); gv.clear(); save();
      el.print.disabled = false;
      el.placed.hidden = false;
      el.placed.innerHTML = t('js.placed', {code: esc(lastOrder.code), amount: money(lastOrder.total_amount), pay: t('pay.' + lastOrder.payment)});
      toast(t('js.placed_toast'), 'success');
      document.dispatchEvent(new CustomEvent('oms:placed'));
      placing = false;
      await refreshStock(false);   // show the decreased stock immediately
      render();
    } catch (e) {
      toast(e.message, 'error');
      placing = false;
      if (!e.net) { setTry(null); await refreshStock(); }   // the stock was wrong, so show the new one (answer lost: the cart stays exactly as it is, so the next press is the same order)
    } finally {
      placing = false;
      el.place.textContent = t('sum.place');
      render();
    }
  });

  el.print.addEventListener('click', () => { if (lastOrder && !el.print.disabled) { el.print.disabled = true; printReceipt(lastOrder); } });   // one print per order: the button goes OFF after the click, the next order switches it ON again

  render();
  if (PRE) { try { setPre(sessionStorage.getItem(PK) || ''); } catch (e) {} if (preCode) setCode(preCode); else askPre(); }
  setTimeout(() => setInterval(() => { if (!placing && !lastTry && !document.hidden) { refreshStock(); askPre(); } }, 8000), Math.random() * 8000);   // random start: all cashiers do not ask in the same second (the gap stays 8 s)
  document.addEventListener('visibilitychange', () => { if (!placing && !lastTry && !document.hidden) refreshStock(); });
})();
