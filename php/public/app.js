(function () {
  'use strict';
  var d = document;
  var h = d.documentElement;
  function meta(n) { var e = d.querySelector('meta[name="' + n + '"]'); return e ? e.getAttribute('content') : ''; }
  var themeKey = meta('cm:theme-key') || 'oab-theme';
  var langKey = meta('cm:lang-key') || 'oab-lang';
  var texts = {};
  var lang = 'en';
  var view = null;
  var out = d.getElementById('out');
  var status = d.getElementById('status');

  function t(k) { return texts[k] || k; }
  function el(tag, text, cls) {
    var e = d.createElement(tag);
    if (text !== undefined) e.textContent = text;
    if (cls) e.className = cls;
    return e;
  }

  // ---- theme: same key and behaviour as the documentation pages ----
  var btn = d.getElementById('theme-btn');
  btn.setAttribute('aria-pressed', String(h.classList.contains('light')));
  btn.addEventListener('click', function () {
    var mode = h.classList.contains('light') ? 'dark' : 'light';
    h.classList.remove('dark', 'light');
    h.classList.add(mode);
    try { localStorage.setItem(themeKey, mode); } catch (e) { /* storage may be blocked */ }
    btn.setAttribute('aria-pressed', String(mode === 'light'));
    var m = d.querySelector('meta[name="theme-color"]');
    if (m) m.setAttribute('content', mode === 'light' ? '#9aa3b0' : '#0b0d10');
  });

  // ---- language: texts come from lang/<code>.json, English is the fallback ----
  function apply() {
    d.querySelectorAll('[data-i18n]').forEach(function (n) { if (texts[n.getAttribute('data-i18n')]) n.textContent = texts[n.getAttribute('data-i18n')]; });
    d.querySelectorAll('[data-lang]').forEach(function (b) { b.classList.toggle('active', b.getAttribute('data-lang') === lang); });
    h.setAttribute('lang', lang);
  }
  function setLang(code, save) {
    fetch('lang/' + code + '.json').then(function (r) { return r.json(); }).then(function (j) {
      texts = j; lang = code; apply();
      if (save) { try { localStorage.setItem(langKey, code); } catch (e) { /* storage may be blocked */ } }
      if (view) load();
    }).catch(function () { /* keep the current language */ });
  }
  d.querySelectorAll('[data-lang]').forEach(function (b) {
    b.addEventListener('click', function () { setLang(b.getAttribute('data-lang'), true); });
  });
  var saved = 'en';
  try { saved = localStorage.getItem(langKey) || 'en'; } catch (e) { saved = 'en'; }
  setLang(saved === 'id' ? 'id' : 'en', false);

  // ---- data ----
  function say(msg, bad) { status.textContent = msg; status.className = 'app-status' + (bad ? ' err' : ''); }

  function table(heads, rows, numFrom) {
    var tb = el('table');
    var tr = el('tr');
    heads.forEach(function (x, i) { tr.appendChild(el('th', x, i >= numFrom ? 'num' : '')); });
    var th = el('thead'); th.appendChild(tr); tb.appendChild(th);
    var body = el('tbody');
    rows.forEach(function (r) {
      var row = el('tr');
      r.forEach(function (c, i) { row.appendChild(el('td', c, i >= numFrom ? 'num' : '')); });
      body.appendChild(row);
    });
    tb.appendChild(body);
    return tb;
  }
  function section(title, map, names) {
    out.appendChild(el('h2', title));
    out.appendChild(table([t('account'), t('amount')], Object.keys(map).map(function (c) { return [c + ' ' + (names[c] || ''), map[c]]; }), 1));
  }
  function render(v, j) {
    out.textContent = '';
    if (v === 'accounts') {
      var byId = {};
      j.accounts.forEach(function (a) { byId[a.id] = a; });
      function depth(a) { var n = 0; while (a.parent && byId[a.parent] && n < 20) { a = byId[a.parent]; n++; } return n; }
      var list = j.accounts.slice().sort(function (a, b) { return String(a.code).localeCompare(String(b.code)); });
      var rows = [];
      (function walk(parent, level) {
        list.filter(function (a) { return (a.parent || null) === parent || (parent === null && a.parent && !byId[a.parent]); }).forEach(function (a) {
          rows.push([new Array(level + 1).join('\u2003') + a.code, a.name + (a.active === false ? ' (' + t('inactive') + ')' : ''), a.type, a.role || '']);
          walk(a.id, level + 1);
        });
      })(null, 0);
      out.appendChild(table([t('code'), t('name'), t('type'), t('role')], rows, 99));
    } else if (v === 'entries') {
      if (!j.entries.length) { out.appendChild(el('p', t('no_entries'))); return; }
      out.appendChild(table([t('date'), t('key'), t('memo'), t('f_status'), t('debit'), t('credit')], j.entries.map(function (e) {
        return [e.date, e.key, e.memo, (e.status === 'draft' ? t('s_draft') : t('s_posted')) + (e.reversed ? ' (' + t('reversed') + ')' : ''), e.debit, e.credit];
      }), 4));
      out.appendChild(el('p', t('total') + ': ' + j.total));
    } else if (v === 'trial_balance') {
      out.appendChild(table([t('account'), t('debit'), t('credit')], j.rows.map(function (r) { return [r.code + ' ' + r.name, r.debit, r.credit]; }).concat([['', j.debit, j.credit]]), 1));
    } else if (v === 'profit_loss') {
      section(t('income'), j.income, j.names); section(t('expense'), j.expense, j.names);
      out.appendChild(el('h2', t('net_profit') + ': ' + j.net_profit));
    } else if (v === 'balance_sheet') {
      section(t('assets'), j.assets, j.names); section(t('liabilities'), j.liabilities, j.names); section(t('equity'), j.equity, j.names);
    } else if (!j.findings.length) {
      out.appendChild(el('p', t('no_findings')));
    } else {
      out.appendChild(table([t('finding'), t('severity')], j.findings.map(function (f) { return [f.check + ' ' + f.subject, f.severity]; }), 1));
    }
  }
  function load() {
    var token = d.getElementById('token').value;
    if (!token) { say(t('need_token'), true); return; }
    if (!view) view = 'trial_balance';
    d.querySelectorAll('[data-view]').forEach(function (b) { b.setAttribute('aria-pressed', String(b.getAttribute('data-view') === view)); });
    var q = 'api.php?op=' + encodeURIComponent(view);
    var c = d.getElementById('company').value.trim();
    if (c) q += '&company=' + encodeURIComponent(c);
    d.getElementById('filters').hidden = view !== 'entries';
    if (view === 'entries') {
      [['from', 'f-from'], ['to', 'f-to'], ['status', 'f-status'], ['account', 'f-account'], ['text', 'f-text']].forEach(function (p) {
        var v = d.getElementById(p[1]).value.trim();
        if (v) q += '&' + p[0] + '=' + encodeURIComponent(v);
      });
    }
    say(t('loading'), false);
    fetch(q, { headers: { Authorization: 'Bearer ' + token } }).then(function (r) {
      return r.json().then(function (j) { return { ok: r.ok, body: j }; });
    }).then(function (x) {
      if (!x.ok) { say(t('e_' + x.body.error) !== 'e_' + x.body.error ? t('e_' + x.body.error) : (x.body.message || t('e_failed')), true); out.textContent = ''; return; }
      render(view, x.body); say(t('done'), false);
    }).catch(function () { say(t('e_failed'), true); });
  }
  d.getElementById('connect').addEventListener('submit', function (e) { e.preventDefault(); load(); });
  d.getElementById('filters').addEventListener('submit', function (e) { e.preventDefault(); load(); });
  d.querySelectorAll('[data-view]').forEach(function (b) {
    b.addEventListener('click', function () { view = b.getAttribute('data-view'); load(); });
  });
})();
