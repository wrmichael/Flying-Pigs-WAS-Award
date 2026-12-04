// Flying Pigs WAS Award - small helpers.
// The Conf checkbox in each log row submits its own form when
// changed; delete and apply already confirm inline in the HTML.
// Tabs (Map & Summary / ADIF Import / Export) and the display
// theme (Light / Dark / Vice Sty) live here too. The theme is a
// class on <body> and is remembered in localStorage, so it
// applies on the logbook, login and admin pages.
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
  var THEMES = ['light', 'dark', 'vice'];
  var stored = null;
  try { stored = localStorage.getItem('fpwas-theme'); } catch (e) { stored = null; }
  if (THEMES.indexOf(stored) === -1) { stored = 'light'; }

  function applyTheme(name) {
    document.body.classList.remove('theme-light', 'theme-dark', 'theme-vice');
    document.body.classList.add('theme-' + name);
    document.querySelectorAll('input[name="theme"]').forEach(function (r) {
      r.checked = (r.value === name);
    });
  }
  applyTheme(stored);

  document.querySelectorAll('input[name="theme"]').forEach(function (r) {
    r.addEventListener('change', function () {
      if (THEMES.indexOf(r.value) === -1) { return; }
      applyTheme(r.value);
      try { localStorage.setItem('fpwas-theme', r.value); } catch (e) { /* private mode */ }
    });
  });
})();
