(function () {
  var d = document;
  var h = d.documentElement;
  function meta(n) { var e = d.querySelector('meta[name="' + n + '"]'); return e ? e.getAttribute('content') : ''; }
  var themeKey = meta('cm:theme-key') || 'oab-theme';
  var t = 'dark';
  try {
    t = localStorage.getItem(themeKey);
    if (t !== 'light' && t !== 'dark') t = matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark';
  } catch (e) { t = 'dark'; }
  h.classList.remove('dark', 'light');
  h.classList.add(t);
  var c = d.querySelector('meta[name="theme-color"]');
  if (c) c.setAttribute('content', t === 'light' ? '#9aa3b0' : '#0b0d10');
})();
