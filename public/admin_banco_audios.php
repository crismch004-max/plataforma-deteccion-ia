<?php
// Gestión de audios generados con IA (solo administrador): generar con ElevenLabs o Google Cloud Text-to-Speech, escuchar, aprobar,
// retirar o eliminar, con Neon y GitHub sincronizados. Los audios reales se muestran aparte y no se pueden modificar aquí.
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/admin.php';
require __DIR__ . '/inc/banco.php';
require __DIR__ . '/inc/test.php';
require __DIR__ . '/inc/audios_ia.php';
require __DIR__ . '/inc/estudio_audio.php';

if (!admin_ok()) {
    http_response_code(403);
    cabecera('Acceso restringido'); ?>
    <h1 class="h3">Acceso restringido</h1>
    <p>Esta página es solo para el equipo investigador. <a href="admin.php">Entrar al panel</a></p>
    <?php pie(); exit;
}
$pdo = db();

// Reproducción de un borrador (solo administrador)
if (isset($_GET['borrador'])) {
    $columna = (($_GET['v'] ?? '') === 'editado' && ed_disponible($pdo)) ? 'COALESCE(editado, datos)' : 'datos';
    $st = $pdo->prepare("SELECT mime, $columna AS datos FROM audio_borradores WHERE id = ?");
    $st->execute([(int) $_GET['borrador']]);
    $b = $st->fetch();
    if (!$b) { http_response_code(404); exit; }
    aia_enviar_bytes(aia_leer_lob($b['datos']), $b['mime']);
}

function flash(string $tipo, string $texto): void { $_SESSION['aia_flash'][] = [$tipo, $texto]; }

// Peticiones sin recarga de la pantalla de creación (estudio.js)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (!csrf_valido()) throw new RuntimeException('La sesión expiró. Recarga la página.');
        echo json_encode(['ok' => true, 'audio' => est_ajax($pdo, (string) ($_POST['accion'] ?? ''))]);
    } catch (Throwable $ex) {
        error_log('admin_banco_audios: ' . $ex->getMessage());
        echo json_encode(['ok' => false, 'error' => $ex->getMessage()]);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';
    $destino = 'admin_banco_audios.php';
    try {
        if (!csrf_valido()) {
            flash('danger', 'La sesión expiró. Intenta de nuevo.');
        } elseif ($accion === 'generar') {
            $textos = array_values(array_filter(array_map(fn($l) => trim(preg_replace('/\s+/u', ' ', $l)), preg_split('/\R/u', (string) ($_POST['textos'] ?? ''))), fn($l) => $l !== ''));
            if (!$textos) { flash('warning', 'Escribe al menos un texto.'); }
            else {
                if (count($textos) > AIA_MAX_LOTE) { flash('warning', 'Se generarán solo los primeros ' . AIA_MAX_LOTE . ' textos.'); }
                $genero = '';
                foreach (aia_voces() as $v) { if ($v['nombre'] === ($_POST['voz'] ?? '')) { $genero = $v['genero']; } }
                [$n, $errores] = aia_generar($pdo, $textos, (string) ($_POST['idioma'] ?? ''), (string) ($_POST['voz'] ?? ''), $genero,
                                             (float) ($_POST['velocidad'] ?? 1), (float) ($_POST['tono'] ?? 0), $_POST);
                if ($n) { flash('success', "Se generaron $n borrador(es). Escúchalos y apruébalos para incorporarlos al banco."); }
                foreach ($errores as $e_) { flash('danger', $e_); }
            }
        } elseif ($accion === 'previsualizar' || $accion === 'restaurar') {
            $id = (int) ($_POST['borrador'] ?? 0);
            if (!ed_disponible($pdo)) { flash('warning', 'Primero ejecuta sql/migracion_efectos.sql en la base de datos.'); }
            elseif ($accion === 'restaurar') { ed_restaurar($pdo, $id); flash('success', 'Borrador restaurado al audio original.'); }
            else { ed_previsualizar($pdo, $id, ed_params($_POST)); flash('success', 'Cambios aplicados. Escucha el borrador antes de aprobar.'); }
            $destino = 'admin_banco_audios.php?abrir=' . $id . '#editar-' . $id;
        } elseif (isset($_POST['editar_item'])) {
            $destino = 'admin_banco_audios.php?abrir=' . est_copiar($pdo, (int) $_POST['editar_item']) . '#estudio';
        } elseif ($accion === 'aprobar') {
            $r = aia_aprobar($pdo, (array) ($_POST['borradores'] ?? []), 'admin');
            flash('success', 'Incorporados al banco: ' . implode(', ', $r['codigos']) . '. Quedaron guardados en Neon.');
            if ($r['aviso']) { flash('warning', $r['aviso']); }
            if (!empty($_POST['retirar_origen']) && aia_retirar($pdo, [(int) $_POST['retirar_origen']], true)) { flash('success', 'El audio anterior quedó retirado del banco.'); }
            [$ok, $msg] = aia_sincronizar_github($pdo);
            flash($ok ? 'success' : 'warning', $msg);
        } elseif ($accion === 'descartar') {
            $ids = array_values(array_filter(array_map('intval', (array) ($_POST['borradores'] ?? []))));
            if ($ids) { $pdo->prepare('DELETE FROM audio_borradores WHERE id = ANY (?::int[])')->execute(['{' . implode(',', $ids) . '}']); flash('success', 'Audio descartado.'); }
            else { flash('warning', 'No seleccionaste ningún borrador.'); }
        } elseif ($accion === 'retirar' || $accion === 'reactivar') {
            $n = aia_retirar($pdo, (array) ($_POST['items'] ?? []), $accion === 'retirar');
            flash($n ? 'success' : 'warning', $n ? ($accion === 'retirar' ? "$n audio(s) retirado(s) del banco (se conserva su historial)." : "$n audio(s) reactivado(s).") : 'No se modificó ningún audio.');
        } elseif ($accion === 'eliminar') {
            [$el, $rech] = aia_eliminar($pdo, (array) ($_POST['items'] ?? []));
            if ($el) {
                flash('success', 'Eliminados de Neon: ' . implode(', ', $el) . '.');
                [$ok, $msg] = aia_sincronizar_github($pdo);
                flash($ok ? 'success' : 'warning', $msg);
            }
            foreach ($rech as $r) { flash('warning', $r); }
            if (!$el && !$rech) { flash('warning', 'No seleccionaste ningún audio.'); }
        } elseif ($accion === 'sincronizar') {
            [$ok, $msg] = aia_sincronizar_github($pdo);
            flash($ok ? 'success' : 'warning', $msg);
        }
    } catch (Throwable $ex) {
        error_log('admin_banco_audios: ' . $ex->getMessage());
        flash('danger', 'No se pudo completar la acción: ' . $ex->getMessage());
    }
    header('Location: ' . $destino); exit;
}

