<?php
// Gestión de audios generados con IA (solo administrador): generar con ElevenLabs o Google Cloud Text-to-Speech, escuchar, aprobar,
// retirar o eliminar, con Neon y GitHub sincronizados. Los audios reales se muestran aparte y no se pueden modificar aquí.
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/admin.php';
require __DIR__ . '/inc/banco.php';
require __DIR__ . '/inc/test.php';
require __DIR__ . '/inc/audios_ia.php';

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
        } elseif ($accion === 'aprobar') {
            $r = aia_aprobar($pdo, (array) ($_POST['borradores'] ?? []), 'admin');
            flash('success', 'Incorporados al banco: ' . implode(', ', $r['codigos']) . '. Quedaron guardados en Neon.');
            if ($r['aviso']) { flash('warning', $r['aviso']); }
            [$ok, $msg] = aia_sincronizar_github($pdo);
            flash($ok ? 'success' : 'warning', $msg);
        } elseif ($accion === 'descartar') {
            $ids = array_values(array_filter(array_map('intval', (array) ($_POST['borradores'] ?? []))));
            if ($ids) { $pdo->prepare('DELETE FROM audio_borradores WHERE id = ANY (?::int[])')->execute(['{' . implode(',', $ids) . '}']); flash('success', 'Borradores descartados.'); }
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
<p><a href="admin.php">← Volver al panel</a> · <a href="admin_audios.php">Análisis técnico de audios</a></p>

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

<h2 class="h5 mt-4">1. Generar audios</h2>
<?php if ($error_voces): ?><div class="alert alert-danger" role="alert"><?= e($error_voces) ?></div><?php endif; ?>
<?php if (!aia_tts_ok()): ?>
  <div class="alert alert-info" role="status">Configura ELEVENLABS_API_KEY (o GOOGLE_TTS_API_KEY) en Render para generar audios.</div>
<?php elseif ($voces): ?>
<form method="post" class="row g-3 mb-4" id="form-generar">
  <input type="hidden" name="accion" value="generar"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <div class="col-12">
    <label class="form-label" for="textos">Textos (uno por línea, hasta <?= AIA_MAX_LOTE ?>; cada uno genera un audio)</label>
    <textarea class="form-control" id="textos" name="textos" rows="4" maxlength="<?= AIA_MAX_LOTE * (AIA_MAX_CARACTERES + 2) ?>" required></textarea>
    <div class="form-text">Máximo <?= AIA_MAX_CARACTERES ?> caracteres por texto. Usa textos parecidos en tipo y duración a los de los audios reales.</div>
  </div>
  <div class="col-md-4"><label class="form-label" for="idioma">Acento / variante</label>
    <select class="form-select" id="idioma" name="idioma"><?php foreach ($idiomas as $cod => $nom): ?><option value="<?= e($cod) ?>"><?= e($nom) ?></option><?php endforeach; ?></select></div>
  <div class="col-md-4"><label class="form-label" for="voz">Voz</label>
    <select class="form-select" id="voz" name="voz"><?php foreach ($voces as $v): ?>
      <?php $marca = ['si' => '', 'no' => ' · requiere plan de pago', 'pago' => ' · voz de biblioteca'][$v['disponible'] ?? 'si']; ?>
      <option value="<?= e($v['nombre']) ?>" data-idioma="<?= e($v['idioma']) ?>" data-info="<?= e($v['info'] ?? '') ?>" data-muestra="<?= e($v['muestra'] ?? '') ?>" data-estado="<?= e(!isset($v['disponible']) ? '' : ($v['disponible'] === 'no' ? 'Requiere plan de pago' : ($v['disponible'] === 'pago' ? 'Voz de biblioteca: necesita plan de pago para usarse por API' : (!empty($v['plan_gratis']) ? 'Disponible en tu plan gratuito' : 'Disponible en tu cuenta')))) ?>"<?= ($v['disponible'] ?? '') === 'no' ? ' disabled' : '' ?>><?= e(($v['titulo'] ?? $v['nombre']) . ' · ' . ($v['genero'] === 'female' ? 'femenina' : ($v['genero'] === 'male' ? 'masculina' : $v['genero'])) . ' · ' . $v['tipo'] . $marca) ?></option>
    <?php endforeach; ?></select>
    <div class="form-text">★ = español latinoamericano. <a href="admin_banco_audios.php?actualizar_voces=1">Actualizar lista</a></div></div>
  <div class="col-6 col-md-2"><label class="form-label" for="velocidad">Velocidad</label>
    <input class="form-control" type="number" id="velocidad" name="velocidad" value="1" min="0.7" max="1.3" step="0.05"></div>
  <div class="col-6 col-md-2"><label class="form-label" for="tono">Tono</label>
    <input class="form-control" type="number" id="tono" name="tono" value="0" min="-6" max="6" step="1"><div class="form-text">No aplica a ElevenLabs ni a voces Chirp.</div></div>
  <?php if (el_ok()): ?>
  <div class="col-12" id="voz-ficha" hidden>
    <div class="border rounded p-2 small"><strong id="voz-estado"></strong><div id="voz-info" class="text-muted"></div><audio controls preload="none" id="voz-muestra" class="mt-1" hidden></audio></div>
  </div>
  <fieldset class="col-12" id="interpretacion">
    <legend class="fs-6 fw-semibold">Interpretación (ElevenLabs)</legend>
    <div class="row g-3">
      <div class="col-md-6"><label class="form-label" for="modelo">Modelo</label>
        <select class="form-select" id="modelo" name="modelo"><?php foreach (EL_MODELOS as $k => $t): ?><option value="<?= e($k) ?>"<?= $k === el_modelo_defecto() ? ' selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select></div>
      <div class="col-md-6"><label class="form-label" for="forma">Forma de hablar (se combina con la emoción)</label>
        <select class="form-select" id="forma" name="forma"><?php foreach (EL_FORMAS as $k => [$t]): ?><option value="<?= e($k) ?>"><?= e($t) ?></option><?php endforeach; ?></select></div>
      <div class="col-12">
        <div class="form-label">Emoción</div>
        <div class="d-flex flex-wrap gap-2">
          <?php foreach (EL_EMOCIONES as $k => [$t, , $est, $vel]): ?>
            <input type="radio" class="btn-check" name="emocion" id="emo_<?= $k ?>" value="<?= $k ?>" data-estabilidad="<?= $est ?>" data-velocidad="<?= $vel ?>"<?= $k === 'neutral' ? ' checked' : '' ?>>
            <label class="btn btn-sm btn-outline-dark" for="emo_<?= $k ?>"><?= e($t) ?></label>
          <?php endforeach; ?>
        </div>
        <div class="form-text" id="aviso-modelo"></div>
      </div>
      <div class="col-md-4"><label class="form-label small d-flex justify-content-between" for="estabilidad"><span>Estabilidad (menos = más expresiva)</span><output for="estabilidad">0.5</output></label>
        <input type="range" class="form-range" id="estabilidad" name="estabilidad" min="0" max="1" step="0.05" value="0.5"></div>
      <div class="col-md-4"><label class="form-label small d-flex justify-content-between" for="similitud"><span>Parecido a la voz original</span><output for="similitud">0.75</output></label>
        <input type="range" class="form-range" id="similitud" name="similitud" min="0" max="1" step="0.05" value="0.75"></div>
      <div class="col-md-4"><label class="form-label small d-flex justify-content-between" for="estilo"><span>Exageración del estilo (solo v2)</span><output for="estilo">0</output></label>
        <input type="range" class="form-range" id="estilo" name="estilo" min="0" max="1" step="0.05" value="0"></div>
    </div>
    <div class="form-text">Para pausas naturales usa puntos suspensivos y comas, y escribe como se habla: «Oye... al final no voy a poder ir, ¿ya?».</div>
  </fieldset>
  <?php endif; ?>
  <div class="col-12"><button class="btn btn-primary" type="submit">Generar borradores</button></div>
</form>
<script>
(function () {
  var idioma = document.getElementById('idioma'), voz = document.getElementById('voz');
  if (!idioma || !voz) return;
  var todas = Array.prototype.slice.call(voz.options);
  function filtrar() {
    voz.innerHTML = '';
    todas.forEach(function (o) { if (o.getAttribute('data-idioma') === idioma.value) voz.appendChild(o); });
  }
  idioma.addEventListener('change', filtrar); filtrar();
})();
</script>
<script src="assets/voces.js?v=<?= (int) @filemtime(__DIR__ . '/assets/voces.js') ?>"></script>
<?php endif; ?>

<h2 class="h5 mt-4">2. Borradores</h2>
<?php if (!$borradores): ?><p class="text-muted">No hay borradores pendientes.</p>
<?php else: ?>
  <p class="small text-muted">Todavía no son parte del banco y no tienen código: se les asigna al aprobarlos. Puedes editarlos y volver a escucharlos antes. Los ajustes de edición se aplican sobre el original, que no se modifica.</p>
  <?php if (!ed_disponible($pdo)): ?><div class="alert alert-info" role="status">Para editar audios, ejecuta <code>sql/migracion_efectos.sql</code> en la base de datos.</div><?php endif; ?>
  <?php foreach ($borradores as $i => $b): $sel = 'sel_' . (int) $b['id']; ?>
    <div class="border rounded p-3 mb-3">
      <div class="form-check">
        <input class="form-check-input" type="checkbox" name="borradores[]" value="<?= (int) $b['id'] ?>" id="<?= $sel ?>" form="form-borradores">
        <label class="form-check-label fw-semibold" for="<?= $sel ?>">Borrador <?= $i + 1 ?> (sin código)<?= empty($b['edicion']) ? '' : ' <span class="badge text-bg-warning">modificado: se aprobará esta versión</span>' ?></label>
      </div>
      <p class="mb-1"><?= e($b['texto']) ?></p>
      <p class="small text-muted mb-2"><?= e($titulos[$b['voz']] ?? $b['voz']) ?> · <?= (int) $b['caracteres'] ?> caracteres<?= empty($b['ajustes']) ? ' · vel. ' . e((string) $b['velocidad']) . ' · tono ' . e((string) $b['tono']) : ' · ' . e((string) $b['ajustes']) ?></p>
      <audio controls preload="none" src="admin_banco_audios.php?borrador=<?= (int) $b['id'] ?><?= empty($b['edicion']) ? '' : '&amp;v=editado&amp;h=' . e((string) $b['marca']) ?>" style="max-width:100%"></audio>
      <?php if (ed_disponible($pdo)) { ed_editor($b, (int) ($_GET['abrir'] ?? 0) === (int) $b['id']); } ?>
    </div>
  <?php endforeach; ?>
  <form method="post" id="form-borradores">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <p class="d-flex flex-wrap gap-2 mb-2"><button class="btn btn-success" type="submit" name="accion" value="aprobar">Aprobar e incorporar al banco</button></p>
    <p><button class="btn btn-outline-danger" type="submit" name="accion" value="descartar">Descartar seleccionados</button></p>
  </form>
  <script src="assets/efectos.js?v=<?= (int) @filemtime(__DIR__ . '/assets/efectos.js') ?>"></script>
<?php endif; ?>

<h2 class="h5 mt-4">3. Audios generados con IA en el banco</h2>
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
    <thead><tr><th scope="col"><span class="visually-hidden">Seleccionar</span></th><th scope="col">Código</th><th scope="col">Archivo</th><th scope="col">Audio</th><th scope="col">Origen / voz</th><th scope="col">Neon</th><th scope="col">GitHub</th><th scope="col">Respuestas</th><th scope="col">Estado</th></tr></thead><tbody>
    <?php foreach ($ia as $a): ?>
      <tr><td><input class="form-check-input" type="checkbox" name="items[]" value="<?= (int) $a['id'] ?>" aria-label="Seleccionar <?= e($a['codigo']) ?>"></td>
        <th scope="row"><?= e($a['codigo']) ?></th><td><?= e($a['archivo']) ?></td>
        <td><audio controls preload="none" src="<?= e(ruta_item($a['archivo'])) ?>" style="max-width:220px"></audio></td>
        <td><?= e((string) ($titulos[$a['voz'] ?? ''] ?? ($a['voz'] ?: $a['herramienta']))) ?></td>
        <td><?= $a['en_neon'] ? 'Sí' : 'Solo en carpeta' ?></td>
        <td><?= $a['github_estado'] === null ? 'En el repositorio' : ($a['github_estado'] === 'ok' ? 'Sincronizado' : ($a['github_estado'] === 'error' ? 'Error' : 'Pendiente')) ?></td>
        <td><?= (int) $a['respuestas'] ?></td>
        <td><?= $a['retirado'] ? 'Retirado' : ($a['activo'] ? 'Activo' : 'Inactivo') ?></td></tr>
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
