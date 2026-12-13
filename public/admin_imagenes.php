<?php
// Administración de las imágenes del banco (solo administrador): subir, retirar, reactivar, eliminar y sincronizar.
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/admin.php';
require __DIR__ . '/inc/banco.php';
require __DIR__ . '/inc/test.php';
require __DIR__ . '/inc/audios_ia.php';
require __DIR__ . '/inc/subida_audios.php';   // SUB_MAX_BYTES
require __DIR__ . '/inc/subida_imagenes.php';

if (!admin_ok()) {
    http_response_code(403);
    cabecera('Acceso restringido'); ?>
    <h1 class="h3">Acceso restringido</h1>
    <p>Esta página es solo para el equipo investigador. <a href="admin.php">Entrar al panel</a></p>
    <?php pie(); exit;
}
$pdo = db();

function flash(string $tipo, string $texto): void { $_SESSION['img_flash'][] = [$tipo, $texto]; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';
    try {
        if (!$_POST && !empty($_SERVER['CONTENT_LENGTH'])) {
            flash('danger', 'Los archivos superan el tamaño permitido. Sube menos imágenes a la vez (máximo 15 MB cada una).');
        } elseif (!csrf_valido()) {
            flash('danger', 'La sesión expiró. Intenta de nuevo.');
        } elseif ($accion === 'subir') {
            [$agregadas, $errores] = img_subir($pdo, $_FILES['imagenes'] ?? [], $_POST, 'admin');
            if ($agregadas) {
                flash('success', 'Imágenes agregadas: ' . implode(', ', $agregadas) . '.');
                [$ok, $msg] = img_sincronizar_github($pdo);
                flash($ok ? 'success' : 'warning', $msg);
            }
            foreach ($errores as $e_) flash('danger', $e_);
        } elseif ($accion === 'retirar' || $accion === 'reactivar') {
            $n = img_retirar($pdo, (array) ($_POST['items'] ?? []), $accion === 'retirar');
            flash($n ? 'success' : 'warning', $n ? "$n imagen(es) " . ($accion === 'retirar' ? 'retirada(s) del banco (se conserva su historial).' : 'reactivada(s).') : 'No seleccionaste ninguna imagen.');
        } elseif ($accion === 'eliminar') {
            [$el, $rech] = img_eliminar($pdo, (array) ($_POST['items'] ?? []));
            if ($el) {
                flash('success', 'Eliminadas: ' . implode(', ', $el) . '. Sus números quedaron libres.');
                [$ok, $msg] = img_sincronizar_github($pdo);
                flash($ok ? 'success' : 'warning', $msg);
            }
            foreach ($rech as $r) flash('warning', $r);
            if (!$el && !$rech) flash('warning', 'No seleccionaste ninguna imagen.');
        } elseif ($accion === 'sincronizar') {
            [$ok, $msg] = img_sincronizar_github($pdo);
            flash($ok ? 'success' : 'warning', $msg);
        }
    } catch (Throwable $ex) {
        error_log('admin_imagenes: ' . $ex->getMessage());
        flash('danger', 'No se pudo completar la acción: ' . $ex->getMessage());
    }
    header('Location: admin_imagenes.php'); exit;
}

