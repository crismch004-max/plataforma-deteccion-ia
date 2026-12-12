<?php
// Pantalla de creación de audios IA, paso a paso y sin recargar (la usa admin_banco_audios.php con assets/estudio.js).
// 1 texto y voz -> 2 emoción -> 3 modificar -> 4 guardar o descartar.

/** Texto del borrador sin las etiquetas de emoción que se le antepusieron. */
function est_texto_limpio(string $t): string { return trim((string) preg_replace('/^(\[[a-z ]+\]\s*)+/i', '', $t)); }

/** Datos de un borrador para la pantalla (o null si ya no existe). */
function est_estado(PDO $pdo, int $id): ?array {
    $extra = (ed_disponible($pdo) ? ', edicion, md5(editado) AS marca' : '') . (aia_hay_ajustes($pdo) ? ', ajustes' : '');
    $st = $pdo->prepare("SELECT id, texto, voz, idioma, caracteres$extra FROM audio_borradores WHERE id = ?");
    $st->execute([$id]);
    $b = $st->fetch();
    if (!$b) return null;
    $url = 'admin_banco_audios.php?borrador=' . (int) $b['id'];
    $editado = !empty($b['edicion']);
    return ['id' => (int) $b['id'], 'texto' => est_texto_limpio((string) $b['texto']), 'voz' => $b['voz'], 'idioma' => $b['idioma'],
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
      <button class="btn btn-success" type="submit" name="accion" value="aprobar">Guardar en el banco</button>
      <button class="btn btn-outline-danger" type="submit" name="accion" value="descartar">No guardar (descartar)</button>
    </form>
  </div>
</div>
</div>
<?php }
