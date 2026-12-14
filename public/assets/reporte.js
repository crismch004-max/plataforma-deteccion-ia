// Reporte: pestañas por tipo de contenido y revisión de un ítem a la vez. Sin JavaScript todo queda visible en una lista.
(function () {
  function pestanas(lista) { return Array.prototype.slice.call(lista.querySelectorAll('[role=tab]')); }

  function elegir(tab) {
    pestanas(tab.parentNode).forEach(function (t) {
      var activa = t === tab, panel = document.getElementById(t.getAttribute('aria-controls'));
      t.setAttribute('aria-selected', activa);
      t.tabIndex = activa ? 0 : -1;
      panel.hidden = !activa;
      if (!activa) { panel.querySelectorAll('audio').forEach(function (a) { a.pause(); }); }
    });
  }

  document.querySelectorAll('[role=tablist]').forEach(function (lista) {
    var tabs = pestanas(lista);
    if (!tabs.length) { return; }
    lista.hidden = false;
    elegir(tabs[0]);
    lista.addEventListener('click', function (ev) {
      var t = ev.target.closest('[role=tab]');
      if (t) { elegir(t); }
    });
    lista.addEventListener('keydown', function (ev) {          // flechas izquierda y derecha
      var paso = ev.key === 'ArrowRight' ? 1 : (ev.key === 'ArrowLeft' ? -1 : 0);
      var i = tabs.indexOf(ev.target);
      if (!paso || i < 0) { return; }
      var t = tabs[(i + paso + tabs.length) % tabs.length];
      elegir(t); t.focus(); ev.preventDefault();
    });
  });

  document.querySelectorAll('.pasos-item').forEach(function (caja) {
    var tabs = pestanas(caja.parentNode.querySelector('.selector-item'));
    caja.hidden = tabs.length < 2;
    caja.addEventListener('click', function (ev) {
      var b = ev.target.closest('[data-paso]');
      if (!b) { return; }
      var i = tabs.findIndex(function (t) { return t.getAttribute('aria-selected') === 'true'; });
      elegir(tabs[(i + Number(b.dataset.paso) + tabs.length) % tabs.length]);
    });
  });

  // «Ver» u «Oír» en la tabla abre ese mismo ítem en la revisión.
  document.querySelectorAll('[data-ver]').forEach(function (b) {
    b.hidden = false;
    b.addEventListener('click', function () {
      elegir(document.getElementById('tab-rev-' + b.dataset.tipo));
      var t = document.getElementById('tab-item-' + b.dataset.ver);
      elegir(t);
      document.getElementById('revision').scrollIntoView();
      t.focus({ preventScroll: true });
    });
  });

  // Solo suena un audio a la vez.
  document.addEventListener('play', function (ev) {
    document.querySelectorAll('audio').forEach(function (a) { if (a !== ev.target) { a.pause(); } });
  }, true);
})();
