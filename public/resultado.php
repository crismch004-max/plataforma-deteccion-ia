<?php
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/test.php';
require __DIR__ . '/inc/evaluaciones.php';
require __DIR__ . '/inc/analitica.php';

$u = requerir_login();
$todas = [];
$ev = null;
$pedida = (int) ($_GET['id'] ?? 0);
try {
    $pdo = db();
    $todas = evaluaciones_finalizadas($pdo, $u['id']);
    foreach ($todas as $cand) {
        if ($pedida ? (int) $cand['id'] === $pedida : true) { $ev = $cand; }
    }
    $filas = $ev ? respuestas_evaluacion($pdo, (int) $ev['id']) : [];
} catch (Throwable $ex) {
    error_log($ex->getMessage()); $filas = [];
}
// La retroalimentación solo se muestra cuando terminó todo el test.
if (!$ev) { header('Location: ' . ($pedida ? 'historial.php' : 'test.php')); exit; }

// Utilidad percibida: una respuesta por evaluación.
$con_utilidad = false;
try { $con_utilidad = hay_utilidad($pdo); } catch (Throwable $ex) { error_log($ex->getMessage()); }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $valor = filter_var($_POST['utilidad'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);
    if ($con_utilidad && $valor !== false && csrf_valido()) {
        $pdo->prepare('UPDATE evaluaciones SET utilidad = ? WHERE id = ? AND usuario_id = ? AND utilidad IS NULL')
            ->execute([$valor, (int) $ev['id'], $u['id']]);
    }
    header('Location: resultado.php?id=' . (int) $ev['id'] . '#utilidad'); exit;
}
// Después de una respuesta recién creada la columna, la fila leída antes aún no la trae.
$utilidad = $ev['utilidad'] ?? null;
$total = count($filas);
$anterior = null;
foreach ($todas as $cand) { if ((int) $cand['num'] === (int) $ev['num'] - 1) { $anterior = $cand; } }

// Pista y marca de cada ítem. Se consultan aparte: si las columnas aún no existen, el resultado sigue funcionando.
$extra = [];
try {
    foreach ($pdo->query('SELECT * FROM items') as $r) { $extra[(int) $r['id']] = $r; }
} catch (Throwable $ex) { error_log($ex->getMessage()); }

$aciertos = 0; $por = ['imagen' => [0, 0], 'audio' => [0, 0]];
foreach ($filas as $f) {
    $por[$f['tipo']][1]++;
    if ($f['acierto']) { $aciertos++; $por[$f['tipo']][0]++; }
}

// Calibración: cuánto acertó la persona según su nivel de confianza (1 a 5).
$nombres_conf = [1 => 'Nada seguro', 2 => 'Poco seguro', 3 => 'Medianamente seguro', 4 => 'Bastante seguro', 5 => 'Totalmente seguro'];
$cal = array_fill(1, 5, [0, 0]);               // nivel => [aciertos, respuestas]
foreach ($filas as $f) {
    $c = (int) $f['confianza'];
    if ($c >= 1 && $c <= 5) { $cal[$c][1]++; if ($f['acierto']) { $cal[$c][0]++; } }
}
$alta_n = $cal[4][1] + $cal[5][1];  $alta_ok = $cal[4][0] + $cal[5][0];
$baja_n = $cal[1][1] + $cal[2][1] + $cal[3][1];  $baja_ok = $cal[1][0] + $cal[2][0] + $cal[3][0];
$sobreconfianza = $alta_n - $alta_ok;          // muy seguro y equivocado
$lectura = '';
if ($alta_n > 0 && $baja_n > 0) {
    $pa = $alta_ok / $alta_n; $pb = $baja_ok / $baja_n;
    if ($pa >= $pb + 0.15)      { $lectura = 'Tu confianza fue una buena guía: acertaste más cuando estabas más seguro.'; }
    elseif ($pa <= $pb - 0.15)  { $lectura = 'Tu confianza no fue una buena guía: acertaste menos cuando estabas más seguro. Conviene desconfiar de la primera impresión.'; }
    else                        { $lectura = 'Tu confianza no marcó una diferencia clara: acertaste casi igual estando muy seguro que con dudas.'; }
} elseif ($alta_n === 0) { $lectura = 'Casi siempre respondiste con dudas o con poca seguridad.'; }
else { $lectura = 'Casi siempre respondiste con mucha seguridad.'; }
$pct_total = $total ? (int) round($aciertos / $total * 100) : 0;

