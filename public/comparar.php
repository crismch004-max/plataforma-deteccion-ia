<?php
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/test.php';
require __DIR__ . '/inc/evaluaciones.php';

$u = requerir_login();
try {
    $pdo = db();
    $todas = evaluaciones_finalizadas($pdo, $u['id']);
    $por_id = [];
    foreach ($todas as $ev) { $por_id[(int) $ev['id']] = $ev; }
    $a = $por_id[(int) ($_GET['a'] ?? 0)] ?? null;
    $b = $por_id[(int) ($_GET['b'] ?? 0)] ?? null;
    if (!$a || !$b || (int) $a['id'] === (int) $b['id']) { header('Location: historial.php'); exit; }
    if ($a['num'] > $b['num']) { [$a, $b] = [$b, $a]; }
    $filasA = respuestas_evaluacion($pdo, (int) $a['id']);
    $filasB = respuestas_evaluacion($pdo, (int) $b['id']);
} catch (Throwable $ex) {
    error_log($ex->getMessage());
    header('Location: historial.php'); exit;
}

$mA = metricas($filasA);
$mB = metricas($filasB);
$filas = comparar_metricas($mA, $mB);
$items = comparar_items($filasA, $filasB);
$delta = $mB['total']['pct'] - $mA['total']['pct'];
$est = estado_cambio($delta);
$mejoraron = array_values(array_filter($filas, fn($f) => $f['estado'] === 'mejoro'));
$igual = array_values(array_filter($filas, fn($f) => $f['estado'] === 'igual'));
$empeoraron = array_values(array_filter($filas, fn($f) => $f['estado'] === 'empeoro'));
$pendientes = puntos_a_trabajar($mB);
$veredicto = [
    'mejoro' => 'Mejoraste tu desempeño',
    'empeoro' => 'Tu desempeño bajó',
    'igual' => 'Sin cambio claro en tu desempeño',
][$est];

function fila_item(array $par): void {
    $f = $par['ahora'];
    $es_img = $f['tipo'] === 'imagen';
    $es_ia = $f['etiqueta'] === 'ia'; ?>
  <article class="cmp-item<?= $es_img ? '' : ' cmp-audio' ?>">
    <div class="cmp-media">
      <?php if ($es_img): ?>
        <img src="<?= e(miniatura($f['archivo'])) ?>" alt="Imagen <?= e($f['codigo']) ?>" width="96" height="96" loading="lazy" decoding="async">
      <?php else: ?>
        <audio controls preload="none" src="<?= e(ruta_item($f['archivo'])) ?>" aria-label="Audio <?= e($f['codigo']) ?>"></audio>
      <?php endif; ?>
    </div>
    <div class="cmp-datos">
      <strong><?= $es_img ? 'Imagen' : 'Audio' ?> · <?= $es_ia ? 'Generada con IA' : 'Real' ?></strong>
      <span class="d-block small">Antes respondiste: <?= e(etiqueta_texto($par['antes']['respuesta'])) ?> (<?= $par['antes']['acierto'] ? 'acierto' : 'error' ?>) · Ahora: <?= e(etiqueta_texto($f['respuesta'])) ?> (<?= $f['acierto'] ? 'acierto' : 'error' ?>)</span>
      <?php if ($es_ia && !empty($f['pista'])): ?><span class="d-block small mt-1"><strong>Pista:</strong> <?= e($f['pista']) ?></span><?php endif; ?>
    </div>
  </article>
<?php }

cabecera('Comparar evaluaciones', false); ?>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-3">
  <div>
    <h1 class="h2 mb-1">Comparación de evaluaciones</h1>
    <span class="nota-ejemplo">Evaluación <?= (int) $a['num'] ?> (<?= e(fecha_larga($a['fecha'])) ?>) frente a la evaluación <?= (int) $b['num'] ?> (<?= e(fecha_larga($b['fecha'])) ?>)</span>
  </div>
  <div class="d-flex flex-wrap gap-2">
    <a class="btn btn-outline-dark" href="resultado.php?id=<?= (int) $a['id'] ?>">Reporte <?= (int) $a['num'] ?></a>
    <a class="btn btn-outline-dark" href="resultado.php?id=<?= (int) $b['id'] ?>">Reporte <?= (int) $b['num'] ?></a>
    <a class="btn btn-primary" href="historial.php">Volver a mi progreso</a>
  </div>
</div>

<div class="progreso-banner progreso-<?= $est ?>" role="status">
  <span class="progreso-ico"><?= icono(icono_cambio($est), 24) ?></span>
  <div class="flex-grow-1">
    <strong class="fs-5"><?= e($veredicto) ?>: <?= e(texto_delta($delta)) ?></strong>
    <span class="d-block small">De <?= (int) $a['aciertos'] ?>/<?= (int) $a['total'] ?> aciertos (<?= $mA['total']['pct'] ?> %) a <?= (int) $b['aciertos'] ?>/<?= (int) $b['total'] ?> (<?= $mB['total']['pct'] ?> %). Con estas pruebas, solo una diferencia de <?= (int) ceil(umbral_cambio((int) $a['total'], (int) $b['total'])) ?> puntos o más se distingue del azar.</span>
  </div>
</div>

