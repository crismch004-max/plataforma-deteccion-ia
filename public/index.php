<?php require __DIR__ . '/inc/sesion.php'; sesion_participante(); require __DIR__ . '/inc/layout.php'; cabecera('Inicio', false); ?>
<section class="portada row align-items-center g-4 g-lg-5 py-lg-4">
  <div class="col-lg-6">
    <span class="etiqueta"><?= icono('ok', 16) ?> Estudio académico · ESPE</span>
    <h1>¿Puedes distinguir lo real de lo generado con inteligencia artificial?</h1>
    <p class="lead-p">Descubre qué tan bien reconoces imágenes y audios creados con IA y qué tan seguro estás de tus respuestas. Al final recibes tu resultado con la respuesta correcta de cada ítem.</p>
    <div class="d-flex flex-wrap align-items-center gap-3 mb-4">
      <a class="btn btn-primary btn-lg" href="ingresar.php?modo=crear">Comenzar el test <?= icono('flecha', 18) ?></a>
      <span class="aparte"><?= icono('reloj', 16) ?> 10 a 15 min · Voluntario y sin datos personales</span>
    </div>
    <p>¿Ya participaste antes? <a href="ingresar.php">Iniciar sesión</a></p>
    <dl class="cifras">
      <div><dt>20</dt><dd>ítems entre imágenes y audios</dd></div>
      <div><dt>5</dt><dd>niveles de confianza</dd></div>
      <div><dt>1</dt><dd>resultado personal al terminar</dd></div>
    </dl>
    <p class="nota-ejemplo mb-0">Solo para mayores de edad.</p>
  </div>
  <div class="col-lg-6" aria-hidden="true">
    <div class="maqueta">
      <div class="d-flex justify-content-between align-items-center mb-2"><strong>Ítem 7 de 20</strong><span class="pildora"><?= icono('imagen', 14) ?> Imagen</span></div>
      <div class="progress mb-3"><div class="progress-bar" style="width:35%"></div></div>
      <div class="maqueta-img"><span class="pildora-blanca">Imagen del ítem</span></div>
      <div class="d-flex gap-2 mt-3"><span class="maqueta-op">Real</span><span class="maqueta-op activa">Generada con IA</span></div>
    </div>
  </div>
</section>
<?php pie();