$mensajes = $_SESSION['aia_flash'] ?? []; unset($_SESSION['aia_flash']);

$voces = []; $error_voces = '';
if (aia_tts_ok()) {
    try { $voces = aia_voces(isset($_GET['actualizar_voces'])); } catch (Throwable $ex) { $error_voces = $ex->getMessage(); }
}
$idiomas = [];
$titulos = [];   // nombre legible de las voces de ElevenLabs (su identificador no dice nada)
foreach ($voces as $v) { $idiomas[$v['idioma']] = aia_nombre_idioma($v['idioma']); if (isset($v['titulo'])) { $titulos[$v['nombre']] = $v['titulo']; } }
if (!empty($GLOBALS['aia_aviso_voces'])) { $mensajes[] = ['warning', $GLOBALS['aia_aviso_voces']]; }

$error_bd = '';
$borradores = $ia = $reales = $registro = []; $uso = 0; $huerfanos = [];
try {
    $extra = (ed_disponible($pdo) ? ', edicion, md5(editado) AS marca' : '') . (aia_hay_ajustes($pdo) ? ', ajustes' : '');
    $borradores = $pdo->query("SELECT id, texto, idioma, voz, genero, velocidad, tono, caracteres, creado_en$extra FROM audio_borradores ORDER BY id")->fetchAll();
    $uso = aia_uso_mes($pdo);
    $consulta = "SELECT i.id, i.codigo, i.archivo, i.activo, i.retirado, i.herramienta, i.detalle,
                        (SELECT COUNT(*) FROM respuestas r WHERE r.item_id = i.id) AS respuestas,
                        EXISTS (SELECT 1 FROM item_audio_datos d WHERE d.item_id = i.id) AS en_neon,
                        g.github_estado, g.github_error, g.texto, g.voz, g.idioma
                 FROM items i LEFT JOIN audio_ia_registro g ON g.item_id = i.id
                 WHERE i.tipo = 'audio' AND i.etiqueta = ? ORDER BY i.codigo";
    $st = $pdo->prepare($consulta); $st->execute(['ia']); $ia = $st->fetchAll();
    $st->execute(['real']); $reales = $st->fetchAll();
    $registro = $pdo->query("SELECT codigo, estado, github_estado, github_error FROM audio_ia_registro WHERE github_estado <> 'ok' ORDER BY numero")->fetchAll();
    if (aia_github_ok()) {
        try {
            $enGit = aia_gh_listar();
            $conocidos = [];
            foreach ($pdo->query("SELECT codigo FROM items WHERE tipo = 'audio' UNION SELECT codigo FROM audio_ia_registro")->fetchAll(PDO::FETCH_COLUMN) as $c) { $conocidos[$c] = true; }
            foreach (array_keys($enGit) as $nombre) {
                if (preg_match('/^(\d{1,4})\./', $nombre, $m) && !isset($conocidos[aia_codigo((int) $m[1])])) { $huerfanos[] = $nombre; }
            }
        } catch (Throwable $ex) { $error_gh = $ex->getMessage(); }
    }
} catch (Throwable $ex) {
    error_log('admin_banco_audios: ' . $ex->getMessage());
    $error_bd = 'Faltan tablas del módulo. Ejecuta sql/migracion_p1.sql y sql/migracion_p3.sql en la base de datos.';
}
$limite = aia_limite_mensual();
$proximo = null;
if (!$error_bd) { try { [$ext] = aia_numeros_externos(); $proximo = aia_codigo(aia_siguientes_numeros($pdo, 1, $ext)[0]); } catch (Throwable $ex) { $proximo = null; } }

