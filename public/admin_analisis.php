<?php
// Análisis técnico de audios e imágenes (solo administrador): qué arreglar en cada ítem y, plegado, el detalle técnico.
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/admin.php';
require __DIR__ . '/inc/analisis_items.php';
require __DIR__ . '/inc/banco.php';
require __DIR__ . '/inc/audios_ia.php';
require __DIR__ . '/inc/ajuste_audios.php';

if (!admin_ok()) {
    http_response_code(403);
    cabecera('Acceso restringido'); ?>
    <h1 class="h3">Acceso restringido</h1>
    <p>Esta página es solo para el equipo investigador. <a href="admin.php">Entrar al panel</a></p>
    <?php pie(); exit;
}
$pdo = db();
// Valores del formulario de «Ajustar», limitados a rangos razonables.
$num = fn($x, float $min, float $max): ?float => is_numeric($x) ? min($max, max($min, (float) $x)) : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $mensajes = [];
    try {
        if (!csrf_valido()) throw new RuntimeException('La sesión expiró. Intenta de nuevo.');
        @set_time_limit(300);
        $hechos = [];
        if (isset($_POST['deshacer'])) {
            $hechos[] = aj_deshacer($pdo, (int) $_POST['deshacer']);
            $mensajes[] = ['success', 'Se volvió al original: ' . $hechos[0] . '.'];
        } else {
            foreach ((array) ($_POST['guardar'] ?? []) as $id) {
                $it = aj_item($pdo, (int) $id);
                try {
                    aj_guardar($pdo, (int) $id, $num($_POST['db'][(int) $id] ?? null, -AJ_MAX_DB, AJ_MAX_DB) ?? 0, $num($_POST['max'][(int) $id] ?? null, 3, 600) ?? 600);
                    $hechos[] = $it['codigo'];
                } catch (Throwable $ex) { error_log('ajuste de audio: ' . $ex->getMessage()); $mensajes[] = ['danger', $ex->getMessage()]; }
            }
            if ($hechos) $mensajes[] = ['success', 'Ajustados y guardados: ' . implode(', ', $hechos) . '. El original se conserva.'];
            elseif (!$mensajes) $mensajes[] = ['warning', 'No marcaste ningún audio.'];
        }
        if ($hechos) { [$ok, $msg] = aia_sincronizar_github($pdo); $mensajes[] = [$ok ? 'success' : 'warning', $msg]; }
    } catch (Throwable $ex) {
        error_log('admin_analisis: ' . $ex->getMessage());
        $mensajes[] = ['danger', 'No se pudo completar la acción: ' . $ex->getMessage()];
    }
    $_SESSION['an_flash'] = $mensajes;
    header('Location: admin_analisis.php?tipo=audio'); exit;
}

csrf_token();   // se crea antes de cerrar la sesión
$mensajes = $_SESSION['an_flash'] ?? []; unset($_SESSION['an_flash']);
session_write_close();   // los espectrogramas se piden a la vez; sin esto se atienden de uno en uno

