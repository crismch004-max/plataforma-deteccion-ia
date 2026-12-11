<?php
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/evaluaciones.php';
require __DIR__ . '/inc/graficos.php';
require __DIR__ . '/inc/test.php';

$u = requerir_login();
$evals = [];
$en_curso = null;
$error = '';
try {
    $pdo = db();
    $evals = evaluaciones_finalizadas($pdo, $u['id']);
    if ($id = evaluacion_activa($pdo, $u['id'])) {
        $st = $pdo->prepare('SELECT COUNT(*) FROM respuestas WHERE evaluacion_id = ?');
        $st->execute([$id]);
        $en_curso = ['id' => $id, 'hechos' => (int) $st->fetchColumn()];
        $en_curso['total'] = count(orden_items($pdo, $id));
    }
} catch (Throwable $ex) {
    error_log($ex->getMessage());
    $error = 'No se pudo cargar tu historial en este momento. Intenta de nuevo en unos minutos.';
}

$n = count($evals);
$ultima = $n ? $evals[$n - 1] : null;
$previa = $n > 1 ? $evals[$n - 2] : null;
$primera = $n ? $evals[0] : null;
$mejor = null;
foreach ($evals as $ev) { if (!$mejor || $ev['pct'] >= $mejor['pct']) { $mejor = $ev; } }
$delta_ultima = $previa ? $ultima['pct'] - $previa['pct'] : 0;
$delta_total = $n > 1 ? $ultima['pct'] - $primera['pct'] : 0;

$grupos = [];
foreach (array_reverse($evals) as $ev) { $grupos[$ev['fecha']->format('Y-m-d')][] = $ev; }
$anteriores = [];
foreach ($evals as $i => $ev) { $anteriores[(int) $ev['id']] = $i > 0 ? $evals[$i - 1] : null; }

cabecera('Mi progreso', false); ?>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-3">
  <div>
    <h1 class="h2 mb-1">Mi progreso</h1>
    <span class="nota-ejemplo">Usuario <strong><?= e($u['usuario']) ?></strong> (ID <?= (int) $u['id'] ?>) · <?= $n ?> evaluación<?= $n === 1 ? '' : 'es' ?> completada<?= $n === 1 ? '' : 's' ?></span>
  </div>
  <a class="btn btn-primary" href="test.php"><?= $en_curso ? 'Continuar la evaluación' : 'Nueva evaluación' ?> <?= icono('flecha', 18) ?></a>
</div>

