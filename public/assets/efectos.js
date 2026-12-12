// Editor de audios: muestra el valor de cada control y aplica los puntos de partida.
(function () {
  var PREAJUSTES = {
    nota:    { nota_voz: true, igualar: true, ruido_tipo: 'ambiente', ruido_nivel: 1 },
    llamada: { corte_bajo: 300, corte_alto: 3400, compresion: 4, igualar: true, ruido_tipo: 'estatica', ruido_nivel: 1 },
    calle:   { ruido_tipo: 'calle', ruido_nivel: 4, agudos: -2, igualar: true },
    sala:    { eco: 3, ruido_tipo: 'ambiente', ruido_nivel: 2, igualar: true }
  };

  function mostrar(form) {
    form.querySelectorAll('input[type=range]').forEach(function (r) {
      var o = form.querySelector('output[data-para="' + r.name + '"]');
      if (o) { o.textContent = r.value + ' ' + r.dataset.unidad; }
    });
  }

  function poner(form, valores) {
    Object.keys(valores).forEach(function (k) {
      var campo = form.elements[k];
      if (!campo) { return; }
      if (campo.type === 'checkbox') { campo.checked = !!valores[k]; } else { campo.value = valores[k]; }
    });
  }

  function alAzar(min, max, paso) {
    return (Math.round((min + Math.random() * (max - min)) / paso) * paso).toFixed(2);
  }

  document.querySelectorAll('.form-efectos').forEach(function (form) {
    form.addEventListener('input', function () { mostrar(form); });
    form.querySelectorAll('[data-preajuste]').forEach(function (boton) {
      boton.addEventListener('click', function () {
        // Cada punto de partida empieza desde los valores neutros.
        form.querySelectorAll('input[type=range]').forEach(function (r) { r.value = r.dataset.neutro; });
        poner(form, { ruido_tipo: '', nota_voz: false, igualar: false });
        if (boton.dataset.preajuste === 'variar') {
          // Cambios pequeños para que dos audios de la misma voz no suenen idénticos.
          poner(form, { tono: alAzar(-0.75, 0.75, 0.25), velocidad: alAzar(0.96, 1.04, 0.01), graves: alAzar(-2, 2, 1),
                        agudos: alAzar(-2, 2, 1), ruido_tipo: 'ambiente', ruido_nivel: 1, igualar: true });
        } else {
          poner(form, PREAJUSTES[boton.dataset.preajuste]);
        }
        mostrar(form);
        form.dispatchEvent(new Event('change'));   // para que se escuche al momento
      });
    });
  });
})();
