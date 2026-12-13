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
  <span class="etiqueta"><?= icono('ok', 16) ?> Estudio académico · ESPE</span>
  <h1>¿Puedes distinguir lo real de lo generado con inteligencia artificial?</h1>
  <p class="lead-p">Descubre qué tan bien reconoces imágenes y audios creados con IA y qué tan seguro estás de tus respuestas. Al final recibes tu resultado con la respuesta correcta de cada ítem.</p>

  <div class="portada-botones">
    <a class="btn btn-primary btn-comenzar" href="test.php"><?= $en_curso ? 'Continuar la evaluación' : ($cantidad ? 'Nueva evaluación' : 'Comenzar el test') ?> <?= icono('flecha', 20) ?></a>
    <?php if ($cantidad): ?><a class="btn btn-outline-dark btn-lg" href="historial.php"><?= icono('grafico', 18) ?> Mi progreso</a><?php endif; ?>
  </div>
  <p class="aparte justify-content-center"><?= icono('reloj', 16) ?> 10 a 15 min · Anónimo y voluntario</p>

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

  <dl class="cifras">
    <div><dt>20</dt><dd>ítems entre imágenes y audios</dd></div>
    <div><dt>5</dt><dd>niveles de confianza</dd></div>
    <div><dt>1</dt><dd>resultado personal al terminar</dd></div>
  </dl>
  <p class="nota-ejemplo mb-0">Solo para mayores de edad.</p>
</section>
<?php pie();