if (isset($_GET['ajustado'])) {   // vista previa: no guarda nada
    $item = aj_item($pdo, (int) $_GET['ajustado']);
    if (!$item) { http_response_code(404); exit; }
    try {
        aj_tabla($pdo);
        $f = aj_fuente($pdo, $item, null, null);
        $r = aj_procesar($f['bytes'], $f['an'], $num($_GET['db'] ?? null, -AJ_MAX_DB, AJ_MAX_DB) ?? 0, $num($_GET['max'] ?? null, 3, 600) ?? 600);
    } catch (Throwable $ex) { error_log('admin_analisis: ' . $ex->getMessage()); http_response_code(500); exit; }
    if (isset($_GET['info'])) {   // lo que se va a cambiar, para actualizar el texto al mover las barras
        header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
        echo json_encode(['cambios' => $r['cambios'], 'sin_pausa' => $r['sin_pausa']]); exit;
    }
    aia_enviar_bytes($r['mp3'], 'audio/mpeg');
}
if (isset($_GET['espectro'])) {
    $st = $pdo->prepare("SELECT id, tipo, archivo FROM items WHERE id = ? AND tipo = 'audio'");
    $st->execute([(int) $_GET['espectro']]);
    $item = $st->fetch();
    if (!$item) { http_response_code(404); exit; }
    try { $png = an_espectrograma($pdo, $item); }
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
$problemas = an_problemas($filas, $tipo);
$semaforo = an_marcar_solo(an_semaforo($validas, $tipo), $problemas);
$n_ia = count(array_filter($validas, fn($f) => $f['etiqueta'] === 'ia'));
$codigos = fn(callable $c): array => array_column(array_filter($validas, $c), 'codigo');
$extension = $codigos(function ($f) use ($tipo) {
    $ext = strtolower(pathinfo($f['archivo'], PATHINFO_EXTENSION));
    if ($tipo === 'imagen') return ($ext === 'jpg' ? 'jpeg' : $ext) !== strtolower($f['an']['formato']);
    $esperado = ['mp3' => 'mp3', 'wav' => 'wav', 'ogg' => 'ogg', 'm4a' => 'mov'][$ext] ?? '';
    return $esperado !== '' && $f['an']['contenedor'] !== $esperado;
});

$COLOR = ['rojo' => ['danger', 'Delata'], 'amarillo' => ['warning', 'Ojo'], 'verde' => ['success', 'Bien']];
$NIVEL = ['urgente' => ['danger', 'Urgente'], 'revisar' => ['warning', 'Revisar'], 'detalle' => ['secondary', 'Detalle']];
$arreglar = $detalles = [];   // lo que el participante puede notar, y lo que solo está en el archivo
foreach ($problemas as $codigo => $p) {
    foreach ($p['lista'] as $x) {
        if ($x['nivel'] === 'detalle') $detalles[$codigo] = ['etiqueta' => $p['etiqueta'], 'lista' => array_merge($detalles[$codigo]['lista'] ?? [], [$x])];
        else $arreglar[$codigo] = ['etiqueta' => $p['etiqueta'], 'lista' => array_merge($arreglar[$codigo]['lista'] ?? [], [$x])];
    }
}
// Qué puede corregir el botón en cada audio: [id => ['codigo' => , 'max' => segundos o null]].
$ajustables = [];
if ($tipo === 'audio') {
    foreach ($filas as $f) {
        foreach ($problemas[$f['codigo']]['lista'] ?? [] as $x) {
            if ($x['ajuste'] === null) continue;
            $ajustables[$f['id']] ??= ['codigo' => $f['codigo'], 'max' => null, 'fila' => $f];
            if ($x['rasgo'] === 'duracion') $ajustables[$f['id']]['max'] = $x['ajuste'];
        }
    }
}
$objetivo = $tipo === 'audio' ? aj_volumen_objetivo($validas) : null;
$ids_de = array_column(array_map(fn($id, $a) => ['id' => $id, 'codigo' => $a['codigo']], array_keys($ajustables), $ajustables), 'id', 'codigo');
$por_id = array_column($filas, null, 'id');   // en la vista previa se puede ajustar cualquier audio, tenga aviso o no
$pedidos = $tipo === 'audio' ? array_values(array_intersect(array_keys($por_id), array_map('intval', explode(',', (string) ($_GET['ajustar'] ?? ''))))) : [];
$urgentes = count(array_filter($arreglar, fn($p) => in_array('urgente', array_column($p['lista'], 'nivel'), true)));
$panel = $tipo === 'audio' ? ['admin_banco_audios.php', 'Ir a administrar audios'] : ['admin_imagenes.php', 'Ir a administrar imágenes'];

function tabla_problemas(array $lista, array $nivel, string $caption, array $ids = []): void { ?>
  <div class="table-responsive"><table class="table align-middle">
    <caption><?= e($caption) ?></caption>
    <thead><tr><th scope="col">Ítem</th><th scope="col">Qué pasa</th><th scope="col">Cómo arreglarlo</th></tr></thead><tbody>
    <?php foreach ($lista as $codigo => $p): ?>
      <?php foreach ($p['lista'] as $i => $x): ?>
      <tr>
        <?php if ($i === 0): ?><th scope="rowgroup" rowspan="<?= count($p['lista']) ?>" class="text-nowrap"><?= e($codigo) ?><br>
          <span class="badge text-bg-<?= $p['etiqueta'] === 'ia' ? 'primary' : 'secondary' ?>"><?= $p['etiqueta'] === 'ia' ? 'IA' : 'Real' ?></span>
          <?php if (isset($ids[$codigo])): ?><br><a class="btn btn-sm btn-outline-primary mt-1" href="admin_analisis.php?tipo=audio&amp;ajustar=<?= (int) $ids[$codigo] ?>">Ajustar</a><?php endif; ?></th><?php endif; ?>
        <td><span class="badge text-bg-<?= $nivel[$x['nivel']][0] ?>"><?= $nivel[$x['nivel']][1] ?></span> <?= e($x['texto']) ?></td>
        <td class="small"><?= e($x['arreglo']) ?></td>
      </tr>
      <?php endforeach; ?>
    <?php endforeach; ?>
    </tbody></table></div>
<?php }

cabecera('Análisis técnico'); ?>
<h1 class="h3">Análisis técnico del banco</h1>
<p><a href="admin.php">← Volver al panel</a> · <a href="admin_banco_audios.php">Administrar audios</a> · <a href="admin_imagenes.php">Administrar imágenes</a> · <a href="admin_audios.php">Detalle acústico avanzado</a></p>

<ul class="nav nav-pills mb-3">
  <li class="nav-item"><a class="nav-link<?= $tipo === 'imagen' ? ' active" aria-current="page' : '' ?>" href="admin_analisis.php?tipo=imagen">Imágenes</a></li>
  <li class="nav-item"><a class="nav-link<?= $tipo === 'audio' ? ' active" aria-current="page' : '' ?>" href="admin_analisis.php?tipo=audio">Audios</a></li>
</ul>

<?php foreach ($mensajes as [$clase, $texto]): ?>
  <div class="alert alert-<?= e($clase) ?>" role="status"><?= e($texto) ?></div>
<?php endforeach; ?>

<?php if ($faltan): ?>
  <div class="alert alert-info" role="status">Analizando… <?= count($filas) ?> de <?= count($items) ?>. La página se actualiza sola.</div>
  <script>setTimeout(function () { location.reload(); }, 800);</script>
<?php elseif (!$items): ?>
  <p class="text-muted">No hay ítems activos de este tipo.</p>
<?php elseif ($pedidos): ?>

<h2 class="h4 mt-3">Escucha antes de guardar</h2>
<p>Todavía no se ha cambiado nada. Las barras ya traen el valor recomendado; muévelas si quieres más o menos y compara antes de guardar.<?= count($pedidos) > 1 ? ' Cada audio se prepara cuando lo pides, para que la página no se ponga lenta.' : '' ?></p>
<form method="post" action="admin_analisis.php">
  <?= csrf_campo() ?>
  <?php $listos = 0; @set_time_limit(300); aj_tabla($pdo); foreach ($pedidos as $id): $fila = $por_id[$id];
      try {
          $f = aj_fuente($pdo, $fila, $objetivo, $ajustables[$id]['max'] ?? null);
          $previsto = aj_previsto($f); $fallo = '';
      } catch (Throwable $ex) { error_log('admin_analisis: ' . $ex->getMessage()); $f = null; $fallo = $ex->getMessage(); }
      if (!$f): ?><div class="alert alert-danger"><?= e($fila['codigo'] . ': ' . $fallo) ?></div><?php continue; endif;
      $st = $pdo->prepare('SELECT COUNT(*) FROM respuestas WHERE item_id = ?'); $st->execute([$id]); $respuestas = (int) $st->fetchColumn();
      if ($previsto) $listos++; ?>
    <div class="border rounded p-3 mb-3 ajuste" data-id="<?= (int) $id ?>" data-recomendado="<?= (int) $f['recomendado'] ?>"<?= count($pedidos) === 1 ? ' data-auto="1"' : '' ?>>
      <div class="form-check mb-2">
        <input class="form-check-input" type="checkbox" name="guardar[]" value="<?= (int) $id ?>" id="g<?= (int) $id ?>"<?= $previsto ? ' checked' : ' disabled' ?>>
        <label class="form-check-label" for="g<?= (int) $id ?>"><strong><?= e($fila['codigo']) ?></strong> · <span class="ajuste-cambios" aria-live="polite"><?= e(implode(' · ', $previsto) ?: 'Sin cambios: mueve una barra') ?></span></label>
      </div>
      <div class="row g-3 mb-2">
        <div class="col-md-6">
          <label class="form-label small mb-0 d-flex justify-content-between" for="db<?= (int) $id ?>"><span>Volumen (recomendado: <?= ($f['recomendado'] > 0 ? '+' : '') . $f['recomendado'] ?> dB)</span><output></output></label>
          <input type="range" class="form-range ajuste-db" id="db<?= (int) $id ?>" name="db[<?= (int) $id ?>]" min="<?= -AJ_MAX_DB ?>" max="<?= AJ_MAX_DB ?>" step="1" value="<?= (int) $f['db'] ?>">
        </div>
        <div class="col-md-6">
          <label class="form-label small mb-0 d-flex justify-content-between" for="max<?= (int) $id ?>"><span>Duración máxima (completo: <?= e(an_num($f['an']['duracion'], 1)) ?> s)</span><output></output></label>
          <input type="range" class="form-range ajuste-max" id="max<?= (int) $id ?>" name="max[<?= (int) $id ?>]" min="3" max="<?= (int) $f['tope'] ?>" step="1" value="<?= (int) $f['max'] ?>">
        </div>
      </div>
      <div class="alert alert-warning py-1 small ajuste-fuerte" hidden>Se oirá claramente más fuerte que los demás, y eso también puede dar una pista.</div>
      <div class="alert alert-warning py-1 small ajuste-pausa" hidden>No se encontró una pausa clara: comprueba que el final no corte una palabra.</div>
      <?php if ($respuestas): ?><div class="alert alert-warning py-1 small">Este audio ya tiene <?= $respuestas ?> respuesta(s), que corresponden a la versión actual.</div><?php endif; ?>
      <div class="row g-2">
        <div class="col-md-6"><div class="small fw-semibold">Antes (como está ahora)</div><audio controls preload="none" class="w-100" src="media.php?t=<?= e((string) $fila['token']) ?>&amp;v=<?= e($fila['an']['huella']) ?>"></audio></div>
        <div class="col-md-6"><div class="small fw-semibold">Después</div>
          <button type="button" class="btn btn-sm btn-outline-primary ajuste-preparar">Preparar y escuchar</button>
          <audio controls preload="none" class="w-100 ajuste-despues" hidden></audio></div>
      </div>
    </div>
  <?php endforeach; ?>
  <button class="btn btn-success" type="submit" id="guardar-ajustes"<?= $listos ? '' : ' disabled' ?>>Guardar los marcados</button>
  <a class="btn btn-outline-secondary" href="admin_analisis.php?tipo=audio">Descartar</a>
</form>
<script src="assets/ajuste.js"></script>

<?php else: ?>

<h2 class="h4 mt-3">Qué arreglar</h2>
<?php if ($arreglar): ?>
  <div class="alert alert-<?= $urgentes ? 'danger' : 'warning' ?>" role="status">
    <strong><?= count($arreglar) ?> de <?= count($filas) ?> <?= $tipo === 'audio' ? 'audios' : 'imágenes' ?></strong> tienen algo que un participante podría notar<?= $urgentes ? ", y <strong>$urgentes</strong> " . ($urgentes === 1 ? 'es urgente' : 'son urgentes') : '' ?>.
  </div>
  <?php if ($ajustables): ?><p><a class="btn btn-success" href="admin_analisis.php?tipo=audio&amp;ajustar=<?= e(implode(',', array_keys($ajustables))) ?>">Ajustar todos (<?= count($ajustables) ?>)</a>
    <span class="small text-muted">Primero se escucha; nada cambia hasta guardar.</span></p><?php endif; ?>
  <?php tabla_problemas($arreglar, $NIVEL, 'Urgente: con ese dato se puede adivinar o estorba la prueba. Revisar: puede dar una pista.', $ids_de); ?>
  <p><a class="btn btn-primary" href="<?= $panel[0] ?>"><?= $panel[1] ?></a></p>
<?php else: ?>
  <div class="alert alert-success" role="status">No se encontraron pistas que un participante pueda notar.</div>
<?php endif; ?>

<?php if ($detalles): ?>
<details class="plegable"><summary>Detalles que casi no se notan (<?= count($detalles) ?>)</summary>
  <?php tabla_problemas($detalles, $NIVEL, 'Conviene igualarlos, aunque el participante normalmente no los perciba.', $ids_de); ?>
</details>
<?php endif; ?>

<?php $ajustados = $tipo === 'audio' ? aj_ajustados($pdo) : []; ?>
<?php if ($ajustados): ?>
<details class="plegable"><summary>Audios ajustados (<?= count($ajustados) ?>)</summary>
  <form method="post" action="admin_analisis.php" class="mt-2"><?= csrf_campo() ?>
  <div class="table-responsive"><table class="table table-sm align-middle"><caption>El original de cada uno está guardado.</caption>
    <thead><tr><th scope="col">Ítem</th><th scope="col">Qué se cambió</th><th scope="col"><span class="visually-hidden">Acciones</span></th></tr></thead><tbody>
    <?php foreach ($ajustados as $a): ?>
      <tr><th scope="row" class="text-nowrap"><?= e($a['codigo']) ?></th><td class="small"><?= e($a['cambios']) ?></td>
        <td class="text-nowrap"><a class="btn btn-sm btn-outline-primary" href="admin_analisis.php?tipo=audio&amp;ajustar=<?= (int) $a['id'] ?>">Volver a ajustar</a>
          <button class="btn btn-sm btn-outline-danger" type="submit" name="deshacer" value="<?= (int) $a['id'] ?>">Deshacer</button></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  </form>
</details>
<?php endif; ?>

<details class="plegable"><summary>Comparación entre los dos grupos (detalle técnico)</summary>
<p class="small text-muted mt-2">Compara los <?= $n_ia ?> ítems generados con IA y los <?= count($validas) - $n_ia ?> reales que están activos. Si un rasgo separa los dos grupos, alguien podría acertar por ese detalle y no por reconocer la IA.
  «Delata»: separa bien a 85 % o más de cada grupo en promedio, o hay 3 ítems o más que se distinguen solo por ese rasgo. «Ojo»: 75 % o más, o algún ítem así. Con tan pocos ítems, parte de las diferencias puede ser casualidad.</p>
<?php $malos = array_filter($semaforo, fn($s) => $s['nivel'] !== 'verde'); ?>
<div class="alert alert-<?= $malos ? 'warning' : 'success' ?>" role="status">
  <?= $malos ? '<strong>' . count($malos) . ' rasgo(s) para revisar</strong>, de ' . count($semaforo) . '.' : ($semaforo ? 'Ningún rasgo separa claramente los dos grupos.' : 'Hacen falta al menos 3 ítems de cada grupo para comparar.') ?>
</div>
<?php if ($extension): ?><div class="alert alert-secondary" role="note">El contenido no coincide con la extensión del archivo en: <?= e(implode(', ', $extension)) ?>.</div><?php endif; ?>
<?php if ($semaforo): ?>
<div class="table-responsive"><table class="table table-sm align-middle">
  <caption>Valor típico (mediana) o reparto de cada grupo</caption>
  <thead><tr><th scope="col">Estado</th><th scope="col">Rasgo</th><th scope="col">IA</th><th scope="col">Real</th><th scope="col">¿Se nota al verlo u oírlo?</th><th scope="col">Qué hacer</th></tr></thead><tbody>
  <?php foreach ($semaforo as $s): [$clase, $palabra] = $COLOR[$s['nivel']]; ?>
    <tr><td><span class="badge text-bg-<?= $clase ?>"><?= $palabra ?></span></td><th scope="row" class="fw-normal"><?= e($s['nombre']) ?><?php if ($s['solo']): ?><div class="small text-muted">Solo en un grupo: <?= e(implode(', ', $s['solo'])) ?></div><?php endif; ?></th>
      <td><?= e($s['ia']) ?></td><td><?= e($s['real']) ?></td><td><?= $s['visible'] ? 'Puede notarse' : 'Solo en el archivo' ?></td>
      <td class="small"><?= $s['nivel'] === 'verde' ? '—' : e($s['hacer']) ?></td></tr>
  <?php endforeach; ?></tbody></table></div>
<?php endif; ?>
</details>

<details class="plegable"><summary>Ficha de cada ítem (<?= count($filas) ?>)</summary>
<div class="row g-3 mt-1">
<?php foreach ($filas as $f): $a = $f['an']; $media = 'media.php?t=' . e((string) $f['token']) . '&amp;v=' . e((string) ($a['huella'] ?? '')); ?>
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
      <a class="btn btn-sm btn-outline-primary mb-2" href="admin_analisis.php?tipo=audio&amp;ajustar=<?= (int) $f['id'] ?>">Ajustar</a>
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
</details>
<?php endif; ?>
<?php pie();
