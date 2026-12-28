(function () {
  var d = document;
  var h = d.documentElement;
  var key = (d.querySelector('meta[name="cm:theme-key"]') || {}).content || 'oab-theme';
  var btn = d.getElementById('theme-btn');
  if (btn) {
    btn.setAttribute('aria-pressed', String(h.classList.contains('light')));
    btn.addEventListener('click', function () {
      var mode = h.classList.contains('light') ? 'dark' : 'light';
      h.classList.remove('dark', 'light');
      h.classList.add(mode);
      try { localStorage.setItem(key, mode); } catch (e) { /* storage may be blocked */ }
      btn.setAttribute('aria-pressed', String(mode === 'light'));
      var m = d.querySelector('meta[name="theme-color"]');
      if (m) m.setAttribute('content', mode === 'light' ? '#9aa3b0' : '#0b0d10');
    });
  }
  d.querySelectorAll('[data-copy]').forEach(function (b) {
    b.addEventListener('click', function () {
      var src = d.getElementById(b.getAttribute('data-copy'));
      if (!src) return;
      var text = src.textContent;
      var done = function () { var old = b.textContent; b.textContent = 'Copied'; setTimeout(function () { b.textContent = old; }, 1600); };
      if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(text).then(done, function () { fallback(text, done); });
      else fallback(text, done);
    });
  });
  function fallback(text, done) {
    var ta = d.createElement('textarea');
    ta.value = text; ta.setAttribute('readonly', ''); ta.style.position = 'fixed'; ta.style.opacity = '0';
    d.body.appendChild(ta); ta.select();
    try { d.execCommand('copy'); done(); } catch (e) { /* nothing to do */ }
    d.body.removeChild(ta);
  }
})();
