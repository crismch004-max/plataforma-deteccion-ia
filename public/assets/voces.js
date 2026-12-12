// Generación de audios: ficha de la voz elegida y controles de interpretación según el modelo.
(function () {
  var form = document.getElementById('form-generar');
  if (!form) { return; }
  var voz = form.elements.voz, idioma = form.elements.idioma, modelo = form.elements.modelo;
  var caja = document.getElementById('interpretacion');
  if (!modelo || !caja) { return; }   // ElevenLabs sin configurar

  function valores() {
    caja.querySelectorAll('input[type=range]').forEach(function (r) {
      caja.querySelector('output[for="' + r.id + '"]').textContent = r.value;
    });
  }

  function actualizar() {
    var o = voz.options[voz.selectedIndex];
    var esEL = !!o && o.value.indexOf('el_') === 0;
    var m = modelo.value;
    caja.hidden = !esEL;
    caja.disabled = !esEL;
    // Cada modelo admite parámetros distintos.
    form.elements.velocidad.disabled = esEL && m === 'eleven_v4';
    form.elements.tono.disabled = esEL;
    form.elements.estilo.disabled = m !== 'eleven_multilingual_v2';
    form.elements.forma.disabled = m === 'eleven_multilingual_v2';
    document.getElementById('aviso-modelo').textContent = m === 'eleven_multilingual_v2'
      ? 'Este modelo no entiende emociones: el botón solo cambia la estabilidad y la velocidad.'
      : 'La emoción se escribe como etiqueta al inicio del texto y ajusta la estabilidad' + (m === 'eleven_v4' ? '.' : ' y la velocidad.');

    var ficha = document.getElementById('voz-ficha'), muestra = document.getElementById('voz-muestra');
    ficha.hidden = !esEL;
    if (!esEL) { return; }
    document.getElementById('voz-estado').textContent = o.dataset.estado;
    document.getElementById('voz-info').textContent = o.dataset.info;
    muestra.hidden = !o.dataset.muestra;
    if (o.dataset.muestra && muestra.getAttribute('src') !== o.dataset.muestra) { muestra.setAttribute('src', o.dataset.muestra); }
  }

  caja.addEventListener('input', valores);
  caja.querySelectorAll('input[name=emocion]').forEach(function (b) {
    b.addEventListener('change', function () {
      form.elements.estabilidad.value = b.dataset.estabilidad;
      form.elements.velocidad.value = b.dataset.velocidad;
      valores();
    });
  });
  voz.addEventListener('change', actualizar);
  idioma.addEventListener('change', actualizar);
  modelo.addEventListener('change', actualizar);
  valores();
  actualizar();
})();
