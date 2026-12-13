<?php
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/evaluaciones.php';
iniciar_sesion();                 // la portada se ve sin cuenta; con sesión muestra en qué va la persona
$u = usuario_actual();
$aviso = $_SESSION['aviso'] ?? '';
unset($_SESSION['aviso']);
$hechos = 0;
$total = 20;
$cantidad = 0;
$ultima = null;
$tira_ultima = [];
if ($u) {
    try {
        $pdo = db();
        if ($en_curso = evaluacion_activa($pdo, $u['id'])) {
            $st = $pdo->prepare('SELECT COUNT(*) FROM respuestas WHERE evaluacion_id = ?');
            $st->execute([$en_curso]);
            $hechos = (int) $st->fetchColumn();
            $st = $pdo->prepare('SELECT COUNT(*) FROM evaluacion_items WHERE evaluacion_id = ?');
            $st->execute([$en_curso]);
            $total = (int) $st->fetchColumn() ?: $total;
        }
        $lista = evaluaciones_finalizadas($pdo, $u['id']);
        $cantidad = count($lista);
        $ultima = $lista ? end($lista) : null;
        $tira_ultima = $ultima ? array_map(fn($f) => (bool) $f['acierto'], respuestas_evaluacion($pdo, (int) $ultima['id'])) : [];
    } catch (Throwable $ex) {
        error_log($ex->getMessage());
    }
}
cabecera('Inicio', false);
$a_medias = $hechos > 0;
$terminada = !$a_medias && $ultima; ?>
<?php if ($aviso): ?><div class="alert alert-success mt-4" role="status"><?= e($aviso) ?></div><?php endif; ?>
<?php if (!$u): ?>
<section class="portada">
  <div class="portada-principal">
    <div class="portada-texto">
      <p class="rotulo">Imágenes y audios · 20 ítems</p>
      <h1>¿Puedes distinguir <em class="palabra-real">lo real</em> de lo generado con <em class="palabra-ia">inteligencia artificial</em>?</h1>
      <p class="lead-p">Descubre qué tan bien reconoces imágenes y audios creados con IA y qué tan seguro estás de tus respuestas. Al final recibes tu resultado con la respuesta correcta de cada ítem.</p>
      <div class="portada-botones">
        <a class="btn btn-primary btn-comenzar" href="login.php">Comenzar el test <?= icono('flecha', 20) ?></a>
        <a class="enlace-flecha" href="crear-cuenta.php">Crear una cuenta</a>
      </div>
      <p class="aparte">10 a 15 minutos · Anónimo y voluntario · Solo para mayores de edad</p>
    </div>

    <figure class="comparador">
      <input type="checkbox" id="pausa-comparador" class="comparador-pausa visually-hidden">
      <div class="comparador-marco pelicula">
        <div class="comparador-ventana">
          <div class="comparador-capa">
            <img src="assets/portada/real.webp" width="640" height="640" alt="Fotografía real de un gato de ojos azules">
            <span class="comparador-rotulo rotulo-real">Fotografía real</span>
          </div>
          <div class="comparador-capa capa-ia">
            <img src="assets/portada/ia.webp" width="640" height="640" alt="Imagen generada con inteligencia artificial: un gato junto a una copa">
            <span class="comparador-rotulo rotulo-ia">Generada con IA</span>
          </div>
        </div>
        <span class="pelicula-marca" aria-hidden="true">▸ 14A</span>
      </div>
      <figcaption><label for="pausa-comparador" class="comparador-boton"><span class="txt-pausar">Pausar animación</span><span class="txt-seguir">Seguir animación</span></label> · Ejemplos de libre uso. No forman parte de la prueba.</figcaption>
    </figure>
  </div>

  <ol class="consiste" aria-label="En qué consiste la prueba">
    <li><span class="num-mono">01</span><h2>Observa</h2><p>10 imágenes. Decide si salieron de una cámara o las creó una inteligencia artificial.</p></li>
    <li><span class="num-mono">02</span><h2>Escucha</h2><p>10 audios. Decide si habla una persona o es una voz generada.</p></li>
    <li><span class="num-mono">03</span><h2>Califica tu seguridad</h2><p>En cada respuesta indicas, del 1 al 5, qué tan seguro estás. Al final ves tu reporte.</p></li>
  </ol>