// d′, desglose por subtipo, puntaje esperado y nivel de riesgo. Si algo falla, el reporte básico se muestra igual.
$m = metricas($filas);
$dp = d_prima($m['ia']['ok'], $m['ia']['n'], $m['real']['ok'], $m['real']['n']);
$esperado = $riesgo = null;
try {
    $datos = dataset($pdo, true);
    $propias = array_values(array_filter($datos, fn($f) => (int) $f['evaluacion_id'] === (int) $ev['id']));
    $otros = primer_intento(array_values(array_filter($datos, fn($f) => empty($f['es_prueba']))));
    $esperado = puntaje_esperado($otros, $propias, (string) $u['codigo']);
    if ($modelo = modelo_riesgo()) { $riesgo = nivel_riesgo($modelo, $propias); }
} catch (Throwable $ex) { error_log($ex->getMessage()); }
$pt = function (int $ok, int $n): int { return $n ? (int) round($ok / $n * 100) : 0; };
cabecera('Tu resultado', false); ?>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-3">
  <div>
    <h1 class="h2 mb-1">Tu resultado</h1>
    <span class="nota-ejemplo">Evaluación <?= (int) $ev['num'] ?> · <?= e(fecha_larga($ev['fecha'])) ?> · Código anónimo <strong><?= e($u['codigo']) ?></strong></span>
  </div>
  <div class="d-flex flex-wrap gap-2">
    <a class="btn btn-outline-dark" href="#guia">Guía de verificación</a>
    <a class="btn btn-primary" href="#revision">Ver revisión por ítem <?= icono('flecha', 18) ?></a>
  </div>
</div>

<?php if ($anterior): $delta = $ev['pct'] - $anterior['pct']; $est = estado_cambio($delta); ?>
<div class="progreso-banner progreso-<?= $est ?>" role="status">
  <span class="progreso-ico"><?= icono(icono_cambio($est), 22) ?></span>
  <div class="flex-grow-1">
    <strong><?= etiqueta_cambio($est) ?> respecto a tu evaluación <?= (int) $anterior['num'] ?></strong>
    <span class="d-block small">De <?= (int) $anterior['aciertos'] ?>/<?= (int) $anterior['total'] ?> (<?= $anterior['pct'] ?> %) a <?= (int) $ev['aciertos'] ?>/<?= (int) $ev['total'] ?> (<?= $ev['pct'] ?> %): <?= e(texto_delta($delta)) ?>.</span>
  </div>
  <a class="btn btn-outline-dark" href="comparar.php?a=<?= (int) $anterior['id'] ?>&amp;b=<?= (int) $ev['id'] ?>">Ver comparación</a>
</div>
<?php endif; ?>
<div class="row g-3 mb-3">
  <div class="col-lg-4"><div class="tarjeta h-100">
    <p class="tarjeta-titulo">Aciertos totales</p>
    <div class="gran"><?= $aciertos ?><span> /<?= $total ?></span></div>
    <span class="pildora"><?= $pct_total ?> % de aciertos</span>
  </div></div>
  <div class="col-lg-4"><div class="tarjeta h-100">
    <p class="tarjeta-titulo">Por tipo de contenido</p>
    <?php foreach (['imagen' => ['Imágenes', 'imagen'], 'audio' => ['Audios', 'mic']] as $k => [$nom, $ic]): [$ok, $nn] = $por[$k]; ?>
      <div class="d-flex justify-content-between"><span class="fw-semibold"><?= icono($ic, 16) ?> <?= $nom ?></span><strong><?= $ok ?>/<?= $nn ?></strong></div>
      <div class="calib-barra mb-3" aria-hidden="true"><span style="width:<?= $pt($ok, $nn) ?>%"></span></div>
    <?php endforeach; ?>
  </div></div>
  <div class="col-lg-4"><div class="tarjeta h-100 <?= $sobreconfianza > 0 ? 'tarjeta-alerta' : '' ?>">
    <p class="tarjeta-titulo">Muy seguro y equivocado</p>
    <div class="gran"><?= $sobreconfianza ?><span> <?= $sobreconfianza === 1 ? 'vez' : 'veces' ?></span></div>
    <p class="mb-0 small"><?= $alta_n > 0 ? 'Entre las ' . $alta_n . ' respuesta' . ($alta_n === 1 ? '' : 's') . ' en que estuviste bastante o totalmente seguro.' : 'No respondiste con mucha seguridad.' ?></p>
  </div></div>
