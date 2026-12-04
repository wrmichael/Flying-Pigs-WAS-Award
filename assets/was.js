// Flying Pigs WAS Award - small helpers.
// The Conf checkbox in each log row submits its own form when
// changed; delete and apply already confirm inline in the HTML.
(function () {
  'use strict';
  // Uppercase callsign / SPC fields as they are typed.
  document.querySelectorAll('input[name="callsign"], input[name="spc"]').forEach(function (el) {
    el.addEventListener('input', function () { el.value = el.value.toUpperCase(); });
  });
})();
