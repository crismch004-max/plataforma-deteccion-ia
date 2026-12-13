<?php
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/evaluaciones.php';
$u = requerir_login();
$aviso = $_SESSION['aviso'] ?? '';
unset($_SESSION['aviso']);
$en_curso = null;
$cantidad = 0;
try {
    $pdo = db();
    $en_curso = evaluacion_activa($pdo, $u['id']);
    $st = $pdo->prepare('SELECT COUNT(*) FROM evaluaciones WHERE usuario_id = ? AND finalizada_en IS NOT NULL');
    $st->execute([$u['id']]);
    $cantidad = (int) $st->fetchColumn();
} catch (Throwable $ex) {
    error_log($ex->getMessage());
}
cabecera('Inicio', false); ?>
<section class="portada">
  <?php if ($aviso): ?><div class="alert alert-success" role="status"><?= e($aviso) ?></div><?php endif; ?>
  <div class="portada-principal">
  <div class="portada-texto">
  <h1>¿Puedes distinguir <span class="palabra-real">lo real</span> de lo generado con <span class="palabra-ia">inteligencia artificial</span>?</h1>
  <p class="lead-p">Descubre qué tan bien reconoces imágenes y audios creados con IA y qué tan seguro estás de tus respuestas. Al final recibes tu resultado con la respuesta correcta de cada ítem.</p>

  <div class="portada-botones">
    <a class="btn btn-primary btn-comenzar" href="test.php"><?= $en_curso ? 'Continuar la evaluación' : ($cantidad ? 'Nueva evaluación' : 'Comenzar el test') ?> <?= icono('flecha', 20) ?></a>
    <?php if ($cantidad): ?><a class="btn btn-outline-dark btn-lg" href="historial.php"><?= icono('grafico', 18) ?> Mi progreso</a><?php endif; ?>
  </div>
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
