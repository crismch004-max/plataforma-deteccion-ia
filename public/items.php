<?php
// Vista de verificación de ítems cargados (solo para el equipo).
// Requiere la variable de entorno ADMIN_KEY en Render y abrir: /items.php?k=TU_CLAVE
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';

$clave = getenv('ADMIN_KEY');
if (!$clave || !hash_equals($clave, $_GET['k'] ?? '')) {
    http_response_code(403);
    cabecera('Acceso restringido'); ?>
    <h1 class="h3">Acceso restringido</h1>
    <p>Esta página es solo para el equipo investigador.</p>
    <?php pie(); exit;
}

try {
    $items = db()->query('SELECT codigo, tipo, categoria, etiqueta, herramienta, archivo FROM items ORDER BY tipo, codigo')->fetchAll();
    $err = '';
} catch (Throwable $ex) {
    error_log($ex->getMessage()); $items = []; $err = 'No se pudo leer la base de datos.';
}
cabecera('Ítems cargados'); ?>
<h1 class="h3">Ítems cargados (<?= count($items) ?>)</h1>
<?php if ($err): ?><div class="alert alert-danger" role="alert"><?= e($err) ?></div><?php endif; ?>
<div class="table-responsive"><table class="table table-bordered align-middle">
  <caption>Ítems de la base de datos con su etiqueta</caption>
  <thead><tr><th scope="col">Código</th><th scope="col">Tipo</th><th scope="col">Categoría</th><th scope="col">Etiqueta</th><th scope="col">Herramienta / fuente</th><th scope="col">Vista previa</th></tr></thead>
  <tbody>
  <?php foreach ($items as $it): $ruta = 'items/' . rawurlencode($it['archivo']); ?>
    <tr>
      <td><?= e($it['codigo']) ?></td><td><?= e($it['tipo']) ?></td><td><?= e($it['categoria']) ?></td>
      <td><?= e($it['etiqueta'] === 'ia' ? 'IA' : 'Real') ?></td><td><?= e((string)$it['herramienta']) ?></td>
      <td>
        <?php if ($it['tipo'] === 'imagen'): ?>
          <img src="<?= $ruta ?>" alt="Ítem <?= e($it['codigo']) ?>" width="140" height="140" style="object-fit:cover">
        <?php else: ?>
          <audio controls src="<?= $ruta ?>" aria-label="Audio <?= e($it['codigo']) ?>"></audio>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php pie();