</div>

<div class="row g-3 mb-3">
  <div class="col-lg-<?= $riesgo ? '4' : '6' ?>"><div class="tarjeta h-100">
    <p class="tarjeta-titulo">Capacidad para distinguir</p>
    <?php if ($dp): ?><div class="gran"><?= number_format($dp['d'], 1, ',', '') ?><span> d′</span></div>
    <p class="small mb-1">0 equivale a adivinar; cuanto más alto, mejor separas lo real de lo generado. <?= e(texto_tendencia($dp['c'])) ?></p><?php endif; ?>
    <p class="small mb-0">Contenido de IA detectado: <strong><?= $m['ia']['ok'] ?>/<?= $m['ia']['n'] ?></strong> · Contenido real reconocido: <strong><?= $m['real']['ok'] ?>/<?= $m['real']['n'] ?></strong></p>
  </div></div>
  <div class="col-lg-<?= $riesgo ? '4' : '6' ?>"><div class="tarjeta h-100">
    <p class="tarjeta-titulo">Dónde fallas más</p>
    <?php // Sin subtipo registrado en las imágenes, se muestran juntas.
    $partes = ($m['rostro']['n'] + $m['otro']['n']) ? ['rostro' => 'Rostros', 'otro' => 'Otras imágenes'] : ['imagen' => 'Imágenes'];
    foreach ($partes + ['audio' => 'Voces'] as $k => $nom): if (!$m[$k]['n']) continue; ?>
      <div class="d-flex justify-content-between small"><span><?= $nom ?></span><strong><?= $m[$k]['ok'] ?>/<?= $m[$k]['n'] ?></strong></div>
      <div class="calib-barra mb-2" aria-hidden="true"><span style="width:<?= $m[$k]['pct'] ?>%"></span></div>
    <?php endforeach; ?>
    <?php if ($esperado): ?><p class="small mb-0">En <?= $esperado['items'] ?> de estos ítems acertaste <strong><?= $esperado['aciertos'] ?></strong>; según lo que acertaron otras personas, lo esperado era <strong><?= number_format($esperado['esperado'], 1, ',', '') ?></strong>.</p><?php endif; ?>
  </div></div>
  <?php if ($riesgo): ?>
  <div class="col-lg-4"><div class="tarjeta h-100 <?= $riesgo['nivel'] === 'alto' ? 'tarjeta-alerta' : '' ?>">
    <p class="tarjeta-titulo">Nivel de riesgo estimado</p>
    <div class="gran"><?= ['bajo' => 'Bajo', 'medio' => 'Medio', 'alto' => 'Alto'][$riesgo['nivel']] ?></div>
    <p class="small mb-0">Un modelo entrenado con las respuestas de este estudio estima un <?= (int) round($riesgo['error'] * 100) ?> % de probabilidad de equivocarte en contenidos como estos, según cómo respondiste. El nivel te compara con los demás participantes. Es una estimación exploratoria, no un diagnóstico.</p>
  </div></div>
  <?php endif; ?>
</div>