cabecera('Audios generados con IA'); ?>
<h1 class="h3">Audios generados con IA</h1>
<p><a href="admin.php">← Volver al panel</a> · <a href="admin_analisis.php?tipo=audio">Análisis técnico</a></p>

<?php foreach ($mensajes as [$tipo, $texto]): ?><div class="alert alert-<?= e($tipo) ?>" role="status"><?= e($texto) ?></div><?php endforeach; ?>
<?php if ($error_bd): ?><div class="alert alert-warning" role="alert"><?= e($error_bd) ?></div><?php pie(); exit; endif; ?>

<div class="alert alert-secondary" role="note">
  Aquí solo se gestionan audios <strong>generados con IA</strong> (números reservados a la IA). Los audios reales se listan al final, solo para consulta.
  Cada audio aprobado se guarda en <strong>Neon</strong> y se sube a <strong>GitHub</strong>
  (<code><?= e(AIA_RUTA_REPO) ?>/NNN.mp3</code>); el siguiente número libre<?= $proximo ? ' es <strong>' . e($proximo) . '</strong>' : '' ?> y se asigna solo al aprobar.
  Esto no cambia cómo se arman las evaluaciones: un audio aprobado entra al banco como cualquier otro.
</div>
<ul class="small">
  <li>ElevenLabs: <?= el_ok() ? 'configurado' : '<strong>sin configurar</strong> (falta la variable ELEVENLABS_API_KEY)' ?>.</li>
  <li>Google Text-to-Speech: <?= aia_google_ok() ? 'configurado' : '<strong>sin configurar</strong> (falta la variable GOOGLE_TTS_API_KEY)' ?>.
      Caracteres enviados este mes: <?= number_format($uso, 0, ',', '.') ?> de <?= number_format($limite, 0, ',', '.') ?> (tope propio; la cuota gratuita de Google depende del tipo de voz).</li>
  <li>GitHub: <?= aia_github_ok() ? 'configurado (' . e(aia_env('GITHUB_REPO')) . ', rama ' . e(aia_rama()) . ')' : '<strong>sin configurar</strong> (faltan GITHUB_TOKEN y GITHUB_REPO); los audios se guardan solo en Neon hasta configurarlo' ?>.</li>
</ul>

<?php if ($error_voces): ?><div class="alert alert-danger" role="alert"><?= e($error_voces) ?></div><?php endif; ?>
<?php if (!aia_tts_ok()): ?>
  <div class="alert alert-info" role="status">Configura ELEVENLABS_API_KEY (o GOOGLE_TTS_API_KEY) en Render para generar audios.</div>
<?php elseif ($voces): ?>
  <?php est_vista($pdo, $voces, $idiomas, $borradores, isset($_GET['abrir']) ? est_estado($pdo, (int) $_GET['abrir']) : null); ?>
  <script>
  (function () {
    var idioma = document.getElementById('idioma'), voz = document.getElementById('voz');
    var todas = Array.prototype.slice.call(voz.options), elegida = voz.value;
    function filtrar() {
      voz.innerHTML = '';
      todas.forEach(function (o) { if (o.getAttribute('data-idioma') === idioma.value) voz.appendChild(o); });
    }
    idioma.addEventListener('change', filtrar); filtrar(); voz.value = elegida;
    if (voz.selectedIndex < 0) voz.selectedIndex = 0;
  })();
  </script>
  <?php foreach (['efectos', 'voces', 'estudio'] as $js): ?>
    <script src="assets/<?= $js ?>.js?v=<?= (int) @filemtime(__DIR__ . '/assets/' . $js . '.js') ?>"></script>
  <?php endforeach; ?>
<?php endif; ?>

