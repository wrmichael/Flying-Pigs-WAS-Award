// Flying Pigs WAS Award - small helpers.
// The Conf checkbox in each log row submits its own form when
// changed; delete and apply already confirm inline in the HTML.
// Tabs (WAS Award / DX Award / Yearly WAS Awards) and their sub-tabs (Logbook /
// Map / ADIF Import / Export, inside each award) and the
// display theme live here too. The theme is a class on <body>
// and is remembered in localStorage, so it applies on the
// logbook, login and admin pages.
(function () {
  'use strict';

  // Uppercase callsign / SPC fields as they are typed.
  document.querySelectorAll('input[name="callsign"], input[name="spc"]').forEach(function (el) {
    el.addEventListener('input', function () { el.value = el.value.toUpperCase(); });
  });

  // ---- Tabs (WAS Award / DX Award / Yearly WAS Awards) ----
  // Top-level: one panel visible at a time, WAS Award by
  // default (the server also sets the active tab from
  // ?tab=, so a POST redirect lands on the right tab).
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

  // ---- Sub-tabs (Logbook / Map / ADIF Import / Export) ----
  // Inside each award tab. The same sub-tab kind is active in
  // both awards (the server also sets it from ?subtab=, so a
  // POST redirect lands on the right sub-tab). Clicking a
  // sub-tab button switches that sub-tab in both awards; only
  // the visible award tab matters.
  var subtabBtns = document.querySelectorAll('.subtab-btn');
  var subtabPanels = document.querySelectorAll('.subtab-panel');
  if (subtabBtns.length && subtabPanels.length) {
    subtabBtns.forEach(function (btn) {
      btn.addEventListener('click', function () {
        var kind = btn.getAttribute('data-subtab');
        subtabBtns.forEach(function (b) {
          var on = b.getAttribute('data-subtab') === kind;
          b.classList.toggle('active', on);
          b.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        subtabPanels.forEach(function (p) {
          p.hidden = (p.getAttribute('data-subtab') !== kind);
        });
      });
    });
  }

  // ---- Display theme ----
  // Nine themes: Light, Dark, Vice Sty, Titanic, Marconi, Tesla,
  // Spark Gap, PigPen, Brass Pounder. The picker is a <select>
  // in the account bar above the tabs, so it is reachable
  // from either award (and from the login page).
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