<div class="row g-3 mb-4">
  <div class="col-lg-8"><div class="tarjeta h-100">
    <p class="tarjeta-titulo">Tu confianza frente a tus aciertos</p>
    <p class="nota-ejemplo">Porcentaje de aciertos en cada nivel de seguridad que indicaste. Si tu confianza es una buena guía, las columnas son más altas hacia la derecha.</p>
    <ul class="columnas" aria-label="Porcentaje de aciertos según tu nivel de confianza">
    <?php foreach ($cal as $nivel => [$ok, $nn]): $p = $pt($ok, $nn); $mal = $nn > 0 && $nivel >= 4 && $p < 50; ?>
      <li>
        <span class="valor"><?= $nn ? $p . ' %' : '—' ?></span>
        <span class="col-area" aria-hidden="true"><span class="col-barra<?= $mal ? ' mal' : '' ?>" style="height:<?= $p ?>%"></span></span>
        <span class="etq">Seguridad <?= $nivel ?></span>
        <span class="visually-hidden"><?= e($nombres_conf[$nivel]) ?>: <?= $nn ? "$ok aciertos de $nn respuestas" : 'sin respuestas' ?></span>
      </li>
    <?php endforeach; ?>
    </ul>
    <div class="aviso-calib mt-3" role="note">
      <?php if ($alta_n > 0): ?><strong>Muy seguro y equivocado: <?= $sobreconfianza ?> <?= $sobreconfianza === 1 ? 'vez' : 'veces' ?>.</strong> <?php endif; ?>
      <?= e($lectura) ?> <span class="nota-ejemplo">Con solo 20 respuestas es una referencia, no una medida exacta.</span>
    </div>
  </div></div>
  <div class="col-lg-4"><div class="tarjeta h-100" id="guia">
    <p class="tarjeta-titulo">Qué hacer cuando dudes de un contenido</p>
    <ul class="lista-ok">
      <li><?= icono('ok', 18) ?> Busca la fuente original antes de compartirlo.</li>
      <li><?= icono('ok', 18) ?> En una imagen, haz una búsqueda inversa para ver dónde apareció primero.</li>
      <li><?= icono('ok', 18) ?> Desconfía de lo que pide actuar con urgencia o dar dinero o datos.</li>
      <li><?= icono('ok', 18) ?> Confirma por otro canal, por ejemplo llamando al número de siempre.</li>
      <li><?= icono('ok', 18) ?> Haz una pregunta que solo la persona real sabría responder.</li>
    </ul>
  </div></div>
</div>

<?php // Respuestas y revisión se separan por tipo; el número de cada ítem es el orden en que la persona lo vio.
$grupos = ['imagen' => [], 'audio' => []];
foreach ($filas as $n => $f) { $grupos[$f['tipo']][$n + 1] = $f; }
$nombres_tipo = ['imagen' => ['Imágenes', 'imagen'], 'audio' => ['Audios', 'mic']]; ?>
<div class="tarjeta mb-4">
  <p class="tarjeta-titulo">Respuesta correcta de cada ítem</p>
  <div class="pestanas" role="tablist" aria-label="Respuestas por tipo de contenido" hidden>
  <?php foreach ($nombres_tipo as $k => [$nom, $ic]): ?>
    <button type="button" role="tab" id="tab-resp-<?= $k ?>" aria-controls="resp-<?= $k ?>"><?= icono($ic, 16) ?> <?= $nom ?> <span><?= $por[$k][0] ?>/<?= $por[$k][1] ?></span></button>
  <?php endforeach; ?>
  </div>
  <?php foreach ($nombres_tipo as $k => [$nom, $ic]): ?>
  <div id="resp-<?= $k ?>" role="tabpanel" aria-labelledby="tab-resp-<?= $k ?>">
    <div class="table-responsive"><table class="table table-sm align-middle mb-0 tabla-resp">
      <caption class="visually-hidden">Tus respuestas en <?= $k === 'imagen' ? 'las imágenes' : 'los audios' ?> y la respuesta correcta</caption>
      <thead><tr><th scope="col">Ítem</th><th scope="col">Tu respuesta</th><th scope="col">Respuesta correcta</th><th scope="col">Resultado</th><th scope="col"><span class="visually-hidden">Revisar</span></th></tr></thead>
      <tbody>
      <?php foreach ($grupos[$k] as $num => $f): ?>
        <tr><td><?= $num ?></td><td><?= e(etiqueta_texto($f['respuesta'])) ?></td><td><?= e(etiqueta_texto($f['etiqueta'])) ?></td>
          <td><span class="pildora <?= $f['acierto'] ? 'pildora-ok' : 'pildora-mal' ?>"><?= $f['acierto'] ? 'Acierto' : 'Error' ?></span></td>
          <td class="text-end"><button type="button" class="enlace-ver" data-ver="<?= $num ?>" data-tipo="<?= $k ?>" hidden><?= $k === 'imagen' ? 'Ver' : 'Oír' ?><span class="visually-hidden"> el ítem <?= $num ?></span></button></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
  </div>
  <?php endforeach; ?>
