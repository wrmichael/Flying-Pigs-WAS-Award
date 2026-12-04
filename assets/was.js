// Flying Pigs WAS Award - small helpers.
// The Conf checkbox in each log row submits its own form when
// changed; delete and apply already confirm inline in the HTML.
// Tabs (Map & Summary / DX Award / ADIF Import / Export) and the
// display theme live here too. The theme is a class on <body>
// and is remembered in localStorage, so it applies on the
// logbook, login and admin pages.
(function () {
  'use strict';

  // Uppercase callsign / SPC fields as they are typed.
  document.querySelectorAll('input[name="callsign"], input[name="spc"]').forEach(function (el) {
    el.addEventListener('input', function () { el.value = el.value.toUpperCase(); });
  });

  // ---- Tabs (bottom of the logbook page) ----
  var tabBtns = document.querySelectorAll('.tab-btn');
  var tabPanels = document.querySelectorAll('.tab-panel');
  if (tabBtns.length && tabPanels.length) {
    tabBtns.forEach(function (btn) {
      btn.addEventListener('click', function () {
        var target = btn.getAttribute('data-tab');
        tabBtns.forEach(function (b) {
          var on = b === btn;
          b.classList.toggle('active', on);
          b.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        tabPanels.forEach(function (p) {
          p.hidden = (p.id !== target);
        });
      });
    });
  }

  // ---- Display theme ----
  // Nine themes: Light, Dark, Vice Sty, Titanic, Marconi, Tesla,
  // Spark Gap, PigPen, Brass Pounder. The picker is a <select>
  // in the ADIF Import / Export tab.
  var THEMES = ['light', 'dark', 'vice', 'titanic', 'marconi', 'tesla', 'spark', 'pigpen', 'brass'];
  var stored = null;
  try { stored = localStorage.getItem('fpwas-theme'); } catch (e) { stored = null; }
  if (THEMES.indexOf(stored) === -1) { stored = 'light'; }

  function applyTheme(name) {
    THEMES.forEach(function (t) {
      document.body.classList.remove('theme-' + t);
    });
    document.body.classList.add('theme-' + name);
    var sel = document.getElementById('theme-select');
    if (sel) { sel.value = name; }
  }
  applyTheme(stored);

  var sel = document.getElementById('theme-select');
  if (sel) {
    sel.addEventListener('change', function () {
      if (THEMES.indexOf(sel.value) === -1) { return; }
      applyTheme(sel.value);
      try { localStorage.setItem('fpwas-theme', sel.value); } catch (e) { /* private mode */ }
    });
  }
})();
