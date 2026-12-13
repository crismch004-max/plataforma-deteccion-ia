<?php
// Vista de verificación de ítems cargados (solo para el equipo).
// Requiere la variable de entorno ADMIN_KEY en Render y abrir: /items.php?k=TU_CLAVE
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/banco.php';
require __DIR__ . '/inc/test.php';
require __DIR__ . '/inc/admin.php';
require __DIR__ . '/inc/panel.php';

$clave = getenv('ADMIN_KEY');
$con_clave = $clave && hash_equals($clave, $_GET['k'] ?? '');
if (!$con_clave && !admin_ok()) {
    http_response_code(403);
    cabecera('Acceso restringido'); ?>
    <h1 class="h3">Acceso restringido</h1>
    <p>Esta página es solo para el equipo investigador.</p>
    <?php pie(); exit;
}

if ($con_clave && !admin_ok()) { $_SESSION['admin'] = true; }   // las vistas previas se piden a media.php, que exige sesión

$err = '';
$sync = null;
$items = [];
$resumen = [];
try {
    $pdo = db();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') { $sync = sincronizar_banco($pdo); }
    $items = $pdo->query('SELECT codigo, tipo, categoria, etiqueta, herramienta, archivo, activo, subtipo, verificado, c2pa_detectado,
                                    (SELECT COUNT(*) FROM respuestas r WHERE r.item_id = items.id) AS respuestas FROM items ORDER BY activo DESC, tipo, codigo')->fetchAll();
    $resumen = resumen_banco($pdo);
} catch (Throwable $ex) {
    error_log($ex->getMessage()); $err = 'No se pudo leer o actualizar la base de datos.';
}
$cfg = banco_config();
$activos = count(array_filter($items, fn($i) => $i['activo']));
// La lista se ve por partes: imágenes o audios, y dentro de cada uno los de IA o los reales.
$ver_tipo = ($_GET['tipo'] ?? '') === 'audio' ? 'audio' : 'imagen';
$ver_etq = ($_GET['origen'] ?? '') === 'real' ? 'real' : 'ia';
$cuantos = fn(string $tipo, ?string $etq = null): int => count(array_filter($items, fn($i) => $i['tipo'] === $tipo && ($etq === null || $i['etiqueta'] === $etq)));
$lista = array_values(array_filter($items, fn($i) => $i['tipo'] === $ver_tipo && $i['etiqueta'] === $ver_etq));
$extra = $con_clave ? ['k' => $_GET['k']] : [];
$enlace = fn(string $tipo, string $etq): string => 'items.php?' . http_build_query($extra + ['tipo' => $tipo, 'origen' => $etq]);
$nombres_tipo = ['imagen' => 'Imágenes', 'audio' => 'Audios'];
$nombres_etq = ['ia' => 'Generados con IA', 'real' => 'Reales (sin IA)'];
cabecera('Ítems cargados'); ?>
<h1 class="h3">Banco de ítems (<?= $activos ?> activos de <?= count($items) ?>)</h1>
<p><a class="btn btn-outline-dark" href="admin.php">← Volver al panel</a></p>
<?php if ($err): ?><div class="alert alert-danger" role="alert"><?= e($err) ?></div><?php endif; ?>

<?php if ($sync): ?>
<div class="alert alert-success" role="status">
  Sincronización terminada: <?= $sync['nuevos'] ?> nuevos, <?= $sync['actualizados'] ?> actualizados, <?= $sync['desactivados'] ?> desactivados.
  <?php if ($sync['avisos']): ?><ul class="mb-0 mt-2"><?php foreach ($sync['avisos'] as $a): ?><li><?= e($a) ?></li><?php endforeach; ?></ul><?php endif; ?>
</div>
<?php endif; ?>

<section aria-labelledby="sec-contenido">
  <h2 class="seccion" id="sec-contenido">Contenido de la prueba</h2>
  <p class="nota-ejemplo">Lo que ven y escuchan los participantes.</p>
  <div class="row g-3">
  <?php tarjeta_panel('mic', 'Audios', 'Generar audios con IA, subir grabaciones reales y retirar o borrar.',
      [['Administrar audios', 'admin_banco_audios.php', true]], activos($resumen, 'audio'));
  tarjeta_panel('imagen', 'Imágenes', 'Subir imágenes reales o generadas con IA y retirar o borrar.',
      [['Administrar imágenes', 'admin_imagenes.php', true]], activos($resumen, 'imagen')); ?>
  </div>
</section>

<div class="tarjeta mb-3 mt-4">
  <p class="tarjeta-titulo">Distribución actual</p>
  <ul class="mb-3">
    <?php foreach ($cfg['rangos'] as $r): ?><li>Del <?= (int) $r['desde'] ?> al <?= (int) $r['hasta'] ?>: <?= $r['etiqueta'] === 'ia' ? 'generados con IA' : 'reales' ?></li><?php endforeach; ?>
  </ul>
  <div class="table-responsive"><table class="table table-sm align-middle mb-3">
    <caption>Ítems activos por tipo y etiqueta, ítems por test y cuántas evaluaciones seguidas puede hacer una persona sin ver un ítem repetido</caption>
    <thead><tr><th scope="col">Tipo</th><th scope="col">Carpeta</th><th scope="col">IA</th><th scope="col">Reales</th><th scope="col">Por test</th><th scope="col">Tests sin repetir</th></tr></thead>
    <tbody>
    <?php foreach ($cfg['tipos'] as $tipo => $t): ?>
      <tr><td><?= e($tipo) ?></td><td><code>items/<?= e($t['carpeta']) ?>/</code></td><td><?= (int) ($resumen[$tipo]['ia'] ?? 0) ?></td><td><?= (int) ($resumen[$tipo]['real'] ?? 0) ?></td><td><?= (int) $t['por_test'] ?></td>
        <td><?= intdiv(min((int) ($resumen[$tipo]['ia'] ?? 0), (int) ($resumen[$tipo]['real'] ?? 0)), max(1, intdiv($t['por_test'], 2))) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <form method="post" action="<?= e($enlace($ver_tipo, $ver_etq)) ?>">
    <button class="btn btn-primary" type="submit">Sincronizar banco con las carpetas</button>
  </form>
</div>

<h2 class="h5 mt-4" id="lista">Lista de ítems</h2>
<ul class="nav nav-pills mb-2" aria-label="Tipo de ítem">
  <?php foreach ($nombres_tipo as $t => $n): ?>
    <li class="nav-item"><a class="nav-link<?= $ver_tipo === $t ? ' active" aria-current="true' : '' ?>" href="<?= e($enlace($t, $ver_etq)) ?>#lista"><?= e($n) ?> (<?= $cuantos($t) ?>)</a></li>
  <?php endforeach; ?>
</ul>
<ul class="nav nav-tabs mb-3" aria-label="Origen">
  <?php foreach ($nombres_etq as $k => $n): ?>
    <li class="nav-item"><a class="nav-link<?= $ver_etq === $k ? ' active" aria-current="true' : '' ?>" href="<?= e($enlace($ver_tipo, $k)) ?>#lista"><?= e($n) ?> (<?= $cuantos($ver_tipo, $k) ?>)</a></li>
  <?php endforeach; ?>
</ul>

<?php if (!$lista): ?><p class="text-muted">No hay ítems en este grupo.</p><?php else: ?>
<div class="table-responsive"><table class="table table-bordered table-sm align-middle">
  <caption><?= e($nombres_tipo[$ver_tipo] . ' · ' . $nombres_etq[$ver_etq]) ?></caption>
  <thead><tr><th scope="col">Código</th><th scope="col">Categoría</th><th scope="col">Subtipo</th><th scope="col">Herramienta / fuente</th><th scope="col">Verificado</th><th scope="col">C2PA</th><th scope="col">Respuestas</th><th scope="col">Estado</th><th scope="col">Vista previa</th></tr></thead>
  <tbody>
  <?php foreach ($lista as $it): $ruta = ruta_item($it['archivo']); ?>
    <tr<?= $it['activo'] ? '' : ' class="text-muted"' ?>>
      <td class="text-nowrap"><?= e($it['codigo']) ?></td><td><?= e($it['categoria']) ?></td>
      <td><?= e((string)$it['subtipo']) ?></td><td><?= e((string)$it['herramienta']) ?></td>
      <td><?= $it['verificado'] ? 'Sí' : 'No' ?></td>
      <td><?= $it['c2pa_detectado'] === null ? 'Sin auditar' : ($it['c2pa_detectado'] ? 'Sí' : 'No') ?></td>
      <td><?= (int) $it['respuestas'] ?></td>
      <td><?= $it['activo'] ? 'Activo' : 'Inactivo' ?></td>
      <td>
        <?php if ($it['tipo'] === 'imagen'): ?>
          <img src="<?= e(miniatura($it['archivo'])) ?>" alt="Ítem <?= e($it['codigo']) ?>" width="140" height="140" style="object-fit:cover" loading="lazy" decoding="async">
        <?php else: ?>
          <audio controls preload="none" style="width:230px" src="<?= $ruta ?>" aria-label="Audio <?= e($it['codigo']) ?>"></audio>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>
<?php pie();
