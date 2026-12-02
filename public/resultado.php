<?php
session_start();
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/test.php';

if (empty($_SESSION['participante_id'])) { header('Location: index.php'); exit; }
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
cabecera('Tu resultado'); ?>
<h1 class="h2">Tu resultado</h1>
<p>Tu código anónimo es <strong><?= e($_SESSION['codigo'] ?? '') ?></strong>.</p>
<div class="row g-3 mb-4">
  <div class="col-md-4"><div class="tarjeta-dato"><div class="valor"><?= $aciertos ?> / <?= $total ?></div>Puntaje total</div></div>
  <div class="col-md-4"><div class="tarjeta-dato"><div class="valor"><?= $por['imagen'][0] ?> / <?= $por['imagen'][1] ?></div>Aciertos en imágenes</div></div>
  <div class="col-md-4"><div class="tarjeta-dato"><div class="valor"><?= $por['audio'][0] ?> / <?= $por['audio'][1] ?></div>Aciertos en audios</div></div>
</div>
<h2 class="h4">Qué tan bien calibrada estuvo tu confianza</h2>
<p>Esta gráfica muestra, según qué tan seguro estabas, cuántas veces acertaste. Si tu confianza es una buena guía, las barras suben hacia la derecha.</p>
<div class="table-responsive"><table class="table calib align-middle">
  <caption>Porcentaje de aciertos según tu nivel de confianza</caption>
  <thead><tr><th scope="col">Tu confianza</th><th scope="col">Respuestas</th><th scope="col">Aciertos</th><th scope="col">Porcentaje</th></tr></thead>
  <tbody>
  <?php foreach ($cal as $nivel => [$ok, $n]): $pct = $n ? (int) round($ok / $n * 100) : 0; ?>
    <tr><th scope="row"><?= $nivel ?> · <?= e($nombres_conf[$nivel]) ?></th>
      <td><?= $n ?></td>
      <td><?= $n ? "$ok de $n" : '—' ?></td>
      <td><?php if ($n): ?><div class="d-flex align-items-center gap-2"><div class="calib-barra flex-grow-1" aria-hidden="true"><span style="width:<?= $pct ?>%"></span></div><strong><?= $pct ?> %</strong></div><?php else: ?>Sin respuestas<?php endif; ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
<div class="aviso-calib mb-4" role="note">
  <?php if ($alta_n > 0): ?>
    <p class="mb-1">Estuviste <strong>bastante o totalmente seguro</strong> en <?= $alta_n ?> respuesta<?= $alta_n === 1 ? '' : 's' ?> y te equivocaste en <strong><?= $sobreconfianza ?></strong>.</p>
  <?php endif; ?>
  <p class="mb-0"><?= e($lectura) ?> <span class="nota-ejemplo">Con solo 20 respuestas es una referencia, no una medida exacta.</span></p>
</div>

<h2 class="h4">Respuesta correcta de cada ítem</h2>
<div class="table-responsive"><table class="table table-bordered align-middle">
  <caption>Tus respuestas y la respuesta correcta de cada ítem</caption>
  <thead><tr><th scope="col">Ítem</th><th scope="col">Tipo</th><th scope="col">Tu respuesta</th><th scope="col">Respuesta correcta</th><th scope="col">Resultado</th></tr></thead>
  <tbody>
  <?php foreach ($filas as $n => $f): ?>
    <tr><td><?= $n + 1 ?></td><td><?= $f['tipo'] === 'imagen' ? 'Imagen' : 'Audio' ?></td>
      <td><?= e(etiqueta_texto($f['respuesta'])) ?></td><td><?= e(etiqueta_texto($f['etiqueta'])) ?></td>
      <td><?= $f['acierto'] ? 'Acierto' : 'Error' ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
<h2 class="h4 mt-4">Revisa las imágenes</h2>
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
    <h3 class="h6">Ítem <?= $n + 1 ?> · <?= $es_ia ? 'Generada por IA' : 'Real' ?> · <?= $f['acierto'] ? 'Acertaste' : 'Te equivocaste' ?></h3>
    <div class="img-marcada">
      <img src="items/<?= rawurlencode($f['archivo']) ?>" alt="<?= e($alt) ?>" loading="lazy">
      <?php if ($marca): ?><span class="marca" aria-hidden="true" style="left:<?= (int) $x['marca_x'] ?>%;top:<?= (int) $x['marca_y'] ?>%;width:<?= 2 * (int) $x['marca_r'] ?>%"></span><?php endif; ?>
    </div>
    <?php if ($texto !== ''): ?><p class="mb-0 mt-2"><?= $marca ? '<strong>Mira la zona marcada:</strong> ' : '' ?><?= e($texto) ?></p><?php endif; ?>
  </article>
<?php endforeach; ?>
</div>
<p class="nota-ejemplo mt-3">En los audios no se muestran pistas: las señales de una voz generada no son lo bastante confiables. Si una voz te pide dinero o datos, confirma llamando al número de siempre.</p>

<h2 class="h4 mt-4">Qué hacer cuando dudes de un contenido</h2>
<ul>
  <li>Busca la fuente original antes de compartirlo.</li>
  <li>En una imagen, haz una búsqueda inversa para ver dónde apareció primero.</li>
  <li>Desconfía de lo que pide actuar con urgencia o dar dinero o datos.</li>
  <li>Confirma por otro canal, por ejemplo llamando al número de siempre.</li>
  <li>Haz una pregunta que solo la persona real sabría responder.</li>
</ul>
<p class="mt-4">¡Gracias por participar!</p>
<?php pie();
