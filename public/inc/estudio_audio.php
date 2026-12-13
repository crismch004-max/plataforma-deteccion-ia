<?php
// Pantalla de creación de audios IA, paso a paso y sin recargar (la usa admin_banco_audios.php con assets/estudio.js).
// 1 texto y voz -> 2 emoción -> 3 modificar -> 4 guardar o descartar.

/** Texto del borrador sin las etiquetas de emoción que se le antepusieron. */
function est_texto_limpio(string $t): string { return trim((string) preg_replace('/^(\[[a-z ]+\]\s*)+/i', '', $t)); }

// Un borrador que es copia de un audio del banco lleva voz = "copia:<id del ítem>".
function est_origen(string $voz): int { return preg_match('/^copia:(\d+)$/', $voz, $m) ? (int) $m[1] : 0; }

/** Ficha de un audio IA del banco: ítem y, si se generó aquí, su texto y voz. */
function est_item(PDO $pdo, int $item): ?array {
    $st = $pdo->prepare("SELECT i.id, i.codigo, i.archivo, i.herramienta, g.texto, g.voz, g.idioma, g.genero, g.velocidad, g.tono
                         FROM items i LEFT JOIN audio_ia_registro g ON g.item_id = i.id WHERE i.id = ? AND i.tipo = 'audio' AND i.etiqueta = 'ia'");
    $st->execute([$item]);
    return $st->fetch() ?: null;
}

/** Bytes con los que se publica hoy un audio del banco (copia en Neon o archivo de la carpeta). */
function est_bytes_banco(PDO $pdo, array $it): string {
    $st = $pdo->prepare('SELECT datos FROM item_audio_datos WHERE item_id = ?'); $st->execute([$it['id']]);
    $d = $st->fetchColumn();
    if ($d !== false) return aia_leer_lob($d);
    $f = __DIR__ . '/../items/' . $it['archivo'];
    if (!is_file($f)) throw new RuntimeException('No se encontró el archivo de ' . $it['codigo'] . '.');
    return (string) file_get_contents($f);
}

/** Crea un borrador a partir de un audio del banco para seguir editándolo. El audio del banco no se modifica. */
function est_copiar(PDO $pdo, int $item): int {
    if (!ed_disponible($pdo)) throw new RuntimeException('Primero ejecuta sql/migracion_efectos.sql en la base de datos.');
    $it = est_item($pdo, $item);
    if (!$it) throw new RuntimeException('Ese audio no está disponible para editar.');
    $actual = est_bytes_banco($pdo, $it);
    // Si ya se había editado, se parte de su original y se recuperan los ajustes, para no procesarlo dos veces.
    $st = $pdo->prepare('SELECT datos, edicion FROM audio_originales WHERE item_id = ?'); $st->execute([$item]);
    $o = $st->fetch();
    $datos = $o ? aia_leer_lob($o['datos']) : $actual;
    $ins = $pdo->prepare('INSERT INTO audio_borradores (texto, idioma, voz, genero, velocidad, tono, caracteres, mime, datos, editado, edicion)
                          VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?) RETURNING id');
    $ins->bindValue(1, (string) $it['texto']); $ins->bindValue(2, $it['idioma'] ?: EL_IDIOMA); $ins->bindValue(3, 'copia:' . $item);
    $ins->bindValue(4, $it['genero'] ?: null); $ins->bindValue(5, $it['velocidad'] ?? 1); $ins->bindValue(6, $it['tono'] ?? 0);
    $ins->bindValue(7, 'audio/mpeg'); $ins->bindValue(8, aia_lob($datos), PDO::PARAM_LOB);
    if ($o) { $ins->bindValue(9, aia_lob($actual), PDO::PARAM_LOB); $ins->bindValue(10, $o['edicion']); }
    else { $ins->bindValue(9, null, PDO::PARAM_NULL); $ins->bindValue(10, null, PDO::PARAM_NULL); }
    $ins->execute();
    return (int) $ins->fetchColumn();
}

/** Datos de un borrador para la pantalla (o null si ya no existe). */
function est_estado(PDO $pdo, int $id): ?array {
    $extra = (ed_disponible($pdo) ? ', edicion, md5(editado) AS marca' : '') . (aia_hay_ajustes($pdo) ? ', ajustes' : '');
    $st = $pdo->prepare("SELECT id, texto, voz, idioma, caracteres$extra FROM audio_borradores WHERE id = ?");
    $st->execute([$id]);
    $b = $st->fetch();
    if (!$b) return null;
    $origen = est_origen((string) $b['voz']);
    $it = $origen ? est_item($pdo, $origen) : null;
    if ($it) { $b['voz'] = (string) $it['voz']; }   // preselecciona la voz con la que se generó
    $url = 'admin_banco_audios.php?borrador=' . (int) $b['id'];
    $editado = !empty($b['edicion']);
    return ['origen' => $it ? $origen : 0, 'origen_codigo' => $it['codigo'] ?? '',
            'id' => (int) $b['id'], 'texto' => est_texto_limpio((string) $b['texto']), 'voz' => $b['voz'], 'idioma' => $b['idioma'],
            'caracteres' => (int) $b['caracteres'], 'ajustes' => (string) ($b['ajustes'] ?? ''),
            'original' => $url, 'modificado' => $editado ? $url . '&v=editado&h=' . $b['marca'] : '',
            'resumen' => $editado ? ed_resumen(ed_params(json_decode((string) $b['edicion'], true) ?: [])) : '',
            'edicion' => $editado ? json_decode((string) $b['edicion'], true) : null];
}

/** Peticiones de estudio.js: responden en JSON. */
function est_ajax(PDO $pdo, string $accion): array {
    if ($accion === 'generar_uno') {
        $texto = trim((string) preg_replace('/\s+/u', ' ', (string) ($_POST['textos'] ?? '')));
        if ($texto === '') throw new RuntimeException('Escribe el texto del audio.');
        $voz = (string) ($_POST['voz'] ?? '');
        $genero = '';
        foreach (aia_voces() as $v) { if ($v['nombre'] === $voz) $genero = $v['genero']; }
        [, $errores, $ids] = aia_generar($pdo, [$texto], (string) ($_POST['idioma'] ?? ''), $voz, $genero,
                                         (float) ($_POST['velocidad'] ?? 1), (float) ($_POST['tono'] ?? 0), $_POST);
        if (!$ids) throw new RuntimeException(implode(' ', $errores) ?: 'No se generó el audio.');
        $anterior = (int) ($_POST['anterior'] ?? 0);   // la versión anterior se reemplaza solo si la nueva salió bien
        if ($anterior) $pdo->prepare('DELETE FROM audio_borradores WHERE id = ?')->execute([$anterior]);
        return est_estado($pdo, $ids[0]);
    }
    if ($accion === 'previsualizar' || $accion === 'restaurar') {
        if (!ed_disponible($pdo)) throw new RuntimeException('Primero ejecuta sql/migracion_efectos.sql en la base de datos.');
        $id = (int) ($_POST['borrador'] ?? 0);
        if ($accion === 'restaurar') ed_restaurar($pdo, $id); else ed_previsualizar($pdo, $id, ed_params($_POST));
        $e = est_estado($pdo, $id);
        if (!$e) throw new RuntimeException('El borrador ya no existe.');
        return $e;
    }
    throw new RuntimeException('Acción no válida.');
}

function est_vista(PDO $pdo, array $voces, array $idiomas, array $borradores, ?array $actual): void {
    $hay = $actual !== null;
    $p = ed_params($actual['edicion'] ?? []);
    ?>
<div id="estudio" data-estado="<?= e((string) json_encode($actual)) ?>">
<?php if ($borradores): ?>
  <p class="small">Borradores sin aprobar:
    <?php foreach ($borradores as $i => $b): $t = est_texto_limpio((string) $b['texto']); ?>
      <a class="btn btn-sm <?= $hay && $actual['id'] === (int) $b['id'] ? 'btn-dark' : 'btn-outline-dark' ?> mb-1" href="admin_banco_audios.php?abrir=<?= (int) $b['id'] ?>"><?= $i + 1 ?>. <?= e((string) preg_replace('/^(.{0,30}).+$/su', '$1…', $t)) ?></a>
    <?php endforeach; ?>
    <a class="btn btn-sm btn-link" href="admin_banco_audios.php">+ Audio nuevo</a></p>
<?php endif; ?>

<div class="alert alert-info" role="note" id="aviso-copia"<?= empty($actual['origen']) ? ' hidden' : '' ?>>
  Estás editando una copia de <strong id="codigo-origen"><?= e($actual['origen_codigo'] ?? '') ?></strong>. El audio del banco no cambia; al guardar se crea uno nuevo.
  Puedes modificar el sonido en el paso 3. Si cambias la voz, la emoción o el texto, se genera un audio nuevo y gasta caracteres.
</div>

<form method="post" id="form-generar" class="mb-4">
  <input type="hidden" name="accion" value="generar"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <h2 class="h5 mt-3">1. Escribe y escucha</h2>
  <div class="row g-3">
    <div class="col-12"><label class="form-label" for="textos">Texto del audio</label>
      <textarea class="form-control" id="textos" name="textos" rows="3" maxlength="<?= AIA_MAX_CARACTERES ?>" required><?= e($actual['texto'] ?? '') ?></textarea>
      <div class="form-text">Escribe como se habla y usa comas y puntos suspensivos para las pausas.</div></div>
    <div class="col-md-5"><label class="form-label" for="idioma">Acento / variante</label>
      <select class="form-select" id="idioma" name="idioma"><?php foreach ($idiomas as $cod => $nom): ?><option value="<?= e($cod) ?>"<?= ($actual['idioma'] ?? '') === $cod ? ' selected' : '' ?>><?= e($nom) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-7"><label class="form-label" for="voz">Voz</label>
      <select class="form-select" id="voz" name="voz"><?php foreach ($voces as $v): $d = $v['disponible'] ?? '';
          $estado = $d === '' ? '' : ($d === 'no' ? 'Requiere plan de pago' : ($d === 'pago' ? 'Voz de biblioteca: necesita plan de pago para usarse por API' : (!empty($v['plan_gratis']) ? 'Disponible en tu plan gratuito' : 'Disponible en tu cuenta'))); ?>
        <option value="<?= e($v['nombre']) ?>" data-idioma="<?= e($v['idioma']) ?>" data-info="<?= e($v['info'] ?? '') ?>" data-muestra="<?= e($v['muestra'] ?? '') ?>" data-estado="<?= e($estado) ?>"<?= ($actual['voz'] ?? '') === $v['nombre'] ? ' selected' : '' ?><?= $d === 'no' ? ' disabled' : '' ?>><?= e(($v['titulo'] ?? $v['nombre']) . ' · ' . ($v['genero'] === 'female' ? 'femenina' : ($v['genero'] === 'male' ? 'masculina' : $v['genero'])) . ' · ' . $v['tipo'] . ($d === 'no' ? ' · requiere plan de pago' : ($d === 'pago' ? ' · voz de biblioteca' : ''))) ?></option>
      <?php endforeach; ?></select>
      <div class="form-text">★ = español latinoamericano. <a href="admin_banco_audios.php?actualizar_voces=1">Actualizar lista</a></div></div>
    <div class="col-12" id="voz-ficha" hidden><div class="border rounded p-2 small"><strong id="voz-estado"></strong><div id="voz-info" class="text-muted"></div>
      <div class="mt-1">Muestra de la voz (no gasta caracteres):</div><audio controls preload="none" id="voz-muestra" hidden></audio></div></div>
    <div class="col-12">
      <button class="btn btn-primary" type="submit" id="boton-escuchar">▶ Escuchar mi texto</button>
      <div class="form-check form-switch mt-2"><input class="form-check-input" type="checkbox" id="auto" checked>
        <label class="form-check-label small" for="auto">Actualizar al instante al cambiar voz, emoción o texto (cada versión nueva gasta caracteres de tu cuota)</label></div>
      <div id="estado-generar" class="small mt-1" role="status" aria-live="polite"></div>
      <audio controls id="audio-original" class="w-100 mt-2"<?= $hay ? ' src="' . e($actual['original']) . '"' : ' hidden' ?>></audio>
    </div>
  </div>

  <div class="paso-siguiente"<?= $hay ? '' : ' hidden' ?>>
    <h2 class="h5 mt-4">2. Emoción y forma de hablar</h2>
    <div class="row g-3">
      <?php if (el_ok()): ?>
      <fieldset class="col-12" id="interpretacion"><legend class="visually-hidden">Interpretación</legend>
        <div class="row g-3">
          <div class="col-12"><div class="d-flex flex-wrap gap-2">
            <?php foreach (EL_EMOCIONES as $k => [$t, , $est, $vel]): ?>
              <input type="radio" class="btn-check" name="emocion" id="emo_<?= $k ?>" value="<?= $k ?>" data-estabilidad="<?= $est ?>" data-velocidad="<?= $vel ?>"<?= $k === 'neutral' ? ' checked' : '' ?>>
              <label class="btn btn-sm btn-outline-dark" for="emo_<?= $k ?>"><?= e($t) ?></label>
            <?php endforeach; ?>
          </div><div class="form-text" id="aviso-modelo"></div></div>
          <div class="col-md-6"><label class="form-label" for="forma">Forma de hablar</label>
            <select class="form-select" id="forma" name="forma"><?php foreach (EL_FORMAS as $k => [$t]): ?><option value="<?= e($k) ?>"><?= e($t) ?></option><?php endforeach; ?></select></div>
          <div class="col-md-6"><label class="form-label" for="modelo">Modelo</label>
            <select class="form-select" id="modelo" name="modelo"><?php foreach (EL_MODELOS as $k => $t): ?><option value="<?= e($k) ?>"<?= $k === el_modelo_defecto() ? ' selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select></div>
          <?php foreach (['estabilidad' => ['Estabilidad (menos = más expresiva)', 0.5], 'similitud' => ['Parecido a la voz original', 0.75], 'estilo' => ['Exageración del estilo (solo v2)', 0]] as $k => [$t, $v]): ?>
            <div class="col-md-4"><label class="form-label small d-flex justify-content-between" for="<?= $k ?>"><span><?= e($t) ?></span><output for="<?= $k ?>"><?= $v ?></output></label>
              <input type="range" class="form-range" id="<?= $k ?>" name="<?= $k ?>" min="0" max="1" step="0.05" value="<?= $v ?>"></div>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <?php endif; ?>
      <div class="col-6 col-md-3"><label class="form-label" for="velocidad">Velocidad al hablar</label>
        <input class="form-control" type="number" id="velocidad" name="velocidad" value="1" min="0.7" max="1.3" step="0.01"></div>
      <div class="col-6 col-md-3"><label class="form-label" for="tono">Tono (solo Google)</label>
        <input class="form-control" type="number" id="tono" name="tono" value="0" min="-6" max="6" step="1"></div>
    </div>
  </div>
</form>

<div class="paso-siguiente"<?= $hay ? '' : ' hidden' ?>>
  <h2 class="h5 mt-4">3. Modificar el sonido</h2>
  <?php if (!ed_disponible($pdo)): ?>
    <div class="alert alert-info" role="status">Para modificar audios, ejecuta <code>sql/migracion_efectos.sql</code> en la base de datos.</div>
  <?php else: ?>
    <p class="small text-muted">Cada cambio se aplica al momento sobre el original y no gasta caracteres.</p>
    <div id="estado-editar" class="small" role="status" aria-live="polite"></div>
    <div id="caja-modificado"<?= empty($actual['modificado']) ? ' hidden' : '' ?>>
      <div class="small fw-semibold">Con tus cambios</div>
      <audio controls id="audio-modificado" class="w-100"<?= empty($actual['modificado']) ? '' : ' src="' . e($actual['modificado']) . '"' ?>></audio>
      <div class="small text-muted mb-2" id="resumen"><?= e($actual['resumen'] ?? '') ?></div>
    </div>
    <form method="post" id="form-efectos" class="form-efectos">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <?php ed_controles($p); ?>
    </form>
  <?php endif; ?>

  <h2 class="h5 mt-4">4. Guardar</h2>
  <div class="border rounded p-3">
    <p class="small mb-1">Así se guardará<span id="nota-final"><?= empty($actual['modificado']) ? '' : ' (con tus cambios)' ?></span>:</p>
    <audio controls preload="none" id="audio-final" class="w-100 mb-1"<?= $hay ? ' src="' . e($actual['modificado'] ?: $actual['original']) . '"' : '' ?>></audio>
    <p class="small text-muted" id="detalle-final"><?= e($actual['ajustes'] ?? '') ?></p>
    <form method="post" id="form-guardar" class="d-flex flex-wrap gap-2">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="borradores[]" id="id-borrador" value="<?= $hay ? $actual['id'] : '' ?>">
      <div class="form-check w-100" id="caja-retirar"<?= empty($actual['origen']) ? ' hidden' : '' ?>>
        <input class="form-check-input" type="checkbox" name="retirar_origen" id="retirar_origen" value="<?= (int) ($actual['origen'] ?? 0) ?>"<?= empty($actual['origen']) ? '' : ' checked' ?>>
        <label class="form-check-label small" for="retirar_origen">Retirar del banco el audio anterior (<span id="codigo-retirar"><?= e($actual['origen_codigo'] ?? '') ?></span>) para que no queden dos parecidos. Se puede reactivar.</label>
      </div>
      <button class="btn btn-success" type="submit" name="accion" value="aprobar">Guardar en el banco</button>
      <button class="btn btn-outline-danger" type="submit" name="accion" value="descartar">No guardar (descartar)</button>
    </form>
  </div>
</div>
</div>
<?php }