</section>
<?php else: ?>
<section class="tablero">
  <header class="tablero-cab">
    <p class="rotulo">Tu espacio</p>
    <h1>Hola, <em><?= e($u['usuario']) ?></em>.</h1>
    <p class="lead-p"><?php if ($a_medias): ?>Tienes una prueba a medias. Tu avance está guardado: sigue donde la dejaste.<?php elseif ($terminada): ?>Tu última prueba: <strong><?= (int) $ultima['aciertos'] ?> de <?= (int) $ultima['total'] ?></strong> aciertos. Revisa tu reporte o haz una nueva.<?php else: ?>Todo está listo. Cuando quieras, empieza tu prueba: son 20 ítems seguidos.<?php endif; ?></p>
  </header>

  <div class="tablero-cuerpo">
    <div class="hoja pelicula">
      <div class="hoja-cab">
        <p class="rotulo mb-0"><?= $terminada ? 'Tu última prueba · ítem por ítem' : 'Tu prueba' ?></p>
        <p class="hoja-cuenta"><?php if ($terminada): ?><?= (int) $ultima['aciertos'] ?><span>/<?= (int) $ultima['total'] ?> aciertos</span><?php else: ?><?= $hechos ?><span>/<?= $total ?> respondidos</span><?php endif; ?></p>
      </div>
      <?php
        $n_tira = $terminada ? count($tira_ultima) : $total;
        $desc = $terminada ? 'Resultado de cada ítem de tu última prueba: ' . (int) $ultima['aciertos'] . ' aciertos de ' . (int) $ultima['total']
                           : "Avance: $hechos de $total ítems respondidos";
      ?>
      <div class="tira" role="img" aria-label="<?= e($desc) ?>">
        <?php for ($i = 0; $i < $n_tira; $i++):
          if ($terminada)      { $cl = $tira_ultima[$i] ? 'ok' : 'mal'; }
          elseif ($i < $hechos) { $cl = 'hecho'; }
          elseif ($i === $hechos && $a_medias) { $cl = 'actual'; }
          else                 { $cl = ''; } ?>
          <span class="fotograma <?= $cl ?>"><b><?= sprintf('%02d', $i + 1) ?></b></span>
        <?php endfor; ?>
      </div>
      <?php if ($terminada): ?><p class="hoja-leyenda" aria-hidden="true"><span class="fotograma ok"></span> Acierto <span class="fotograma mal"></span> Error</p><?php endif; ?>
      <div class="portada-botones mb-0">
        <?php if ($terminada): ?>
          <a class="btn btn-primary btn-comenzar" href="resultado.php">Ver mi reporte <?= icono('flecha', 20) ?></a>
          <a class="enlace-flecha" href="test.php">Hacer una nueva prueba</a>
        <?php else: ?>
          <a class="btn btn-primary btn-comenzar" href="test.php"><?= $a_medias ? 'Continuar en el ítem ' . min($hechos + 1, $total) : 'Comenzar el test' ?> <?= icono('flecha', 20) ?></a>
          <?php if (!$a_medias): ?><span class="aparte">Antes del primer ítem verás las instrucciones.</span><?php endif; ?>
        <?php endif; ?>
      </div>
    </div>

    <nav class="indice" aria-label="Tus resultados">
      <p class="rotulo">Tus resultados</p>
      <?php foreach ([['resultado.php', 'Mi reporte', 'La respuesta correcta de cada ítem y cómo te fue según tu seguridad.'],
                      ['historial.php', 'Mi progreso', 'Tus pruebas anteriores y cuánto has mejorado.'],
                      ['resultado.php#guia', 'Guía de verificación', 'Qué hacer cuando dudes de una imagen, un audio o un mensaje.']] as $k => [$url, $tit, $txt]):
        $abierto = $cantidad > 0 || $url === 'historial.php'; ?>
        <?php if ($abierto): ?><a class="indice-fila" href="<?= $url ?>"><?php else: ?><div class="indice-fila bloqueada"><?php endif; ?>
          <span class="num-mono"><?= sprintf('%02d', $k + 1) ?></span>
          <span class="indice-txt"><strong><?= $tit ?></strong><small><?= $abierto ? $txt : 'Se habilita al terminar tu primera prueba.' ?></small></span>
          <?php if ($abierto): ?><?= icono('flecha', 22) ?></a><?php else: ?></div><?php endif; ?>
      <?php endforeach; ?>
    </nav>
  </div>
</section>
<?php endif; ?>
<?php pie();