</div>

<div class="tarjeta mb-3" id="revision">
  <p class="tarjeta-titulo">Revisión</p>
  <div class="pestanas" role="tablist" aria-label="Revisión por tipo de contenido" hidden>
  <?php foreach ($nombres_tipo as $k => [$nom, $ic]): ?>
    <button type="button" role="tab" id="tab-rev-<?= $k ?>" aria-controls="rev-<?= $k ?>"><?= icono($ic, 16) ?> <?= $nom ?></button>
  <?php endforeach; ?>
  </div>
  <?php foreach ($nombres_tipo as $k => [$nom, $ic]): ?>
  <div id="rev-<?= $k ?>" role="tabpanel" aria-labelledby="tab-rev-<?= $k ?>">
    <p class="nota-ejemplo"><?= $k === 'imagen'
        ? 'Estas son las imágenes que viste en tu prueba. Cuando una tiene errores visibles, se marcan con círculos.'
        : 'Estos son los audios que escuchaste en tu prueba. No se muestran pistas en las voces: las señales de una voz generada no son lo bastante confiables. Si una voz te pide dinero o datos, confirma llamando al número de siempre.' ?></p>
    <div class="selector-item" role="tablist" aria-label="Elegir ítem" hidden>
    <?php foreach ($grupos[$k] as $num => $f): ?>
      <button type="button" role="tab" id="tab-item-<?= $num ?>" aria-controls="item-<?= $num ?>" class="<?= $f['acierto'] ? 'ok' : 'mal' ?>"><b><?= $num ?></b><span aria-hidden="true"><?= $f['acierto'] ? '✓' : '✗' ?></span><span class="visually-hidden"><?= $f['acierto'] ? 'acertaste' : 'te equivocaste' ?></span></button>
    <?php endforeach; ?>
    </div>
    <?php foreach ($grupos[$k] as $num => $f):
        $x = $extra[(int) $f['item_id']] ?? [];
        $es_ia = $f['etiqueta'] === 'ia';
        $marcas = []; $texto = ''; $alt = '';
        if ($k === 'imagen') {
            $marcas = ($es_ia && !empty($x['pista'])) ? marcas_item($x) : [];
            if ($es_ia && !empty($x['pista'])) { $texto = $x['pista']; }
            elseif ($es_ia) { $texto = 'No se ven errores visibles. Las imágenes generadas con IA pueden verse totalmente reales, por eso conviene buscar la fuente antes de confiar en lo que se ve.'; }
            else {
                // El aviso no se pone si el propio archivo declara que fue generado con IA (credenciales de contenido C2PA).
                $original = __DIR__ . '/items/' . $f['archivo'];
                $declara_ia = is_file($original) && strpos((string) file_get_contents($original), 'trainedAlgorithmicMedia') !== false;
                $texto = $declara_ia ? trim((string) $f['herramienta']) : 'Imagen auténtica, de autoría propia y utilizada con la debida autorización.';
            }
            $alt = 'Imagen del ítem ' . $num . ($marcas ? ', con ' . (count($marcas) > 1 ? count($marcas) . ' círculos en las zonas' : 'un círculo en la zona') . ' del error: ' . $x['pista'] : '');
        } ?>
    <article class="revision-item" id="item-<?= $num ?>" role="tabpanel" aria-labelledby="tab-item-<?= $num ?>">
      <div class="row g-3">
        <div class="col-md-6">
        <?php if ($k === 'imagen'): ?>
          <div class="img-marcada">
            <img src="<?= e(miniatura($f['archivo'])) ?>" alt="<?= e($alt) ?>" loading="lazy" decoding="async">
            <?php foreach ($marcas as [$mx, $my, $mr]): ?><span class="marca" aria-hidden="true" style="left:<?= $mx ?>%;top:<?= $my ?>%;width:<?= 2 * $mr ?>%"></span><?php endforeach; ?>
          </div>
        <?php else: ?>
          <audio class="w-100" controls preload="none" src="<?= e(ruta_item($f['archivo'])) ?>" aria-label="Audio del ítem <?= $num ?>"></audio>
        <?php endif; ?>
        </div>
        <div class="col-md-6">
          <h3 class="h5">Ítem <?= $num ?></h3>
          <p class="mb-2"><span class="pildora <?= $es_ia ? 'pildora-ia' : 'pildora-real' ?>"><?= icono($es_ia ? 'ia' : ($k === 'imagen' ? 'camara' : 'mic'), 14) ?> <?= $es_ia ? ($k === 'imagen' ? 'Generada con IA' : 'Generado con IA') : 'Real' ?></span> <span class="pildora <?= $f['acierto'] ? 'pildora-ok' : 'pildora-mal' ?>"><?= $f['acierto'] ? 'Acertaste' : 'Te equivocaste' ?></span></p>
          <p class="small mb-2">Tu respuesta: <strong><?= e(etiqueta_texto($f['respuesta'])) ?></strong></p>
          <?php if ($texto !== ''): ?><p class="mb-0"><?= $marcas ? '<strong>Mira ' . (count($marcas) > 1 ? 'las zonas marcadas' : 'la zona marcada') . ':</strong> ' : '' ?><?= e($texto) ?></p><?php endif; ?>
        </div>
      </div>
    </article>
    <?php endforeach; ?>
    <div class="d-flex justify-content-between gap-2 mt-3 pasos-item" hidden>
      <button type="button" class="btn btn-sm btn-outline-dark" data-paso="-1">← Anterior</button>
      <button type="button" class="btn btn-sm btn-outline-dark" data-paso="1">Siguiente →</button>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php if ($con_utilidad): ?>