<h2 class="h5 mt-5">Audios generados con IA en el banco</h2>
<?php if ($registro): ?>
  <div class="alert alert-warning" role="alert">Hay <?= count($registro) ?> cambio(s) pendientes de sincronizar con GitHub:
    <?= e(implode(', ', array_map(fn($r) => $r['codigo'] . ($r['estado'] === 'eliminado' ? ' (borrar)' : ' (subir)') . ($r['github_error'] ? ' - ' . $r['github_error'] : ''), $registro))) ?></div>
<?php endif; ?>
<?php if ($huerfanos): ?><div class="alert alert-info" role="note">En GitHub hay archivos sin registro en Neon: <?= e(implode(', ', $huerfanos)) ?>. Se sincronizan al desplegar el sitio (la sincronización automática del banco los registra).</div><?php endif; ?>
<?php if (isset($error_gh)): ?><div class="alert alert-warning" role="alert">No se pudo consultar GitHub: <?= e($error_gh) ?></div><?php endif; ?>
<?php if (!$ia): ?><p class="text-muted">Todavía no hay audios IA en el banco.</p>
<?php else: ?>
<form method="post" id="form-ia">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <div class="table-responsive"><table class="table table-sm table-striped align-middle">
    <caption>Audios con etiqueta IA</caption>
    <thead><tr><th scope="col"><span class="visually-hidden">Seleccionar</span></th><th scope="col">Código</th><th scope="col">Archivo</th><th scope="col">Audio</th><th scope="col">Origen / voz</th><th scope="col">Neon</th><th scope="col">GitHub</th><th scope="col">Respuestas</th><th scope="col">Estado</th><th scope="col">Editar</th></tr></thead><tbody>
    <?php foreach ($ia as $a): ?>
      <tr><td><input class="form-check-input" type="checkbox" name="items[]" value="<?= (int) $a['id'] ?>" aria-label="Seleccionar <?= e($a['codigo']) ?>"></td>
        <th scope="row"><?= e($a['codigo']) ?></th><td><?= e($a['archivo']) ?></td>
        <td><audio controls preload="none" src="<?= e(ruta_item($a['archivo'])) ?>" style="max-width:220px"></audio></td>
        <td><?= e((string) ($titulos[$a['voz'] ?? ''] ?? ($a['voz'] ?: $a['herramienta']))) ?></td>
        <td><?= $a['en_neon'] ? 'Sí' : 'Solo en carpeta' ?></td>
        <td><?= $a['github_estado'] === null ? 'En el repositorio' : ($a['github_estado'] === 'ok' ? 'Sincronizado' : ($a['github_estado'] === 'error' ? 'Error' : 'Pendiente')) ?></td>
        <td><?= (int) $a['respuestas'] ?></td>
        <td><?= $a['retirado'] ? 'Retirado' : ($a['activo'] ? 'Activo' : 'Inactivo') ?></td>
        <td><button class="btn btn-sm btn-outline-primary" type="submit" name="editar_item" value="<?= (int) $a['id'] ?>" aria-label="Editar <?= e($a['codigo']) ?>">Editar</button></td></tr>
    <?php endforeach; ?></tbody></table></div>
  <p class="d-flex flex-wrap gap-2">
    <button class="btn btn-outline-dark" type="submit" name="accion" value="retirar">Retirar del banco</button>
    <button class="btn btn-outline-dark" type="submit" name="accion" value="reactivar">Reactivar</button>
    <button class="btn btn-outline-danger" type="submit" name="accion" value="eliminar" onclick="return confirm('¿Eliminar los audios seleccionados de Neon y de GitHub? No se puede deshacer.');">Eliminar</button>
    <button class="btn btn-outline-primary" type="submit" name="accion" value="sincronizar">Sincronizar con GitHub</button>
  </p>
  <p class="small text-muted">Un audio que ya se usó en evaluaciones no se elimina (se conserva el historial de respuestas): retíralo para sacarlo del banco.</p>
</form>
<?php endif; ?>

<h2 class="h5 mt-4">Audios reales (solo consulta)</h2>
<div class="table-responsive"><table class="table table-sm align-middle">
  <caption>Los audios reales no se agregan, retiran ni eliminan desde este módulo</caption>
  <thead><tr><th scope="col">Código</th><th scope="col">Archivo</th><th scope="col">Audio</th><th scope="col">Respuestas</th><th scope="col">Estado</th></tr></thead><tbody>
  <?php foreach ($reales as $a): ?>
    <tr><th scope="row"><?= e($a['codigo']) ?></th><td><?= e($a['archivo']) ?></td>
      <td><audio controls preload="none" src="<?= e(ruta_item($a['archivo'])) ?>" style="max-width:220px"></audio></td>
      <td><?= (int) $a['respuestas'] ?></td><td><?= $a['activo'] ? 'Activo' : 'Inactivo' ?></td></tr>
  <?php endforeach; ?></tbody></table></div>
<?php pie();
