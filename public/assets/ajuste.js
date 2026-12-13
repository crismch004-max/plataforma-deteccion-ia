// Barras de volumen y duración de la vista previa (admin_analisis.php). No guarda nada: solo prepara el «Después».
document.querySelectorAll('.ajuste').forEach(function (caja) {
  var db = caja.querySelector('.ajuste-db'), max = caja.querySelector('.ajuste-max');
  var casilla = caja.querySelector('input[type=checkbox]'), texto = caja.querySelector('.ajuste-cambios');
  var audio = caja.querySelector('.ajuste-despues'), boton = caja.querySelector('.ajuste-preparar'), pedido = 0;

  function mostrar() {
    db.parentNode.querySelector('output').textContent = (db.value > 0 ? '+' : '') + db.value + ' dB';
    max.parentNode.querySelector('output').textContent = max.value === max.max ? 'sin recortar' : max.value + ' s';
    caja.querySelector('.ajuste-fuerte').hidden = db.value - caja.dataset.recomendado < 6;
  }

  function preparar() {
    var url = 'admin_analisis.php?ajustado=' + caja.dataset.id + '&db=' + db.value + '&max=' + max.value, n = ++pedido;
    boton.hidden = true;
    audio.hidden = false;
    audio.pause();
    audio.removeAttribute('src');
    audio.load();
    texto.textContent = 'Preparando…';
    fetch(url + '&info=1', { credentials: 'same-origin' })
      .then(function (r) { if (!r.ok) throw new Error(); return r.json(); })
      .then(function (j) {
        if (n !== pedido) return;   // ya se movió otra vez la barra
        texto.textContent = j.cambios.join(' · ') || 'Sin cambios: mueve una barra';
        casilla.disabled = !j.cambios.length;
        casilla.checked = j.cambios.length > 0;
        caja.querySelector('.ajuste-pausa').hidden = !j.sin_pausa;
        audio.src = url;
        audio.load();
        document.getElementById('guardar-ajustes').disabled = !document.querySelector('.ajuste input[type=checkbox]:checked');
      })
      .catch(function () { if (n === pedido) texto.textContent = 'No se pudo preparar. Recarga la página.'; });
  }

  [db, max].forEach(function (barra) {
    barra.addEventListener('input', mostrar);
    barra.addEventListener('change', preparar);
  });
  casilla.addEventListener('change', function () {
    document.getElementById('guardar-ajustes').disabled = !document.querySelector('.ajuste input[type=checkbox]:checked');
  });
  boton.addEventListener('click', preparar);
  mostrar();
  if (caja.dataset.auto) preparar();   // con un solo audio no hace falta pedirlo
});
