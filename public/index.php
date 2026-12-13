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
    } catch (Throwable $ex) {
        error_log($ex->getMessage());
    }
}
cabecera('Inicio', false); ?>
<section class="portada">
  <?php if ($aviso): ?><div class="alert alert-success" role="status"><?= e($aviso) ?></div><?php endif; ?>
  <div class="portada-principal">
  <div class="portada-texto">
  <h1>¿Puedes distinguir <span class="palabra-real">lo real</span> de lo generado con <span class="palabra-ia">inteligencia artificial</span>?</h1>
  <p class="lead-p">Descubre qué tan bien reconoces imágenes y audios creados con IA y qué tan seguro estás de tus respuestas. Al final recibes tu resultado con la respuesta correcta de cada ítem.</p>

  <?php if (!$u): ?>
  <div class="portada-botones">
    <a class="btn btn-primary btn-comenzar" href="login.php">Comenzar el test <?= icono('flecha', 20) ?></a>
    <a class="btn btn-outline-dark btn-lg" href="crear-cuenta.php">Registrarse</a>
  </div>
  <?php else: ?>
  <div class="estado">
    <?php if ($hechos > 0): ?>
      <h2>Tienes un test a medias</h2>
      <p>Vas en el ítem <?= min($hechos + 1, $total) ?> de <?= $total ?>. Tu avance está guardado.</p>
    <?php elseif ($ultima): ?>
      <h2>Tu último resultado: <?= (int) $ultima['aciertos'] ?> de <?= (int) $ultima['total'] ?></h2>
      <p><?= $cantidad === 1 ? 'Completaste 1 evaluación.' : "Completaste $cantidad evaluaciones." ?> Puedes revisar tu reporte o hacer otra.</p>
    <?php else: ?>
      <h2>Aún no has empezado</h2>
      <p>Son 20 ítems seguidos. Antes de comenzar verás las instrucciones.</p>
    <?php endif; ?>
    <div class="portada-botones">
      <?php if ($hechos === 0 && $ultima): ?>
        <a class="btn btn-primary btn-comenzar" href="resultado.php">Ver mi reporte <?= icono('flecha', 20) ?></a>
        <a class="btn btn-outline-dark btn-lg" href="test.php">Nueva evaluación</a>
      <?php else: ?>
        <a class="btn btn-primary btn-comenzar" href="test.php"><?= $hechos > 0 ? 'Continuar el test' : 'Comenzar el test' ?> <?= icono('flecha', 20) ?></a>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>
  <p class="aparte"><?= icono('reloj', 16) ?> 10 a 15 min · Anónimo y voluntario</p>
  <p class="nota-ejemplo mb-0">Solo para mayores de edad.</p>
  </div>

  <figure class="comparador">
    <input type="checkbox" id="pausa-comparador" class="comparador-pausa visually-hidden">
    <div class="comparador-marco">
      <div class="comparador-capa">
        <img src="assets/portada/real.webp" width="640" height="640" alt="Fotografía real de un gato de ojos azules">
        <span class="comparador-rotulo rotulo-real"><?= icono('camara', 16) ?> Fotografía real</span>
      </div>
      <div class="comparador-capa capa-ia">
        <img src="assets/portada/ia.webp" width="640" height="640" alt="Imagen generada con inteligencia artificial: un gato junto a una copa">
        <span class="comparador-rotulo rotulo-ia"><?= icono('ia', 16) ?> Generada con IA</span>
      </div>
    </div>
    <label for="pausa-comparador" class="comparador-boton"><span class="txt-pausar">Pausar animación</span><span class="txt-seguir">Seguir animación</span></label>
    <figcaption>Ejemplos de libre uso. No forman parte de la prueba.</figcaption>
  </figure>
  </div>

  <ul class="consiste" aria-label="En qué consiste la prueba">
    <li>
      <div class="consiste-dibujo" aria-hidden="true"><?= icono('imagen', 44) ?></div>
      <h2>10 imágenes</h2>
      <p>Decide si cada una salió de una cámara o la creó una inteligencia artificial.</p>
    </li>
    <li>
      <div class="consiste-dibujo onda" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div>
      <h2>10 audios</h2>
      <p>Escucha y decide si habla una persona o es una voz generada.</p>
    </li>
    <li>
      <div class="consiste-dibujo niveles" aria-hidden="true"><i>1</i><i>2</i><i>3</i><i>4</i><i>5</i></div>
      <h2>Tu seguridad</h2>
      <p>En cada respuesta indicas qué tan seguro estás, en 5 niveles.</p>
    </li>
  </ul>
</section>
<?php pie();
