/* Formulas for the Excel page (assets/grid.js): =D2*1.1, =SUM(D2:D9), =IF(F2>50;"a";"b") ... No eval: own small reader. */
(function (G) {
  'use strict';
  var TOK = /\s+|"(?:[^"]|"")*"|\$?[A-Z]{1,2}\$?\d+(?![\w(.])|\$?[A-Z]{1,2}(?=\s*:\s*\$?[A-Z]{1,2}(?![\w(]))|\d+\.?\d*(?:E[+-]?\d+)?|\.\d+|[A-Z][A-Z0-9_.]*|<=|>=|<>|[-+*\/^&=<>(),;:%]/gi;
  var REF = /"(?:[^"]|"")*"|[A-Z_][A-Z0-9_.]*\(|(\$?)([A-Z]{1,2})(\$?)(\d+)(?![\w(.])/gi;
  function Err(e) { this.e = e; }
  var bad = function (e) { throw new Err(e); };
  var letter = function (i) { var n = ''; for (i++; i > 0; i = Math.floor((i - 1) / 26)) n = String.fromCharCode(65 + (i - 1) % 26) + n; return n; };
  var colNo = function (s) { var n = 0; s = s.toUpperCase(); for (var i = 0; i < s.length; i++) n = n * 26 + s.charCodeAt(i) - 64; return n - 1; };
  /** changes every cell reference: f(row number, column index, row fixed, column fixed) -> [row, column] or null = #REF! */
  function refs(src, f) { return src.replace(REF, function (m, a, c, b, r) { if (!c) return m; var n = f(+r, colNo(c), !!b, !!a); return n && n[0] > 0 && n[1] >= 0 ? a + letter(n[1]) + b + n[0] : '#REF!'; }); }
  function shift(src, dy, dx) { return refs(src, function (r, c, fr, fc) { return [fr ? r : r + dy, fc ? c : c + dx]; }); }
  /** cells were moved: references to them follow. f(row, column) -> [row, column] or null = not moved; an area follows only when it was moved whole */
  function follow(src, f) {
    return src.replace(/"(?:[^"]|"")*"|[A-Z_][A-Z0-9_.]*\(|(\$?)([A-Z]{1,2})(\$?)(\d+)(?:(\s*:\s*)(\$?)([A-Z]{1,2})(\$?)(\d+))?(?![\w(.])/gi, function (m, a, c, b, r, t, a2, c2, b2, r2) {
      if (!c) return m; var n = f(+r, colNo(c)), n2 = t ? f(+r2, colNo(c2)) : null; if (!n || t && !n2) return m; return a + letter(n[1]) + b + n[0] + (t ? t + a2 + letter(n2[1]) + b2 + n2[0] : '');
    });
  }
  function num(v) { if (v === null || v === '') return 0; if (typeof v === 'number') return v; if (typeof v === 'boolean') return v ? 1 : 0; var s = String(v).trim(); if (/^-?\d+(\.\d+)?%?$/.test(s)) return s.slice(-1) === '%' ? parseFloat(s) / 100 : parseFloat(s); bad('#VALUE!'); }
  function str(v) { return v === null ? '' : typeof v === 'boolean' ? (v ? 'TRUE' : 'FALSE') : typeof v === 'number' ? out(v) : String(v); }
  function out(n) { return String(Math.round(n * 1e8) / 1e8); }
  function truth(v) { if (typeof v === 'string') { if (/^true$/i.test(v)) return true; if (/^false$/i.test(v)) return false; } return num(v) !== 0; }
  function one(v) { return v && v.rg ? (v.rg.length === 1 && v.rg[0].length === 1 ? v.rg[0][0] : bad('#VALUE!')) : v; }
  function flat(a) { var o = []; a.forEach(function (v) { if (v && v.rg) v.rg.forEach(function (r) { r.forEach(function (x) { o.push([x, 1]); }); }); else o.push([v, 0]); }); return o; }
  function nums(a) { var o = []; flat(a).forEach(function (x) { if (x[1]) { if (typeof x[0] === 'number') o.push(x[0]); } else o.push(num(x[0])); }); return o; }   // texts inside a range do not count, as in Excel
  function cmp(a, b) { if (a === null) a = typeof b === 'string' ? '' : 0; if (b === null) b = typeof a === 'string' ? '' : 0; if (typeof a === typeof b) { if (typeof a === 'string') { a = a.toLowerCase(); b = b.toLowerCase(); } return a < b ? -1 : a > b ? 1 : 0; } var w = {number: 0, string: 1, boolean: 2}; return w[typeof a] - w[typeof b]; }
  function crit(c) {
    var m = /^(<=|>=|<>|=|<|>)?([\s\S]*)$/.exec(str(one(c))), op = m[1] || '=', t = m[2], n = /^-?\d+(\.\d+)?$/.test(t) ? parseFloat(t) : null, re = n === null ? new RegExp('^' + t.replace(/[.+^${}()|[\]\\]/g, '\\$&').replace(/\*/g, '[\\s\\S]*').replace(/\?/g, '[\\s\\S]') + '$', 'i') : null;
    return function (v) { if (op === '=' || op === '<>') { var hit = n !== null ? (typeof v === 'number' ? v === n : v !== null && v === t) : re.test(str(v)); return op === '=' ? hit : !hit; } if (n !== null ? typeof v !== 'number' : typeof v !== 'string') return false; var d = cmp(v, n !== null ? n : t); return op === '<' ? d < 0 : op === '>' ? d > 0 : op === '<=' ? d <= 0 : d >= 0; };
  }
  function pickIf(a) { if (!a[0] || !a[0].rg) bad('#VALUE!'); var t = crit(a[1]), s = a[2] && a[2].rg ? a[2].rg : a[0].rg, o = []; a[0].rg.forEach(function (r, y) { r.forEach(function (v, x) { if (t(v) && s[y] && typeof s[y][x] === 'number') o.push(s[y][x]); }); }); return o; }
  function sum(l) { return l.reduce(function (a, b) { return a + b; }, 0); }
  function rnd(way) { return function (a) { var n = num(one(a[0])), p = Math.pow(10, a.length > 1 ? Math.trunc(num(one(a[1]))) : 0), v = Math.abs(n) * p; v = way ? way(parseFloat(v.toPrecision(14))) : Math.round(parseFloat(v.toPrecision(14))); return (n < 0 ? -v : v) / p; }; }
  function mult(way) { return function (a) { var n = num(one(a[0])), s = a.length > 1 ? num(one(a[1])) : 1; return s ? parseFloat((way(parseFloat((n / s).toPrecision(14))) * s).toPrecision(14)) : 0; }; }
  function look(a, near) { var l = a[0], t = a[1]; l = one(l); if (!t || !t.rg) bad('#VALUE!'); var hit = -1; for (var i = 0; i < t.rg.length; i++) { var d = cmp(t.rg[i][0], l); if (near ? d <= 0 && t.rg[i][0] !== null : d === 0 && typeof t.rg[i][0] === typeof l) { hit = i; if (!near) break; } } return hit < 0 ? bad('#N/A') : hit; }
  function nth(big) { return function (a) { var l = nums([a[0]]).sort(function (x, y) { return big ? y - x : x - y; }), k = num(one(a[1])); return l[k - 1] === undefined ? bad('#NUM!') : l[k - 1]; }; }
  function txt(f) { return function (a) { return f(str(one(a[0])), a.slice(1).map(one)); }; }
  var F = {
    SUM: function (a) { return sum(nums(a)); }, PRODUCT: function (a) { return nums(a).reduce(function (x, y) { return x * y; }, 1); }, AVERAGE: function (a) { var l = nums(a); return l.length ? sum(l) / l.length : bad('#DIV/0!'); },
    MIN: function (a) { var l = nums(a); return l.length ? Math.min.apply(null, l) : 0; }, MAX: function (a) { var l = nums(a); return l.length ? Math.max.apply(null, l) : 0; }, MEDIAN: function (a) { var l = nums(a).sort(function (x, y) { return x - y; }), m = l.length >> 1; return l.length ? (l.length % 2 ? l[m] : (l[m - 1] + l[m]) / 2) : bad('#NUM!'); },
    COUNT: function (a) { return flat(a).filter(function (x) { return typeof x[0] === 'number'; }).length; }, COUNTA: function (a) { return flat(a).filter(function (x) { return x[0] !== null; }).length; }, COUNTBLANK: function (a) { return flat(a).filter(function (x) { return x[0] === null || x[0] === ''; }).length; },
    COUNTIF: function (a) { if (!a[0] || !a[0].rg) bad('#VALUE!'); var t = crit(a[1]); return flat([a[0]]).filter(function (x) { return t(x[0]); }).length; }, SUMIF: function (a) { return sum(pickIf(a)); }, AVERAGEIF: function (a) { var l = pickIf(a); return l.length ? sum(l) / l.length : bad('#DIV/0!'); },
    LARGE: nth(true), SMALL: nth(false), ROUND: rnd(), ROUNDUP: rnd(Math.ceil), ROUNDDOWN: rnd(Math.floor), TRUNC: rnd(Math.floor), INT: function (a) { return Math.floor(num(one(a[0]))); }, ABS: function (a) { return Math.abs(num(one(a[0]))); }, SQRT: function (a) { var n = num(one(a[0])); return n < 0 ? bad('#NUM!') : Math.sqrt(n); },
    MOD: function (a) { var n = num(one(a[0])), d = num(one(a[1])); return d ? n - d * Math.floor(n / d) : bad('#DIV/0!'); }, POWER: function (a) { return Math.pow(num(one(a[0])), num(one(a[1]))); }, CEILING: mult(Math.ceil), FLOOR: mult(Math.floor), MROUND: mult(Math.round),
    AND: function (a) { return flat(a).every(function (x) { return x[0] === null || truth(x[0]); }); }, OR: function (a) { return flat(a).some(function (x) { return x[0] !== null && truth(x[0]); }); }, NOT: function (a) { return !truth(one(a[0])); },
    CONCAT: function (a) { return flat(a).map(function (x) { return str(x[0]); }).join(''); }, LEN: txt(function (s) { return s.length; }), UPPER: txt(function (s) { return s.toUpperCase(); }), LOWER: txt(function (s) { return s.toLowerCase(); }), TRIM: txt(function (s) { return s.replace(/ +/g, ' ').trim(); }),
    PROPER: txt(function (s) { return s.toLowerCase().replace(/(^|[^a-z])([a-z])/g, function (m, a, b) { return a + b.toUpperCase(); }); }), LEFT: txt(function (s, a) { return s.slice(0, a.length ? num(a[0]) : 1); }), RIGHT: txt(function (s, a) { var n = a.length ? num(a[0]) : 1; return n > 0 ? s.slice(-n) : ''; }), MID: txt(function (s, a) { return s.substr(num(a[0]) - 1, num(a[1])); }),
    SUBSTITUTE: txt(function (s, a) { return str(a[0]) === '' ? s : s.split(str(a[0])).join(str(a[1])); }), VALUE: function (a) { return num(one(a[0])); }, ISBLANK: function (a) { return one(a[0]) === null; }, ISNUMBER: function (a) { return typeof one(a[0]) === 'number'; },
    VLOOKUP: function (a) { var i = look(a, a.length > 3 ? truth(one(a[3])) : true), c = num(one(a[2])); return a[1].rg[i][c - 1] === undefined ? bad('#REF!') : a[1].rg[i][c - 1]; }, MATCH: function (a) { return look(a, a.length > 2 ? num(one(a[2])) !== 0 : true) + 1; }, INDEX: function (a) { if (!a[0] || !a[0].rg) bad('#VALUE!'); var g = a[0].rg, y = num(one(a[1])), x = a.length > 2 ? num(one(a[2])) : 1; if (g.length === 1 && a.length < 3) { x = y; y = 1; } return g[y - 1] && g[y - 1][x - 1] !== undefined ? g[y - 1][x - 1] : bad('#REF!'); }
  };
  F.CONCATENATE = F.CONCAT;
  /** value of a formula. at(row number, column index) gives the value of a cell; rows = last row, cols = number of columns */
  function run(src, at, rows, cols) {
    var t = [], pos = 0, p = 0, m, s = src.slice(1); if (/#REF!/.test(s)) bad('#REF!'); TOK.lastIndex = 0; while ((m = TOK.exec(s))) { if (m.index !== pos) bad('#NAME?'); pos = TOK.lastIndex; if (m[0].trim()) t.push(m[0]); } if (pos !== s.length) bad('#NAME?');
    var isRef = function (x) { return x !== undefined && /^\$?[A-Z]{1,2}\$?\d+$/i.test(x); }, isCol = function (x) { return x !== undefined && /^\$?[A-Z]{1,2}$/i.test(x); }, rc = function (x) { var q = /^\$?([A-Z]+)\$?(\d+)?$/i.exec(x); return [q[2] ? +q[2] : 0, colNo(q[1])]; };
    function range(a, b) { return function () { var y0 = Math.min(a[0], b[0]), y1 = Math.min(Math.max(a[0], b[0]), rows), x0 = Math.min(a[1], b[1]), x1 = Math.min(Math.max(a[1], b[1]), cols - 1), o = []; for (var y = y0; y <= y1; y++) { var l = []; for (var x = x0; x <= x1; x++) l.push(at(y, x)); o.push(l); } return {rg: o}; }; }
    function prim() {
      var x = t[p++]; if (x === undefined) bad('#NAME?');
      if (x === '(') { var e = expr(); if (t[p] === ')') p++; else if (p < t.length) bad('#NAME?'); return e; } if (x === '-') { var u = prim2(); return function () { return -num(one(u())); }; } if (x === '+') return prim2();
      if (x[0] === '"') { var q = x.slice(1, -1).replace(/""/g, '"'); return function () { return q; }; }
      if (isRef(x)) { if (t[p] === ':' && isRef(t[p + 1])) { p += 2; return range(rc(x), rc(t[p - 1])); } var c = rc(x); return function () { return c[1] < cols && c[0] > 0 ? at(c[0], c[1]) : null; }; }
      if (isCol(x) && t[p] === ':' && isCol(t[p + 1])) { p += 2; var a = rc(x), b = rc(t[p - 1]); return range([2, a[1]], [rows, b[1]]); }
      if (/^[\d.]/.test(x)) { var n = parseFloat(x); return function () { return n; }; }
      var f = x.toUpperCase(); if (f === 'TRUE' || f === 'FALSE') { if (t[p] === '(' && t[p + 1] === ')') p += 2; return function () { return f === 'TRUE'; }; }
      if (t[p] !== '(') bad('#NAME?'); p++; var g = []; if (t[p] === ')') p++; else for (;;) { if (t[p] === ',' || t[p] === ';' || t[p] === ')') g.push(function () { return null; }); else g.push(expr()); if (t[p] === ',' || t[p] === ';') { p++; continue; } if (t[p] === ')') { p++; break; } if (p >= t.length) break; bad('#NAME?'); }
      if (f === 'IF') return function () { return truth(one(g[0]())) ? (g[1] ? g[1]() : true) : (g[2] ? g[2]() : false); };
      if (f === 'IFERROR') return function () { try { return one(g[0]()); } catch (e) { if (e instanceof Err && e.e !== '#CIRC!') return g[1] ? g[1]() : ''; throw e; } };
      if (!Object.prototype.hasOwnProperty.call(F, f)) bad('#NAME?'); if (!g.length) bad('#VALUE!'); return function () { return F[f](g.map(function (z) { return z(); })); };
    }
    function prim2() { var e = prim(); while (t[p] === '%') { p++; e = (function (z) { return function () { return num(one(z())) / 100; }; })(e); } return e; }
    function bin(next, ops) { return function () { var a = next(); while (ops[t[p]] && Object.prototype.hasOwnProperty.call(ops, t[p])) a = (function (l, o, r) { return function () { return o(one(l()), one(r())); }; })(a, ops[t[p++]], next()); return a; }; }
    var pow = bin(prim2, {'^': function (a, b) { var v = Math.pow(num(a), num(b)); return isFinite(v) ? v : bad('#NUM!'); }}), mul = bin(pow, {'*': function (a, b) { return num(a) * num(b); }, '/': function (a, b) { a = num(a); b = num(b); return b ? a / b : bad('#DIV/0!'); }}),
      add = bin(mul, {'+': function (a, b) { return num(a) + num(b); }, '-': function (a, b) { return num(a) - num(b); }}), cat = bin(add, {'&': function (a, b) { return str(a) + str(b); }}),
      expr = bin(cat, {'=': function (a, b) { return cmp(a, b) === 0; }, '<>': function (a, b) { return cmp(a, b) !== 0; }, '<': function (a, b) { return cmp(a, b) < 0; }, '>': function (a, b) { return cmp(a, b) > 0; }, '<=': function (a, b) { return cmp(a, b) <= 0; }, '>=': function (a, b) { return cmp(a, b) >= 0; }});
    var e = expr(); if (p < t.length) bad('#NAME?'); var v = one(e()); if (typeof v === 'number' && !isFinite(v)) bad('#NUM!'); return v;
  }
  G.XGCalc = {run: run, shift: shift, refs: refs, follow: follow, letter: letter, colNo: colNo, Err: Err, out: out};
})(typeof window === 'undefined' ? globalThis : window);
