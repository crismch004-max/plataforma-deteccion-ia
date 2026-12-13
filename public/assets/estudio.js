// Creación de audios sin recargar: cada cambio se envía al servidor y se escucha al momento.
(function () {
  var raiz = document.getElementById('estudio');
  if (!raiz) { return; }
  var generar = document.getElementById('form-generar'), efectos = document.getElementById('form-efectos');
  var porId = function (id) { return document.getElementById(id); };
  var original = porId('audio-original'), modificado = porId('audio-modificado'), final = porId('audio-final');
  var csrf = generar.elements.csrf.value;
  var actual = JSON.parse(raiz.dataset.estado || 'null');
  var ultima = actual ? firma() : '';   // combinación que ya se escuchó (para no gastar caracteres dos veces)
  var ocupado = false, pendiente = null, espera = null, esperaEf = null;

  function datos(form) {
    var d = new FormData(form);
    d.set('ajax', '1');
    d.set('csrf', csrf);
    return d;
  }

  function firma() {
    var d = new FormData(generar);
    d.delete('csrf'); d.delete('accion');
    return new URLSearchParams(d).toString();
  }

  function enviar(d) {
    return fetch('admin_banco_audios.php', { method: 'POST', body: d, credentials: 'same-origin' })
      .then(function (r) { return r.json().catch(function () { throw new Error('La sesión expiró o el servidor no respondió. Recarga la página.'); }); })
      .then(function (j) { if (!j.ok) { throw new Error(j.error); } return j.audio; });
  }

  function aviso(id, texto, error) {
    var el = porId(id);
    if (!el) { return; }
    el.textContent = texto;
    el.className = 'small mt-1' + (error ? ' text-danger' : ' text-muted');
  }

  function sonar(a) { var p = a.play(); if (p && p.catch) { p.catch(function () {}); } }

  function poner(a, url) {
    if (url) { a.src = url; a.hidden = false; } else { a.removeAttribute('src'); a.load(); }
  }

  function pintar(e) {
    actual = e;
    raiz.querySelectorAll('.paso-siguiente').forEach(function (p) { p.hidden = false; });
    if (original.getAttribute('src') !== e.original) { poner(original, e.original); }
    if (modificado) {
      porId('caja-modificado').hidden = !e.modificado;
      poner(modificado, e.modificado);
      porId('resumen').textContent = e.resumen;
    }
    poner(final, e.modificado || e.original);
    porId('nota-final').textContent = e.modificado ? ' (con tus cambios)' : '';
    porId('detalle-final').textContent = e.ajustes;
    porId('id-borrador').value = e.id;
    if (e.origen) {   // copia de un audio del banco: se recuerda aunque luego se cambie la voz
      porId('aviso-copia').hidden = false;
      porId('caja-retirar').hidden = false;
      porId('codigo-origen').textContent = porId('codigo-retirar').textContent = e.origen_codigo;
      porId('retirar_origen').value = e.origen;
      porId('retirar_origen').checked = true;
    }
    history.replaceState(null, '', 'admin_banco_audios.php?abrir=' + e.id);
  }

  function hayCambiosDeSonido() {
    if (!efectos) { return false; }
    var f = efectos.elements;
    if (f.nota_voz.checked || f.igualar.checked || (f.ruido_tipo.value && +f.ruido_nivel.value > 0)) { return true; }
    return Array.prototype.some.call(efectos.querySelectorAll('input[type=range]'), function (r) {
      return r.name !== 'ruido_nivel' && +r.value !== +r.dataset.neutro;
    });
  }

  function bloquear(si) {
    ocupado = si;
    porId('boton-escuchar').disabled = si;
    porId('form-guardar').querySelectorAll('button').forEach(function (b) { b.disabled = si; });
  }

  function siguiente() {
    bloquear(false);
    var p = pendiente;
    pendiente = null;
    if (p) { p(); }
  }

  // Pasos 1 y 2: voz nueva desde el proveedor (gasta caracteres).
  function generarAudio() {
    if (ocupado) { pendiente = generarAudio; return; }
    if (!generar.elements.textos.value.trim() || !generar.elements.voz.value) { return; }
    var f = firma();
    if (f === ultima) { sonar(actual && actual.modificado ? modificado : original); return; }
    var d = datos(generar);
    d.set('accion', 'generar_uno');
    d.set('anterior', actual ? actual.id : '');
    bloquear(true);
    aviso('estado-generar', 'Generando la voz…');
    enviar(d).then(function (e) {
      ultima = f;
      pintar(e);
      aviso('estado-generar', 'Listo (' + e.caracteres + ' caracteres).');
      if (hayCambiosDeSonido()) {   // vuelve a aplicar los ajustes de sonido a la voz nueva
        return enviarEfectos('previsualizar').then(function () { sonar(modificado); });
      }
      sonar(original);
    }).catch(function (err) { aviso('estado-generar', err.message, true); }).then(siguiente);
  }

  // Paso 3: ajustes con FFmpeg sobre el original (gratis).
  function enviarEfectos(accion) {
    var d = datos(efectos);
    d.set('accion', accion);
    d.set('borrador', actual.id);
    return enviar(d).then(pintar);
  }

  function aplicarSonido(accion) {
    if (!actual) { return; }
    if (ocupado) { pendiente = function () { aplicarSonido(accion); }; return; }
    bloquear(true);
    aviso('estado-editar', 'Aplicando cambios…');
    enviarEfectos(accion).then(function () {
      aviso('estado-editar', '');
      sonar(actual.modificado ? modificado : original);
    }).catch(function (err) { aviso('estado-editar', err.message, true); }).then(siguiente);
  }

  function programar(ms) {
    clearTimeout(espera);
    if (porId('auto').checked) { espera = setTimeout(generarAudio, ms); }
  }

  generar.addEventListener('submit', function (ev) { ev.preventDefault(); clearTimeout(espera); generarAudio(); });
  generar.addEventListener('change', function (ev) {
    var n = ev.target.name;
    if (!n) { return; }                       // el interruptor "al instante"
    if (n === 'textos' && !actual) { return; }   // la primera vez se espera a que se elija la voz o se pulse Escuchar
    programar(700);
  });

  if (efectos) {
    efectos.addEventListener('submit', function (ev) { ev.preventDefault(); });
    efectos.addEventListener('change', function () {
      clearTimeout(esperaEf);
      esperaEf = setTimeout(function () { aplicarSonido('previsualizar'); }, 300);
    });
    porId('restaurar').addEventListener('click', function () {
      clearTimeout(esperaEf);
      efectos.querySelectorAll('input[type=range]').forEach(function (r) { r.value = r.dataset.neutro; });
      efectos.elements.ruido_tipo.value = '';
      efectos.elements.nota_voz.checked = false;
      efectos.elements.igualar.checked = false;
      efectos.dispatchEvent(new Event('input'));
      aplicarSonido('restaurar');
    });
  }

  porId('form-guardar').addEventListener('submit', function () { clearTimeout(espera); clearTimeout(esperaEf); });
})();
