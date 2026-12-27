/* Fund notes tables (500,200,100,50,20,10,5,2,1): live amount per row + total */
(function () {
  const cur = window.PAGE && window.PAGE.cur != null ? window.PAGE.cur : '₹';
  const fmt = n => cur + Number(n).toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2});
  function calc(box) {
    let tot = 0;
    box.querySelectorAll('input[data-d]').forEach(inp => {
      let n = parseInt(inp.value, 10); if (!(n > 0)) n = 0;
      const sub = n * parseInt(inp.dataset.d, 10); tot += sub;
      const tr = inp.closest('tr'); const s = tr && tr.querySelector('.fn-sub'); if (s) s.textContent = fmt(sub);
      if (tr) tr.classList.toggle('on', n > 0);
    });
    const t = box.querySelector('[data-fn-total]'); if (t) t.textContent = fmt(tot);
  }
  document.querySelectorAll('[data-fn]').forEach(g => { calc(g); g.addEventListener('input', () => calc(g)); });
})();