<div class="tarjeta mb-3">
  <p class="tarjeta-titulo">Comparación por aspecto</p>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <caption>Resultado de cada aspecto en las dos evaluaciones</caption>
    <thead><tr><th scope="col">Aspecto</th><th scope="col">Eval. <?= (int) $a['num'] ?></th><th scope="col">Eval. <?= (int) $b['num'] ?></th><th scope="col" class="cmp-col-barra">Progreso</th><th scope="col">Cambio</th></tr></thead>
    <tbody>
    <?php foreach ($filas as $f): $cuenta = !empty($f['cuenta']); ?>
      <tr>
        <th scope="row" class="fw-semibold"><?= e($f['nombre']) ?></th>
        <td><?= $f['antes'] ?><?= $cuenta ? '' : ' %' ?></td>
        <td><strong><?= $f['despues'] ?><?= $cuenta ? '' : ' %' ?></strong></td>
        <td class="cmp-col-barra" aria-hidden="true">
          <?php if (!$cuenta): ?>
            <div class="cmp-barra"><span class="cmp-antes" style="width:<?= $f['antes'] ?>%"></span><span class="cmp-despues cmp-<?= $f['estado'] ?>" style="width:<?= $f['despues'] ?>%"></span></div>
          <?php endif; ?>
        </td>
        <td><span class="delta delta-<?= $f['estado'] ?>"><?= icono(icono_cambio($f['estado']), 14) ?> <?= etiqueta_cambio($f['estado']) ?> (<?= e($f['texto']) ?>)</span></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
</div>

<div class="row g-3 mb-3">
  <div class="col-lg-4"><div class="tarjeta h-100 tarjeta-mejora">
    <p class="tarjeta-titulo"><?= icono('subir', 16) ?> Lo que mejoró</p>
    <ul class="lista-ok">
      <?php foreach ($mejoraron as $f): ?><li><?= icono('ok', 18) ?> <?= e($f['nombre']) ?>: <?= $f['antes'] ?><?= empty($f['cuenta']) ? ' %' : '' ?> → <?= $f['despues'] ?><?= empty($f['cuenta']) ? ' %' : '' ?></li><?php endforeach; ?>
      <?php if ($items['corregidos']): ?><li><?= icono('ok', 18) ?> Corregiste <?= count($items['corregidos']) ?> ítem<?= count($items['corregidos']) === 1 ? '' : 's' ?> que antes fallabas.</li><?php endif; ?>
      <?php if (!$mejoraron && !$items['corregidos']): ?><li class="text-muted">Todavía no hay mejoras claras en esta comparación.</li><?php endif; ?>
    </ul>
  </div></div>
  <div class="col-lg-4"><div class="tarjeta h-100">
    <p class="tarjeta-titulo"><?= icono('igual', 16) ?> Sin cambio claro</p>
    <ul class="lista-ok lista-neutra">
      <?php foreach ($igual as $f): ?><li><?= icono('ok', 18) ?> <?= e($f['nombre']) ?>: <?= $f['despues'] ?><?= empty($f['cuenta']) ? ' %' : '' ?></li><?php endforeach; ?>
      <?php if (!$igual): ?><li class="text-muted">Todos los aspectos cambiaron.</li><?php endif; ?>
    </ul>
    <p class="nota-ejemplo mb-0"><?= count($items['mantenidos']) ?> ítem<?= count($items['mantenidos']) === 1 ? '' : 's' ?> acertado<?= count($items['mantenidos']) === 1 ? '' : 's' ?> en ambas evaluaciones.</p>
  </div></div>
  <div class="col-lg-4"><div class="tarjeta h-100 <?= $empeoraron || $pendientes || $items['persistentes'] ? 'tarjeta-alerta' : '' ?>">
    <p class="tarjeta-titulo"><?= icono('alerta', 16) ?> Aún necesitas trabajar</p>
    <ul class="lista-ok lista-pendiente">
      <?php foreach ($empeoraron as $f): ?><li><?= icono('bajar', 18) ?> <?= e($f['nombre']) ?> bajó: <?= $f['antes'] ?><?= empty($f['cuenta']) ? ' %' : '' ?> → <?= $f['despues'] ?><?= empty($f['cuenta']) ? ' %' : '' ?></li><?php endforeach; ?>
      <?php foreach ($pendientes as $t): ?><li><?= icono('alerta', 18) ?> <?= e($t) ?></li><?php endforeach; ?>
      <?php if ($items['persistentes']): ?><li><?= icono('no', 18) ?> Sigues fallando <?= count($items['persistentes']) ?> ítem<?= count($items['persistentes']) === 1 ? '' : 's' ?> en ambas evaluaciones.</li><?php endif; ?>
      <?php if (!$empeoraron && !$pendientes && !$items['persistentes']): ?><li><?= icono('ok', 18) ?> No hay puntos débiles destacados. Sigue verificando la fuente antes de confiar.</li><?php endif; ?>
    </ul>
  </div></div>
</div>

<div class="row g-3 mb-3">
  <?php foreach ([['persistentes', 'Errores que persisten', 'Fallaste estos ítems en las dos evaluaciones.'], ['nuevos', 'Nuevos errores', 'Los acertaste antes y ahora los fallaste.'], ['corregidos', 'Errores corregidos', 'Los fallaste antes y ahora los acertaste.']] as [$k, $titulo, $desc]): ?>
  <div class="col-lg-4"><div class="tarjeta h-100">
    <p class="tarjeta-titulo"><?= $titulo ?> <span class="pildora"><?= count($items[$k]) ?></span></p>
    <p class="nota-ejemplo"><?= $desc ?></p>
    <?php foreach ($items[$k] as $par) { fila_item($par); } ?>
    <?php if (!$items[$k]): ?><p class="mb-0 text-muted">Ninguno.</p><?php endif; ?>
  </div></div>
  <?php endforeach; ?>
</div>

<p class="nota-ejemplo">Cada evaluación toma una muestra aleatoria del banco de ítems, por lo que algunos ítems pueden repetirse y recordarlos podría influir en la mejora. Con pocos ítems, un solo acierto cambia varios puntos: toma estos resultados como una referencia.</p>
<?php pie();
