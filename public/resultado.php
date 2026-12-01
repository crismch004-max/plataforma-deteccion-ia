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
    $st = $pdo->prepare('SELECT r.respuesta, r.acierto, r.confianza, i.tipo, i.etiqueta, i.codigo
                         FROM respuestas r JOIN items i ON i.id = r.item_id
                         WHERE r.participante_id = ? ORDER BY r.id');
    $st->execute([$pid]);
    $filas = $st->fetchAll();
} catch (Throwable $ex) {
    error_log($ex->getMessage()); $filas = []; $total = 0;
}
// La retroalimentación solo se muestra cuando terminó todo el test.
if ($total === 0 || count($filas) < $total) { header('Location: test.php'); exit; }

$aciertos = 0; $por = ['imagen' => [0, 0], 'audio' => [0, 0]];
foreach ($filas as $f) {
    $por[$f['tipo']][1]++;
    if ($f['acierto']) { $aciertos++; $por[$f['tipo']][0]++; }
}
cabecera('Tu resultado'); ?>
<h1 class="h2">Tu resultado</h1>
<p>Tu código anónimo es <strong><?= e($_SESSION['codigo'] ?? '') ?></strong>.</p>
<div class="row g-3 mb-4">
  <div class="col-md-4"><div class="tarjeta-dato"><div class="valor"><?= $aciertos ?> / <?= $total ?></div>Puntaje total</div></div>
  <div class="col-md-4"><div class="tarjeta-dato"><div class="valor"><?= $por['imagen'][0] ?> / <?= $por['imagen'][1] ?></div>Aciertos en imágenes</div></div>
  <div class="col-md-4"><div class="tarjeta-dato"><div class="valor"><?= $por['audio'][0] ?> / <?= $por['audio'][1] ?></div>Aciertos en audios</div></div>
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
<p>¡Gracias por participar!</p>
<?php pie();
