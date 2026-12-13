<?php
// Análisis técnico de audios e imágenes (solo administrador): 1) pistas que delatan la respuesta, 2) ficha de cada ítem.
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/admin.php';
require __DIR__ . '/inc/analisis_items.php';

if (!admin_ok()) {
    http_response_code(403);
    cabecera('Acceso restringido'); ?>
    <h1 class="h3">Acceso restringido</h1>
    <p>Esta página es solo para el equipo investigador. <a href="admin.php">Entrar al panel</a></p>
    <?php pie(); exit;
}
session_write_close();   // los espectrogramas se piden a la vez; sin esto se atienden de uno en uno
$pdo = db();

if (isset($_GET['espectro'])) {
    $st = $pdo->prepare("SELECT id, tipo, archivo FROM items WHERE id = ? AND tipo = 'audio'");
    $st->execute([(int) $_GET['espectro']]);
    $item = $st->fetch();
    if (!$item) { http_response_code(404); exit; }
    try { $png = an_espectrograma(an_bytes($pdo, $item)); }
    catch (Throwable $ex) { error_log('admin_analisis: ' . $ex->getMessage()); http_response_code(500); exit; }
    header('Content-Type: image/png'); header('Cache-Control: private, max-age=3600');
    echo $png; exit;
}

$tipo = ($_GET['tipo'] ?? '') === 'audio' ? 'audio' : 'imagen';
$st = $pdo->prepare('SELECT id, codigo, tipo, etiqueta, archivo, token FROM items WHERE tipo = ? AND activo ORDER BY codigo');
$st->execute([$tipo]);
$items = $st->fetchAll();

// Se analiza lo que falte durante unos 15 segundos; si queda algo, la página se recarga sola y continúa.
@set_time_limit(120);
$inicio = microtime(true); $filas = []; $faltan = 0;
foreach ($items as $it) {
    try { $an = an_item($pdo, $it, microtime(true) - $inicio < 15); }
    catch (Throwable $ex) { $an = ['error' => $ex->getMessage()]; }
    if ($an === null) { $faltan++; continue; }
    $filas[] = $it + ['an' => $an];
}
$validas = array_values(array_filter($filas, fn($f) => empty($f['an']['error'])));
$semaforo = an_semaforo($validas, $tipo);
$n_ia = count(array_filter($validas, fn($f) => $f['etiqueta'] === 'ia'));
$codigos = fn(callable $c): array => array_column(array_filter($validas, $c), 'codigo');
$declaran = $tipo === 'imagen' ? $codigos(fn($f) => $f['etiqueta'] === 'real' && $f['an']['origen'] === 'Declara IA') : [];
$extension = $codigos(function ($f) use ($tipo) {
    $ext = strtolower(pathinfo($f['archivo'], PATHINFO_EXTENSION));
    if ($tipo === 'imagen') return ($ext === 'jpg' ? 'jpeg' : $ext) !== strtolower($f['an']['formato']);
    $esperado = ['mp3' => 'mp3', 'wav' => 'wav', 'ogg' => 'ogg', 'm4a' => 'mov'][$ext] ?? '';
    return $esperado !== '' && $f['an']['contenedor'] !== $esperado;
});

$COLOR = ['rojo' => ['danger', 'Delata'], 'amarillo' => ['warning', 'Ojo'], 'verde' => ['success', 'Bien']];

cabecera('Análisis técnico'); ?>
<h1 class="h3">Análisis técnico del banco</h1>
<p><a href="admin.php">← Volver al panel</a> · <a href="admin_banco_audios.php">Audios generados con IA</a> · <a href="admin_audios.php">Detalle acústico avanzado</a></p>

<ul class="nav nav-pills mb-3">
  <li class="nav-item"><a class="nav-link<?= $tipo === 'imagen' ? ' active" aria-current="page' : '' ?>" href="admin_analisis.php?tipo=imagen">Imágenes</a></li>
  <li class="nav-item"><a class="nav-link<?= $tipo === 'audio' ? ' active" aria-current="page' : '' ?>" href="admin_analisis.php?tipo=audio">Audios</a></li>
</ul>

<?php if ($faltan): ?>
  <div class="alert alert-info" role="status">Analizando… <?= count($filas) ?> de <?= count($items) ?>. La página se actualiza sola.</div>
  <script>setTimeout(function () { location.reload(); }, 800);</script>
<?php elseif (!$items): ?>
  <p class="text-muted">No hay ítems activos de este tipo.</p>
<?php else: ?>

<h2 class="h5 mt-3">1. ¿Hay pistas que delaten la respuesta?</h2>
<p class="small text-muted">Compara los <?= $n_ia ?> ítems generados con IA y los <?= count($validas) - $n_ia ?> reales que están activos. Si un rasgo separa los dos grupos, alguien podría acertar por ese detalle y no por reconocer la IA.
  «Delata»: separa bien a 85 % o más de cada grupo, en promedio. «Ojo»: 75 % o más. Con tan pocos ítems, parte de las diferencias puede ser casualidad.</p>
<?php $malos = array_filter($semaforo, fn($s) => $s['nivel'] !== 'verde'); ?>
<div class="alert alert-<?= $malos ? 'warning' : 'success' ?>" role="status">
  <?= $malos ? '<strong>' . count($malos) . ' rasgo(s) para revisar</strong>, de ' . count($semaforo) . '.' : ($semaforo ? 'Ningún rasgo separa claramente los dos grupos.' : 'Hacen falta al menos 3 ítems de cada grupo para comparar.') ?>