<?php if ($error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>

<?php if ($en_curso): ?>
<div class="progreso-banner progreso-igual" role="status">
  <span class="progreso-ico"><?= icono('reloj', 22) ?></span>
  <div class="flex-grow-1"><strong>Tienes una evaluación en curso</strong>
    <span class="d-block small">Llevas <?= $en_curso['hechos'] ?> de <?= $en_curso['total'] ?> ítems. Puedes continuar cuando quieras.</span></div>
  <a class="btn btn-outline-dark" href="test.php">Continuar</a>
</div>
<?php endif; ?>

<?php if (!$n && !$error): ?>
<div class="tarjeta text-center py-5">
  <p class="gran mb-2"><?= icono('grafico', 40) ?></p>
  <h2 class="h4">Aún no tienes evaluaciones completadas</h2>
  <p class="nota-ejemplo mb-3">Cuando termines tu primera evaluación, aquí verás tu resultado, y con las siguientes podrás comprobar cuánto mejoras.</p>
  <div><a class="btn btn-primary" href="test.php">Comenzar el test <?= icono('flecha', 18) ?></a></div>
</div>
<?php elseif ($n): ?>

<div class="row g-3 mb-3">
  <div class="col-sm-6 col-lg-3"><div class="tarjeta h-100">
    <p class="tarjeta-titulo">Última evaluación</p>
    <div class="gran"><?= (int) $ultima['aciertos'] ?><span> /<?= (int) $ultima['total'] ?></span></div>
    <?php if ($previa): $est = estado_cambio($delta_ultima); ?>
      <span class="delta delta-<?= $est ?>"><?= icono(icono_cambio($est), 14) ?> <?= etiqueta_cambio($est) ?> (<?= e(texto_delta($delta_ultima)) ?>)</span>
    <?php else: ?><span class="pildora"><?= $ultima['pct'] ?> % de aciertos</span><?php endif; ?>
  </div></div>
  <div class="col-sm-6 col-lg-3"><div class="tarjeta h-100">
    <p class="tarjeta-titulo">Mejor resultado</p>
    <div class="gran"><?= (int) $mejor['aciertos'] ?><span> /<?= (int) $mejor['total'] ?></span></div>
    <span class="pildora">Evaluación <?= (int) $mejor['num'] ?> · <?= $mejor['pct'] ?> %</span>
  </div></div>
  <div class="col-sm-6 col-lg-3"><div class="tarjeta h-100">
    <p class="tarjeta-titulo">Evolución desde la primera</p>
    <?php if ($n > 1): $est = estado_cambio($delta_total); ?>
      <div class="gran delta-texto-<?= $est ?>"><?= e(texto_delta($delta_total)) ?></div>
      <span class="delta delta-<?= $est ?>"><?= icono(icono_cambio($est), 14) ?> De <?= $primera['pct'] ?> % a <?= $ultima['pct'] ?> %</span>
    <?php else: ?>
      <div class="gran">—</div>
      <span class="nota-ejemplo">Haz otra evaluación para medir tu avance.</span>
    <?php endif; ?>
  </div></div>
  <div class="col-sm-6 col-lg-3"><div class="tarjeta h-100">
    <p class="tarjeta-titulo">Promedio de aciertos</p>
    <?php $prom = (int) round(array_sum(array_column($evals, 'pct')) / $n); ?>
    <div class="gran"><?= $prom ?><span> %</span></div>
    <div class="calib-barra" aria-hidden="true"><span style="width:<?= $prom ?>%"></span></div>
  </div></div>
</div>

<div class="tarjeta mb-3">
  <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
    <div>
      <p class="tarjeta-titulo mb-1">Evolución de tus aciertos</p>
      <p class="nota-ejemplo mb-2">Porcentaje de aciertos en cada evaluación<?= $n > 12 ? ' (últimas 12)' : '' ?>.</p>
    </div>
    <ul class="leyenda" aria-label="Leyenda del gráfico">
      <li><span class="leyenda-marca serie-total"></span> Total</li>
      <li><span class="leyenda-marca serie-imagen"></span> Imágenes</li>
      <li><span class="leyenda-marca serie-audio"></span> Audios</li>
    </ul>
  </div>
  <?= grafico_evolucion($evals) ?>
  <?php if ($n === 1): ?><p class="nota-ejemplo mt-2 mb-0">Con una sola evaluación aún no hay una línea de evolución.</p><?php endif; ?>
</div>

<?php if ($n > 1): ?>
<div class="tarjeta mb-3">
  <p class="tarjeta-titulo">Comparar dos evaluaciones</p>
  <form method="get" action="comparar.php" class="row g-2 align-items-end" id="form-comparar">
    <div class="col-md-5"><label class="form-label fw-semibold" for="cmp-a">Evaluación inicial</label>
      <select class="form-select" id="cmp-a" name="a">
        <?php foreach ($evals as $ev): ?><option value="<?= (int) $ev['id'] ?>"<?= $previa && (int) $ev['id'] === (int) $previa['id'] ? ' selected' : '' ?>>Evaluación <?= (int) $ev['num'] ?> · <?= e(fecha_corta($ev['fecha'])) ?> · <?= $ev['pct'] ?> %</option><?php endforeach; ?>
      </select></div>
    <div class="col-md-5"><label class="form-label fw-semibold" for="cmp-b">Evaluación a comparar</label>
      <select class="form-select" id="cmp-b" name="b">
        <?php foreach ($evals as $ev): ?><option value="<?= (int) $ev['id'] ?>"<?= (int) $ev['id'] === (int) $ultima['id'] ? ' selected' : '' ?>>Evaluación <?= (int) $ev['num'] ?> · <?= e(fecha_corta($ev['fecha'])) ?> · <?= $ev['pct'] ?> %</option><?php endforeach; ?>
      </select></div>
    <div class="col-md-2"><button class="btn btn-primary w-100" type="submit">Comparar</button></div>
  </form>
</div>
<?php endif; ?>

<div class="tarjeta mb-4">
  <p class="tarjeta-titulo">Historial de evaluaciones</p>
  <?php foreach ($grupos as $dia => $lista): ?>
    <section class="hist-grupo" aria-labelledby="dia-<?= e($dia) ?>">
      <h2 class="hist-fecha" id="dia-<?= e($dia) ?>"><?= e(fecha_larga($lista[0]['fecha'])) ?></h2>
      <?php foreach ($lista as $ev): $prev = $anteriores[(int) $ev['id']]; ?>
        <article class="hist-item">
          <div class="hist-num"><span class="hist-num-valor"><?= (int) $ev['num'] ?></span><span class="small">Eval.</span></div>
          <div class="hist-cuerpo">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
              <strong><?= (int) $ev['aciertos'] ?>/<?= (int) $ev['total'] ?> aciertos · <?= $ev['pct'] ?> %</strong>
              <?php if ($prev): $d = $ev['pct'] - $prev['pct']; $est = estado_cambio($d); ?>
                <span class="delta delta-<?= $est ?>"><?= icono(icono_cambio($est), 14) ?> <?= etiqueta_cambio($est) ?> (<?= e(texto_delta($d)) ?>)</span>
              <?php else: ?><span class="pildora">Primera evaluación</span><?php endif; ?>
              <span class="nota-ejemplo"><?= e($ev['fecha']->format('H:i')) ?></span>
            </div>
            <div class="hist-barras">
              <span><?= icono('imagen', 14) ?> Imágenes <?= (int) $ev['aciertos_imagen'] ?>/<?= (int) $ev['total_imagen'] ?></span>
              <span class="calib-barra" aria-hidden="true"><span style="width:<?= $ev['pct_imagen'] ?>%"></span></span>
              <span><?= icono('mic', 14) ?> Audios <?= (int) $ev['aciertos_audio'] ?>/<?= (int) $ev['total_audio'] ?></span>
              <span class="calib-barra" aria-hidden="true"><span style="width:<?= $ev['pct_audio'] ?>%"></span></span>
            </div>
          </div>
          <div class="hist-acciones">
            <a class="btn btn-outline-dark" href="resultado.php?id=<?= (int) $ev['id'] ?>">Ver reporte</a>
            <?php if ($prev): ?><a class="btn btn-outline-dark" href="comparar.php?a=<?= (int) $prev['id'] ?>&amp;b=<?= (int) $ev['id'] ?>">Comparar con la anterior</a><?php endif; ?>
          </div>
        </article>
      <?php endforeach; ?>
    </section>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<?php pie();
