<?php
require __DIR__ . '/inc/sesion.php';
sesion_participante();
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/test.php';

if (empty($_SESSION['participante_id'])) { header('Location: ingresar.php'); exit; }
$pid = (int) $_SESSION['participante_id'];
try {
    $pdo = db();
    $total = (int) $pdo->query('SELECT COUNT(*) FROM items')->fetchColumn();
    $st = $pdo->prepare('SELECT r.item_id, r.respuesta, r.acierto, r.confianza, i.tipo, i.etiqueta, i.codigo, i.archivo, i.herramienta
                         FROM respuestas r JOIN items i ON i.id = r.item_id
                         WHERE r.participante_id = ? ORDER BY r.id');
    $st->execute([$pid]);
    $filas = $st->fetchAll();
} catch (Throwable $ex) {
    error_log($ex->getMessage()); $filas = []; $total = 0;
}
// La retroalimentación solo se muestra cuando terminó todo el test.
if ($total === 0 || count($filas) < $total) { header('Location: test.php'); exit; }

// Pista y marca de cada ítem. Se consultan aparte: si las columnas aún no existen, el resultado sigue funcionando.
$extra = [];
try {
    foreach ($pdo->query('SELECT id, pista, marca_x, marca_y, marca_r FROM items') as $r) { $extra[(int) $r['id']] = $r; }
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
$pt = function (int $ok, int $n): int { return $n ? (int) round($ok / $n * 100) : 0; };
// Detalle de "muy seguro y equivocado": cuáles fueron y en qué dirección falló.
$errores_seguros = [];
$tomo_real = 0; $tomo_ia = 0;      // tomó como real algo de IA / tomó como IA algo real
foreach ($filas as $n => $f) {
    if ((int) $f['confianza'] >= 4 && !$f['acierto']) {
        $errores_seguros[$n + 1] = $f;
        if ($f['etiqueta'] === 'ia') { $tomo_real++; } else { $tomo_ia++; }
    }
}
cabecera('Tu resultado', false); ?>
<?php pasos_barra(4); ?>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-3">
  <div>
    <h1 class="h2 mb-1">Tu resultado</h1>
    <span class="nota-ejemplo">Código anónimo <strong><?= e($_SESSION['codigo'] ?? '') ?></strong></span>
  </div>
  <div class="d-flex flex-wrap gap-2">
    <a class="btn btn-outline-dark" href="#guia">Guía de verificación</a>
    <a class="btn btn-primary" href="#revision">Ver revisión por ítem <?= icono('flecha', 18) ?></a>
  </div>
</div>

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
    <?php if ($sobreconfianza > 0): ?><a class="fw-semibold small" href="#seguros">Ver cuáles fueron</a><?php endif; ?>
  </div></div>
</div>

<div class="row g-3 mb-4">
  <div class="col-lg-8"><div class="tarjeta h-100">
    <p class="tarjeta-titulo">Tu confianza frente a tus aciertos</p>
    <p class="nota-ejemplo">Después de cada respuesta indicaste qué tan seguro estabas (1 a 5). Cada columna muestra, de las respuestas que diste con ese nivel, qué porcentaje fue correcto. Si tu seguridad es una buena guía, las columnas crecen hacia la derecha.</p>
    <ul class="columnas" aria-label="Porcentaje de aciertos según tu nivel de seguridad">
    <?php foreach ($cal as $nivel => [$ok, $nn]): $p = $pt($ok, $nn); $mal = $nn > 0 && $nivel >= 4 && $p < 50; ?>
      <li>
        <span class="valor"><?= $nn ? $p . ' %' : '—' ?></span>
        <span class="col-area" aria-hidden="true"><?php if ($nn): ?><span class="col-barra<?= $mal ? ' mal' : '' ?>" style="height:<?= $p ?>%"></span><?php endif; ?></span>
        <span class="etq"><strong><?= $nivel ?></strong> · <?= e($nombres_conf[$nivel]) ?></span>
        <span class="detalle"><?= $nn ? $ok . ' de ' . $nn . ($nn === 1 ? ' correcta' : ' correctas') : 'No usaste este nivel' ?></span>
      </li>
    <?php endforeach; ?>
    </ul>
    <div class="aviso-calib mt-3" role="note">
      <ul class="mb-2">
        <?php if ($alta_n > 0): ?><li><strong>Cuando estabas seguro (4 o 5):</strong> acertaste <?= $alta_ok ?> de <?= $alta_n ?> (<?= $pt($alta_ok, $alta_n) ?> %).</li><?php endif; ?>
        <?php if ($baja_n > 0): ?><li><strong>Cuando dudabas (1 a 3):</strong> acertaste <?= $baja_ok ?> de <?= $baja_n ?> (<?= $pt($baja_ok, $baja_n) ?> %).</li><?php endif; ?>
      </ul>
      <p class="mb-0"><?= e($lectura) ?> <span class="nota-ejemplo">Con solo 20 respuestas es una referencia, no una medida exacta.</span></p>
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

<div class="tarjeta mb-4" id="seguros">
  <h2 class="tarjeta-titulo">Muy seguro y equivocado: ¿en cuáles?</h2>
  <?php if (!$errores_seguros): ?>
    <p class="mb-0">Cuando marcaste seguridad 4 o 5 no te equivocaste en ninguna respuesta.</p>
  <?php else: ?>
    <p>Son las <?= count($errores_seguros) ?> respuestas en las que marcaste seguridad 4 o 5 y fallaste.</p>
    <ul>
      <?php if ($tomo_real): ?><li><strong><?= $tomo_real ?></strong> <?= $tomo_real === 1 ? 'vez diste por real algo generado' : 'veces diste por real algo generado' ?> con IA. <strong>Es el error más riesgoso:</strong> así funciona un engaño, porque no se siente la necesidad de verificar.</li><?php endif; ?>
      <?php if ($tomo_ia): ?><li><strong><?= $tomo_ia ?></strong> <?= $tomo_ia === 1 ? 'vez diste por generado' : 'veces diste por generado' ?> con IA algo que era real.</li><?php endif; ?>
    </ul>
    <div class="revision-grid">
    <?php foreach ($errores_seguros as $num => $f): ?>
      <article class="revision">
        <h3 class="h6 mb-2">Ítem <?= $num ?> · <?= $f['tipo'] === 'imagen' ? 'Imagen' : 'Audio' ?></h3>
        <?php if ($f['tipo'] === 'imagen'): ?>
          <img class="miniatura" src="items/<?= rawurlencode($f['archivo']) ?>" alt="Imagen del ítem <?= $num ?>" loading="lazy">
        <?php else: ?>
          <audio class="w-100" controls preload="none" src="items/<?= rawurlencode($f['archivo']) ?>" aria-label="Volver a escuchar el audio del ítem <?= $num ?>"></audio>
        <?php endif; ?>
        <dl class="comparacion">
          <dt>Dijiste</dt><dd><?= e(etiqueta_texto($f['respuesta'])) ?></dd>
          <dt>Era</dt><dd><?= e(etiqueta_texto($f['etiqueta'])) ?></dd>
          <dt>Tu seguridad</dt><dd><?= (int) $f['confianza'] ?> · <?= e($nombres_conf[(int) $f['confianza']]) ?></dd>
        </dl>
      </article>
    <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>

<div class="tarjeta mb-4">
  <p class="tarjeta-titulo">Respuesta correcta de cada ítem</p>
  <div class="table-responsive"><table class="table align-middle mb-0">
    <caption>Tus respuestas y la respuesta correcta de cada ítem</caption>
    <thead><tr><th scope="col">Ítem</th><th scope="col">Tipo</th><th scope="col">Tu respuesta</th><th scope="col">Respuesta correcta</th><th scope="col">Resultado</th></tr></thead>
    <tbody>
    <?php foreach ($filas as $n => $f): ?>
      <tr><td><?= $n + 1 ?></td><td><?= $f['tipo'] === 'imagen' ? 'Imagen' : 'Audio' ?></td>
        <td><?= e(etiqueta_texto($f['respuesta'])) ?></td><td><?= e(etiqueta_texto($f['etiqueta'])) ?></td>
        <td><span class="pildora <?= $f['acierto'] ? 'pildora-ok' : 'pildora-mal' ?>"><?= $f['acierto'] ? 'Acierto' : 'Error' ?></span></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
</div>

<div class="tarjeta mb-3" id="revision">
  <p class="tarjeta-titulo">Revisa las imágenes</p>
  <p>Estas son las imágenes del test en el orden en que las viste. Cuando una tiene un error visible, se marca con un círculo.</p>
  <div class="revision-grid">
  <?php foreach ($filas as $n => $f): if ($f['tipo'] !== 'imagen') { continue; }
      $x = $extra[(int) $f['item_id']] ?? [];
      $es_ia = $f['etiqueta'] === 'ia';
      $marca = $es_ia && isset($x['marca_x'], $x['marca_y'], $x['marca_r']) && $x['pista'] !== null && $x['pista'] !== '';
      if ($es_ia && !empty($x['pista'])) { $texto = $x['pista']; }
      elseif ($es_ia) { $texto = 'No se ven errores visibles. Las imágenes generadas con IA pueden verse totalmente reales, por eso conviene buscar la fuente antes de confiar en lo que se ve.'; }
      else { $texto = trim((string) $f['herramienta']); }
      $alt = 'Imagen del ítem ' . ($n + 1) . ($marca ? ', con un círculo en la zona del error: ' . $x['pista'] : ''); ?>
    <article class="revision">
      <h3 class="h6 mb-2">Ítem <?= $n + 1 ?></h3>
      <p class="mb-2"><span class="pildora"><?= $es_ia ? 'Generada con IA' : 'Real' ?></span> <span class="pildora <?= $f['acierto'] ? 'pildora-ok' : 'pildora-mal' ?>"><?= $f['acierto'] ? 'Acertaste' : 'Te equivocaste' ?></span></p>
      <div class="img-marcada">
        <img src="items/<?= rawurlencode($f['archivo']) ?>" alt="<?= e($alt) ?>" loading="lazy">
        <?php if ($marca): ?><span class="marca" aria-hidden="true" style="left:<?= (int) $x['marca_x'] ?>%;top:<?= (int) $x['marca_y'] ?>%;width:<?= 2 * (int) $x['marca_r'] ?>%"></span><?php endif; ?>
      </div>
      <?php if ($texto !== ''): ?><p class="mb-0 mt-2"><?= $marca ? '<strong>Mira la zona marcada:</strong> ' : '' ?><?= e($texto) ?></p><?php endif; ?>
    </article>
  <?php endforeach; ?>
  </div>
  <p class="nota-ejemplo mt-3 mb-0">En los audios no se muestran pistas: las señales de una voz generada no son lo bastante confiables. Si una voz te pide dinero o datos, confirma llamando al número de siempre.</p>
</div>
<p class="text-center mt-4">¡Gracias por participar!</p>
<?php pie();
