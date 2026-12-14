// Video ilustrativo del inicio de sesión (YouTube): automático, sin sonido y en bucle.
// Se carga después de la página para no retrasar el formulario. Si no llega a reproducirse
// (bloqueado, sin conexión o con restricciones), se queda la comparación fija que ya está en el HTML.
(function () {
  var marco = document.querySelector('.video-marco[data-video]');
  if (!marco) return;
  // Se respeta a quien pide menos movimiento o ahorro de datos: no se carga el video.
  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches || (navigator.connection && navigator.connection.saveData)) return;

  var ORIGEN = 'https://www.youtube-nocookie.com';

  function cargar() {
    var id = marco.getAttribute('data-video');
    var video = document.createElement('iframe');
    // Para repetir un solo video, YouTube exige loop=1 junto con playlist=<el mismo id>.
    video.src = ORIGEN + '/embed/' + id + '?autoplay=1&mute=1&loop=1&playlist=' + id +
      '&controls=0&playsinline=1&rel=0&disablekb=1&fs=0&iv_load_policy=3&enablejsapi=1&origin=' + encodeURIComponent(location.origin);
    video.title = 'Video ilustrativo: contenido real y contenido generado con inteligencia artificial';
    video.allow = 'autoplay; encrypted-media';
    video.referrerPolicy = 'strict-origin-when-cross-origin';
    video.tabIndex = -1;
    video.setAttribute('aria-hidden', 'true');

    // El video solo se muestra cuando YouTube avisa que ya se está reproduciendo.
    var aviso = null;
    window.addEventListener('message', function (ev) {
      if (ev.origin !== ORIGEN || ev.source !== video.contentWindow) return;
      var d;
      try { d = JSON.parse(ev.data); } catch (e) { return; }
      if (d.event === 'onError') { marco.classList.remove('reproduciendo'); video.remove(); clearInterval(aviso); return; }
      if (d.info && d.info.playerState === 1) { marco.classList.add('reproduciendo'); clearInterval(aviso); }
    });
    video.addEventListener('load', function () {
      var intentos = 0;
      aviso = setInterval(function () {
        if (++intentos > 40 || !video.contentWindow) { clearInterval(aviso); return; }
        video.contentWindow.postMessage(JSON.stringify({ event: 'listening', id: 'acceso' }), ORIGEN);
      }, 250);
    });
    marco.appendChild(video);
  }

  if (document.readyState === 'complete') { cargar(); }
  else { window.addEventListener('load', cargar); }
})();
