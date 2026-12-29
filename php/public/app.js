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
      var et = table([t('date'), t('key'), t('memo'), t('f_status'), t('debit'), t('credit')], j.entries.map(function (e) {
        return [e.date, e.key, e.memo, (e.status === 'draft' ? t('s_draft') : t('s_posted')) + (e.reversed ? ' (' + t('reversed') + ')' : ''), e.debit, e.credit];
      }), 4);
      et.querySelector('thead tr').appendChild(el('th', t('actions')));
      Array.prototype.forEach.call(et.querySelectorAll('tbody tr'), function (tr, i) {
        var e = j.entries[i];
        var td = el('td');
        if (e.status === 'draft') {
          td.appendChild(actionBtn(t('post'), function () { writeCall({ op: 'post_draft', id: e.id }); }));
          td.appendChild(actionBtn(t('discard'), function () { writeCall({ op: 'discard_draft', id: e.id }); }));
        } else if (!e.reversed) {
          td.appendChild(actionBtn(t('reverse'), function () { openReverse(e.id); }));
          td.appendChild(actionBtn(t('amend'), function () { openForm(e.id); }));
        }
        tr.appendChild(td);
      });
      out.appendChild(et);
      out.appendChild(el('p', t('total') + ': ' + j.total));
    } else if (v === 'trial_balance') {
      out.appendChild(table([t('account'), t('debit'), t('credit')], j.rows.map(function (r) { return [r.code + ' ' + r.name, r.debit, r.credit]; }).concat([['', j.debit, j.credit]]), 1));
    } else if (v === 'profit_loss') {
      section(t('income'), j.income, j.names); section(t('expense'), j.expense, j.names);
      out.appendChild(el('h2', t('net_profit') + ': ' + j.net_profit));
    } else if (v === 'balance_sheet') {
      section(t('assets'), j.assets, j.names); section(t('liabilities'), j.liabilities, j.names); section(t('equity'), j.equity, j.names);
    } else if (v === 'export') {
      renderExport(j);
    } else if (j.healthy) {
      out.appendChild(el('p', j.summary, 'light-green'));
      out.appendChild(el('p', t('no_findings')));
    } else {
      out.appendChild(el('p', j.summary, 'light-' + j.light));
      j.checks.forEach(function (c) {
        var box = el('section', undefined, 'advice advice-' + c.light);
        box.appendChild(el('h3', t('light_' + c.light) + ': ' + c.title + ' (' + c.count + (c.amount ? ', ' + c.amount : '') + ')'));
        [['what', t('a_what')], ['why', t('a_why')], ['impact', t('a_impact')], ['how', t('a_how')]].forEach(function (p) {
          var line = el('p'); line.appendChild(el('strong', p[1] + ': ')); line.appendChild(d.createTextNode(c[p[0]])); box.appendChild(line);
        });
        box.appendChild(el('p', t('a_fix') + ': ' + c.fix.label));
        if (c.subjects.length) box.appendChild(el('p', t('a_where') + ': ' + c.subjects.join(', ')));
        out.appendChild(box);
      });
    }
  }
  // ---- export: three formats, shown and downloadable; nothing is sent anywhere ----
  function download(name, mime, text) {
    var a = el('a', name, 'btn'); a.href = URL.createObjectURL(new Blob([text], { type: mime })); a.download = name;
    return a;
  }
  function renderExport(j) {
    out.appendChild(el('h2', t('v_export')));
    var bar = el('p');
    if (j.format === 'json') {
      var js = JSON.stringify(j.document, null, 2);
      bar.appendChild(download('ledger.json', 'application/json', js)); out.appendChild(bar); out.appendChild(el('pre', js));
    } else if (j.format === 'csv') {
      Object.keys(j.files).forEach(function (k) { bar.appendChild(download(k + '.csv', 'text/csv', j.files[k])); });
      out.appendChild(bar);
      Object.keys(j.files).forEach(function (k) { out.appendChild(el('h3', k + '.csv')); out.appendChild(el('pre', j.files[k])); });
    } else {
      bar.appendChild(download('ledger.txt', 'text/plain', j.text)); out.appendChild(bar); out.appendChild(el('pre', j.text));
    }
  }
  function load() {
    var token = d.getElementById('token').value;
    if (!token) { say(t('need_token'), true); return; }
    if (!view) view = 'trial_balance';
    d.querySelectorAll('[data-view]').forEach(function (b) { b.setAttribute('aria-pressed', String(b.getAttribute('data-view') === view)); });
    var q = 'api.php?op=' + encodeURIComponent(view === 'health' ? 'advice' : view);
    if (view === 'health') q += '&lang=' + lang;
    if (view === 'export') q += '&format=' + encodeURIComponent(d.getElementById('x-format').value);
    var c = d.getElementById('company').value.trim();
    if (c) q += '&company=' + encodeURIComponent(c);
    d.getElementById('filters').hidden = view !== 'entries';
    d.getElementById('export-form').hidden = view !== 'export';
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
  d.getElementById('export-form').addEventListener('submit', function (e) { e.preventDefault(); load(); });
  d.querySelectorAll('[data-view]').forEach(function (b) {
    b.addEventListener('click', function () { view = b.getAttribute('data-view'); load(); });
  });

  // ---- write side: a separate token, kept in memory only; drafts first, posting is a person's click ----
  var target = null;
  function actionBtn(label, fn) { var b = el('button', label, 'btn'); b.type = 'button'; b.addEventListener('click', fn); return b; }
  function writeToken() { return d.getElementById('w-token').value || d.getElementById('w-token2').value; }
  function writeCall(body, after) {
    var tok = writeToken();
    if (!tok) { say(t('need_write_token'), true); return; }
    var c = d.getElementById('company').value.trim();
    if (c) body.company = c;
    say(t('loading'), false);
    fetch('write.php', { method: 'POST', headers: { Authorization: 'Bearer ' + tok, 'Content-Type': 'application/json' }, body: JSON.stringify(body) }).then(function (r) {
      return r.json().then(function (j) { return { ok: r.ok, body: j }; });
    }).then(function (x) {
      if (!x.ok) { say(t('e_' + x.body.error) !== 'e_' + x.body.error ? t('e_' + x.body.error) : (x.body.message || t('e_failed')), true); return; }
      say(t('saved'), false);
      if (after) after();
      if (view === 'entries') load();
    }).catch(function () { say(t('e_failed'), true); });
  }
  // exact decimal to millionths with integers (never a float)
  function micro(s) {
    s = String(s || '').trim();
    if (s === '') return 0n;
    var m = /^(\d+)(?:\.(\d{1,6}))?$/.exec(s);
    if (!m) return null;
    return BigInt(m[1]) * 1000000n + BigInt((m[2] || '').padEnd(6, '0'));
  }
  function fmt(n) {
    var neg = n < 0n; if (neg) n = -n;
    var w = (n / 1000000n).toString(), f = (n % 1000000n).toString().padStart(6, '0').replace(/0+$/, '');
    return (neg ? '-' : '') + w + (f ? '.' + f : '');
  }
  function checkBalance() {
    var dr = 0n, cr = 0n, ok = true;
    Array.prototype.forEach.call(d.querySelectorAll('#e-lines .app-line'), function (row) {
      var a = micro(row.children[1].value), b = micro(row.children[2].value);
      if (a === null || b === null) { ok = false; return; }
      dr += a; cr += b;
    });
    var p = d.getElementById('e-balance');
    if (!ok) { p.textContent = t('e_bad_amount'); p.className = 'app-status err'; return false; }
    var bal = dr === cr && dr > 0n;
    p.textContent = bal ? t('balanced') : t('difference') + ': ' + fmt(dr - cr);
    p.className = 'app-status' + (bal ? '' : ' err');
    return bal;
  }
  function addLine() {
    var row = el('div', undefined, 'app-line');
    var a = el('input'); a.type = 'text'; a.setAttribute('aria-label', t('account_id')); a.placeholder = t('account_id'); a.autocomplete = 'off';
    var dr = el('input'); dr.type = 'text'; dr.setAttribute('inputmode', 'decimal'); dr.setAttribute('aria-label', t('debit')); dr.placeholder = t('debit');
    var cr = el('input'); cr.type = 'text'; cr.setAttribute('inputmode', 'decimal'); cr.setAttribute('aria-label', t('credit')); cr.placeholder = t('credit');
    dr.addEventListener('input', checkBalance); cr.addEventListener('input', checkBalance);
    row.appendChild(a); row.appendChild(dr); row.appendChild(cr);
    d.getElementById('e-lines').appendChild(row);
  }
  function openForm(amendId) {
    target = amendId || null;
    d.getElementById('reverse-form').hidden = true;
    d.getElementById('e-lines').textContent = '';
    addLine(); addLine();
    d.getElementById('ef-title').textContent = amendId ? t('ef_amend') : t('ef_new');
    d.getElementById('e-reason').hidden = !amendId; d.getElementById('e-reason-l').hidden = !amendId;
    d.getElementById('e-save').textContent = amendId ? t('amend') : t('save_draft');
    d.getElementById('entry-form').hidden = false;
    checkBalance();
  }
  var revId = null;
  function openReverse(id) { revId = id; d.getElementById('entry-form').hidden = true; d.getElementById('reverse-form').hidden = false; }
  d.getElementById('new-entry').addEventListener('click', function () { openForm(null); });
  d.getElementById('add-line').addEventListener('click', addLine);
  d.getElementById('e-cancel').addEventListener('click', function () { d.getElementById('entry-form').hidden = true; });
  d.getElementById('r-cancel').addEventListener('click', function () { d.getElementById('reverse-form').hidden = true; });
  d.getElementById('entry-form').addEventListener('submit', function (e) {
    e.preventDefault();
    if (!checkBalance()) return;
    var lines = [];
    Array.prototype.forEach.call(d.querySelectorAll('#e-lines .app-line'), function (row) {
      if (row.children[0].value.trim() === '') return;
      lines.push({ account: row.children[0].value.trim(), debit: row.children[1].value.trim() || '0', credit: row.children[2].value.trim() || '0' });
    });
    var entry = { date: d.getElementById('e-date').value, memo: d.getElementById('e-memo').value, lines: lines };
    var body = target ? { op: 'amend', id: target, reason: d.getElementById('e-reason').value, entry: entry } : { op: 'save_draft', entry: entry };
    writeCall(body, function () { d.getElementById('entry-form').hidden = true; });
  });
  d.getElementById('reverse-form').addEventListener('submit', function (e) {
    e.preventDefault();
    writeCall({ op: 'reverse', id: revId, reason: d.getElementById('r-reason').value }, function () { d.getElementById('reverse-form').hidden = true; });
  });

  // ---- import: always a dry run first; applying is a second, deliberate click ----
  function importBody(dry) {
    var text = d.getElementById('i-text').value, fmt = d.getElementById('i-format').value;
    if (text.trim() === '') { say(t('i_empty'), true); return null; }
    try {
      var data = JSON.parse(text);
      return fmt === 'csv' ? { op: 'import', files: data, dry_run: dry } : { op: 'import', document: data, dry_run: dry };
    } catch (e) { say(t('i_bad_json'), true); return null; }
  }
  function showReport(r) {
    out.textContent = '';
    out.appendChild(el('h2', r.dry_run ? t('i_dry_title') : t('i_done_title')));
    var rows = [];
    ['accounts', 'journals'].forEach(function (g) {
      Object.keys(r.report[g] || {}).forEach(function (k) {
        var v = r.report[g][k]; rows.push([g === 'accounts' ? t('account') : t('entry'), k, typeof v === 'string' ? v : JSON.stringify(v)]);
      });
    });
    out.appendChild(rows.length ? table([t('kind'), t('key'), t('result')], rows, 99) : el('p', t('i_nothing')));
  }
  function importCall(dry) {
    var body = importBody(dry); if (!body) return;
    var tok = writeToken() || d.getElementById('i-token').value;
    if (!tok) { say(t('need_write_token'), true); return; }
    var c = d.getElementById('company').value.trim(); if (c) body.company = c;
    say(t('loading'), false);
    fetch('write.php', { method: 'POST', headers: { Authorization: 'Bearer ' + tok, 'Content-Type': 'application/json' }, body: JSON.stringify(body) }).then(function (r) {
      return r.json().then(function (j) { return { ok: r.ok, body: j }; });
    }).then(function (x) {
      if (!x.ok) { say(t('e_' + x.body.error) !== 'e_' + x.body.error ? t('e_' + x.body.error) : (x.body.message || t('e_failed')), true); return; }
      showReport(x.body); say(dry ? t('i_dry_note') : t('saved'), false);
    }).catch(function () { say(t('e_failed'), true); });
  }
  d.getElementById('print-btn').addEventListener('click', function () { window.print(); });
  d.getElementById('open-import').addEventListener('click', function () { d.getElementById('import-form').hidden = false; });
  d.getElementById('i-cancel').addEventListener('click', function () { d.getElementById('import-form').hidden = true; });
  d.getElementById('import-form').addEventListener('submit', function (e) { e.preventDefault(); importCall(true); });
  d.getElementById('i-apply').addEventListener('click', function () { importCall(false); });
  d.getElementById('i-file').addEventListener('change', function (e) {
    var f = e.target.files[0]; if (!f) return;
    var rd = new FileReader(); rd.onload = function () { d.getElementById('i-text').value = String(rd.result); }; rd.readAsText(f);
  });
})();