$mensajes = $_SESSION['img_flash'] ?? []; unset($_SESSION['img_flash']);
$items = $pdo->query("SELECT i.id, i.codigo, i.etiqueta, i.subtipo, i.herramienta, i.archivo, i.activo, i.retirado,
                             (SELECT COUNT(*) FROM respuestas r WHERE r.item_id = i.id) AS respuestas,
                             (SELECT octet_length(d.datos) FROM item_audio_datos d WHERE d.item_id = i.id) AS bytes
                      FROM items i WHERE i.tipo = 'imagen' ORDER BY i.codigo")->fetchAll();

cabecera('Imágenes del banco'); ?>
<h1 class="h3">Imágenes del banco</h1>
<p class="d-flex flex-wrap align-items-center gap-3"><a class="btn btn-outline-dark" href="items.php">← Volver a Ítems</a> <a href="admin_analisis.php?tipo=imagen">Análisis técnico</a></p>
<?php foreach ($mensajes as [$tipo, $texto]): ?><div class="alert alert-<?= e($tipo) ?>" role="status"><?= e($texto) ?></div><?php endforeach; ?>
<ul class="small"><li>GitHub: <?= aia_github_ok() ? 'configurado' : '<strong>sin configurar</strong>; las imágenes se guardan solo en Neon hasta configurarlo' ?>.</li></ul>

<form method="post" enctype="multipart/form-data" class="border rounded p-3 mb-4 row g-3 mx-0">
  <input type="hidden" name="accion" value="subir"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <div class="col-12"><label class="form-label fw-semibold" for="imagenes">Agregar imágenes</label>
    <input class="form-control" type="file" id="imagenes" name="imagenes[]" multiple required accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
    <div class="form-text">Hasta <?= IMG_MAX_ARCHIVOS ?> imágenes de 15 MB. Se convierten a JPEG de máximo <?= IMG_LADO ?> px, sin metadatos, y reciben el primer número libre. Guarda aparte los archivos originales como evidencia.</div></div>
  <div class="col-md-4"><label class="form-label" for="etiqueta">Son imágenes…</label>
    <select class="form-select" id="etiqueta" name="etiqueta" required><option value="">Elegir</option><option value="ia">Generadas con IA</option><option value="real">Reales</option></select></div>
  <div class="col-md-4"><label class="form-label" for="subtipo">Contenido</label>
    <select class="form-select" id="subtipo" name="subtipo"><option value="rostro">Rostro</option><option value="otro">Otro tipo</option></select></div>
  <div class="col-md-4"><label class="form-label" for="herramienta">Herramienta (si son IA)</label>
    <select class="form-select" id="herramienta" name="herramienta"><?php foreach (IMG_HERRAMIENTAS as $h): ?><option><?= e($h) ?></option><?php endforeach; ?></select></div>
  <div class="col-md-8"><label class="form-label" for="fuente">Fuente (si son reales)</label>
    <input class="form-control" id="fuente" name="fuente" maxlength="30" placeholder="p. ej. Foto propia"></div>
  <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" name="cuadrada" value="1" id="cuadrada">
    <label class="form-check-label small" for="cuadrada">Recortar al centro en forma cuadrada (revisa que no se corte nada importante)</label></div></div>
  <div class="col-12"><button class="btn btn-primary" type="submit">Subir imágenes</button></div>
</form>

<?php foreach (['ia' => 'Generadas con IA (001 a 050)', 'real' => 'Reales (051 a 100)'] as $et => $titulo):
    $grupo = array_filter($items, fn($i) => $i['etiqueta'] === $et); ?>
<h2 class="h5 mt-4"><?= e($titulo) ?></h2>
<?php if (!$grupo): ?><p class="text-muted">Todavía no hay imágenes.</p><?php continue; endif; ?>
<form method="post">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <div class="table-responsive"><table class="table table-sm table-striped align-middle">
    <caption>Imágenes <?= $et === 'ia' ? 'con etiqueta IA' : 'con etiqueta real' ?></caption>
    <thead><tr><th scope="col"><span class="visually-hidden">Seleccionar</span></th><th scope="col">Vista</th><th scope="col">Código</th><th scope="col">Contenido</th><th scope="col">Origen</th><th scope="col">Archivo</th><th scope="col">Respuestas</th><th scope="col">Estado</th></tr></thead><tbody>
    <?php foreach ($grupo as $a): $ruta = __DIR__ . '/items/' . $a['archivo']; $bytes = $a['bytes'] ?? (is_file($ruta) ? filesize($ruta) : 0); ?>
      <tr><td><input class="form-check-input" type="checkbox" name="items[]" value="<?= (int) $a['id'] ?>" aria-label="Seleccionar <?= e($a['codigo']) ?>"></td>
        <td><a href="<?= e(ruta_item($a['archivo'])) ?>" target="_blank" rel="noopener"><img src="<?= e(miniatura($a['archivo'])) ?>" alt="<?= e($a['codigo']) ?>" width="64" height="64" style="object-fit:cover" class="rounded" loading="lazy"></a></td>
        <th scope="row"><?= e($a['codigo']) ?></th><td><?= ['rostro' => 'Rostro', 'otro' => 'Otro'][$a['subtipo'] ?? ''] ?? 'Sin indicar' ?></td><td><?= e((string) $a['herramienta']) ?></td>
        <td><?= e($a['archivo']) ?><div class="small text-muted"><?= number_format($bytes / 1024, 0, ',', '.') ?> KB</div></td>
        <td><?= (int) $a['respuestas'] ?></td><td><?= $a['retirado'] ? 'Retirada' : ($a['activo'] ? 'Activa' : 'Inactiva') ?></td></tr>
    <?php endforeach; ?></tbody></table></div>
  <p class="d-flex flex-wrap gap-2">
    <button class="btn btn-outline-dark" type="submit" name="accion" value="retirar">Retirar del banco</button>
    <button class="btn btn-outline-dark" type="submit" name="accion" value="reactivar">Reactivar</button>
    <button class="btn btn-outline-danger" type="submit" name="accion" value="eliminar" onclick="return confirm('¿Eliminar las imágenes seleccionadas? No se puede deshacer.');">Eliminar</button>
    <button class="btn btn-outline-primary" type="submit" name="accion" value="sincronizar">Sincronizar con GitHub</button>
  </p>
</form>
<?php endforeach; ?>
<?php pie();
