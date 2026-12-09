(function () {
  var dialogo = document.getElementById('modal-consentimiento');
  var enlace = document.getElementById('abrir-consentimiento');
  var campo = document.getElementById('consentimiento');
  var cuerpo = document.getElementById('consent-cuerpo');
  var casilla = document.getElementById('consent-check');
  var confirmar = document.getElementById('consent-confirmar');
  var pista = document.getElementById('consent-pista');
  var estado = document.getElementById('consent-estado');
  var error = document.getElementById('consent-error');
  var bloque = document.getElementById('consent-bloque');
  var form = document.getElementById('form-cuenta');
  if (!dialogo || typeof dialogo.showModal !== 'function') return;

  var aceptado = campo.value === '1';
  var leido = aceptado;

  function actualizar() {
    casilla.disabled = !leido;
    confirmar.disabled = !(leido && casilla.checked);
    pista.textContent = aceptado
      ? 'Ya aceptaste el consentimiento. Puedes volver a leerlo.'
      : leido
        ? 'Has llegado al final. Marca la casilla y confirma tu aceptación.'
        : 'Desplázate hasta el final del texto para poder aceptar.';
  }

  function revisarLectura() {
    if (cuerpo.scrollHeight - cuerpo.scrollTop - cuerpo.clientHeight <= 4) {
      leido = true;
      actualizar();
    }
  }

  function mostrarAceptacion() {
    campo.value = aceptado ? '1' : '';
    estado.hidden = !aceptado;
    if (aceptado) {
      error.hidden = true;
      bloque.classList.remove('consent-error');
    }
  }

  enlace.addEventListener('click', function (ev) {
    ev.preventDefault();
    casilla.checked = aceptado;
    dialogo.showModal();
    if (!aceptado) cuerpo.scrollTop = 0;
    actualizar();
    revisarLectura();
  });

  cuerpo.addEventListener('scroll', revisarLectura);
  casilla.addEventListener('change', actualizar);

  confirmar.addEventListener('click', function () {
    aceptado = true;
    mostrarAceptacion();
    dialogo.close();
  });

  document.getElementById('consent-cancelar').addEventListener('click', function () { dialogo.close(); });
  document.getElementById('consent-cerrar').addEventListener('click', function () { dialogo.close(); });
  dialogo.addEventListener('click', function (ev) { if (ev.target === dialogo) dialogo.close(); });
  dialogo.addEventListener('close', function () {
    casilla.checked = aceptado;
    actualizar();
    enlace.focus();
  });

  form.addEventListener('submit', function (ev) {
    if (aceptado) return;
    ev.preventDefault();
    ev.stopImmediatePropagation();
    error.hidden = false;
    bloque.classList.add('consent-error');
    enlace.focus();
  });

  mostrarAceptacion();
  actualizar();
})();