<div class="tarjeta mb-3" id="utilidad">
  <p class="tarjeta-titulo">Una última pregunta</p>
  <?php if ($utilidad === null): ?>
  <form method="post" action="resultado.php?id=<?= (int) $ev['id'] ?>">
    <?= csrf_campo() ?>
    <fieldset><legend class="pregunta">¿La retroalimentación te ayudó a reconocer señales de contenido manipulado?</legend>
      <div class="num-opciones">
      <?php foreach (['Nada', 'Poco', 'Medianamente', 'Bastante', 'Mucho'] as $k => $t): $v = $k + 1; ?>
        <input class="visually-hidden" type="radio" name="utilidad" id="u<?= $v ?>" value="<?= $v ?>" required>
        <label for="u<?= $v ?>"><span aria-hidden="true"><?= $v ?></span><span class="visually-hidden"><?= $v ?> · <?= $t ?></span></label>
      <?php endforeach; ?>
      </div>
      <div class="extremos" aria-hidden="true"><span>Nada</span><span>Mucho</span></div>
    </fieldset>
    <button class="btn btn-primary mt-3" type="submit">Enviar</button>
  </form>
  <?php else: ?><p class="mb-0" role="status">Gracias, tu valoración quedó registrada (<?= (int) $utilidad ?> de 5).</p><?php endif; ?>
</div>
<?php endif; ?>
<div class="text-center mt-4">
  <p>¡Gracias por participar!</p>
  <div class="d-flex flex-wrap justify-content-center gap-2">
    <a class="btn btn-outline-dark" href="historial.php"><?= icono('grafico', 18) ?> Mi progreso</a>
    <a class="btn btn-primary" href="test.php">Nueva evaluación <?= icono('flecha', 18) ?></a>
  </div>
</div>
<script src="assets/reporte.js?v=<?= (int) @filemtime(__DIR__ . '/assets/reporte.js') ?>" defer></script>
<?php pie();