</div>
<?php if ($declaran): ?><div class="alert alert-warning" role="note"><strong><?= e(implode(', ', $declaran)) ?></strong>: están etiquetadas como reales, pero el archivo declara origen de IA. Conviene documentar de dónde salió cada una.</div><?php endif; ?>
<?php if ($extension): ?><div class="alert alert-secondary" role="note">El contenido no coincide con la extensión del archivo en: <?= e(implode(', ', $extension)) ?>.</div><?php endif; ?>

<?php if ($semaforo): ?>
<div class="table-responsive"><table class="table table-sm align-middle">
  <caption>Valor típico (mediana) o reparto de cada grupo</caption>
  <thead><tr><th scope="col">Estado</th><th scope="col">Rasgo</th><th scope="col">IA</th><th scope="col">Real</th><th scope="col">¿Se nota al verlo u oírlo?</th><th scope="col">Qué hacer</th></tr></thead><tbody>
  <?php foreach ($semaforo as $s): [$clase, $palabra] = $COLOR[$s['nivel']]; ?>
    <tr><td><span class="badge text-bg-<?= $clase ?>"><?= $palabra ?></span></td><th scope="row" class="fw-normal"><?= e($s['nombre']) ?></th>
      <td><?= e($s['ia']) ?></td><td><?= e($s['real']) ?></td><td><?= $s['visible'] ? 'Puede notarse' : 'Solo en el archivo' ?></td>
      <td class="small"><?= $s['nivel'] === 'verde' ? '—' : e($s['hacer']) ?></td></tr>
  <?php endforeach; ?></tbody></table></div>
<?php endif; ?>

<h2 class="h5 mt-4">2. Ficha de cada ítem</h2>
<div class="row g-3">
<?php foreach ($filas as $f): $a = $f['an']; $media = 'media.php?t=' . e((string) $f['token']); ?>
  <div class="<?= $tipo === 'audio' ? 'col-md-6' : 'col-sm-6 col-lg-4' ?>"><div class="border rounded p-2 h-100">
    <div class="d-flex justify-content-between align-items-center mb-1"><strong><?= e($f['codigo']) ?></strong>
      <span class="badge text-bg-<?= $f['etiqueta'] === 'ia' ? 'primary' : 'secondary' ?>"><?= $f['etiqueta'] === 'ia' ? 'IA' : 'Real' ?></span></div>
    <?php if (!empty($a['error'])): ?><p class="small text-danger"><?= e($a['error']) ?></p>
    <?php elseif ($tipo === 'imagen'): ?>
      <a href="<?= $media ?>" target="_blank" rel="noopener"><img src="<?= $media ?>&amp;m=1" alt="<?= e($f['codigo']) ?>" loading="lazy" class="img-fluid rounded mb-2" style="max-height:180px;width:100%;object-fit:contain;background:#f4f4f4"></a>
      <dl class="row small mb-0">
        <dt class="col-5">Tamaño</dt><dd class="col-7"><?= (int) $a['ancho'] ?> × <?= (int) $a['alto'] ?> (<?= e(mb_strtolower_seguro($a['forma'])) ?>)</dd>
        <dt class="col-5">Archivo</dt><dd class="col-7"><?= e($a['formato']) ?>, <?= e(an_num($a['peso_kb'], 0)) ?> KB</dd>
        <dt class="col-5">Brillo / contraste</dt><dd class="col-7"><?= (int) $a['brillo'] ?> % / <?= (int) $a['contraste'] ?> %</dd>
        <dt class="col-5">Nitidez</dt><dd class="col-7"><?= e(an_num($a['nitidez'], 0)) ?></dd>
        <dt class="col-5">Origen</dt><dd class="col-7"><?= e($a['origen_detalle']) ?></dd>
      </dl>
    <?php else: ?>
      <audio controls preload="none" src="<?= $media ?>" class="w-100 mb-2"></audio>
      <img src="admin_analisis.php?espectro=<?= (int) $f['id'] ?>" alt="Espectrograma de <?= e($f['codigo']) ?>" loading="lazy" class="img-fluid rounded mb-2">
      <dl class="row small mb-0">
        <dt class="col-5">Duración</dt><dd class="col-7"><?= e(an_num($a['duracion'], 1)) ?> s</dd>
        <dt class="col-5">Formato</dt><dd class="col-7"><?= e($a['codec']) ?>, <?= e(an_num($a['muestreo'], 0)) ?> Hz, <?= e($a['canales']) ?><?= $a['kbps'] ? ', ' . (int) $a['kbps'] . ' kbps' : '' ?></dd>
        <dt class="col-5">Volumen</dt><dd class="col-7"><?= $a['volumen'] === null ? '—' : e(an_num($a['volumen'], 1)) . ' LUFS' ?></dd>
        <dt class="col-5">Fondo</dt><dd class="col-7"><?= (int) $a['fondo'] ?> dB bajo la voz (<?= $a['fondo'] >= 45 ? 'muy limpio' : ($a['fondo'] >= 25 ? 'algo de ruido' : 'ruidoso o sin pausas') ?>)</dd>
        <dt class="col-5">Pausas</dt><dd class="col-7"><?= (int) $a['pausas'] ?> (de 0,2 s o más)</dd>
        <dt class="col-5">Frecuencias</dt><dd class="col-7"><?= $a['hasta_khz'] === null ? '—' : 'hasta ' . e(an_num($a['hasta_khz'], 1)) . ' kHz' ?></dd>
      </dl>
    <?php endif; ?>
  </div></div>
<?php endforeach; ?>
</div>
<p class="small text-muted mt-3">El espectrograma muestra las frecuencias (vertical) a lo largo del tiempo (horizontal); los colores más claros son los sonidos más fuertes. Estos datos describen los archivos: no detectan si algo fue hecho con IA.</p>
<?php endif; ?>
<?php pie();
