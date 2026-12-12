<?php
// Editor de borradores de audio IA con FFmpeg (solo administrador). Lo usan admin_banco_audios.php e inc/audios_ia.php.
// Siempre se procesa a partir del ORIGINAL (los ajustes no se acumulan) y el original nunca se sobrescribe.
// Requiere sql/migracion_efectos.sql y ffmpeg instalado (en Render lo instala el Dockerfile).
//   FFMPEG_BIN   opcional: ruta de ffmpeg si no está en el PATH

const ED_SIN_CORTE_ALTO = 16000;

/** Controles numéricos: clave => [etiqueta, mínimo, máximo, paso, valor neutro, unidad]. */
const ED_CONTROLES = [
    'ruido_nivel' => ['Nivel del ruido de fondo', 0, 10, 1, 0, ''],
    'corte_bajo'  => ['Quitar graves por debajo de', 0, 600, 20, 0, 'Hz'],
    'corte_alto'  => ['Quitar agudos por encima de', 2000, ED_SIN_CORTE_ALTO, 200, ED_SIN_CORTE_ALTO, 'Hz'],
    'graves'      => ['Graves (100 Hz)', -10, 10, 1, 0, 'dB'],
    'medios'      => ['Medios (1500 Hz)', -10, 10, 1, 0, 'dB'],
    'agudos'      => ['Agudos (3000 Hz)', -10, 10, 1, 0, 'dB'],
    'volumen'     => ['Volumen', -12, 12, 1, 0, 'dB'],
    'compresion'  => ['Intensidad (compresión)', 0, 10, 1, 0, ''],
    'tono'        => ['Tono de la voz', -2, 2, 0.25, 0, 'semitonos'],
    'velocidad'   => ['Velocidad', 0.85, 1.15, 0.01, 1, '×'],
    'eco'         => ['Eco de habitación', 0, 10, 1, 0, ''],
];
const ED_RUIDOS = ['' => 'Ninguno', 'ambiente' => 'Ambiente de interior', 'calle' => 'Calle / tráfico (grave)', 'estatica' => 'Estática'];

/** Toma lo que llega del formulario y lo limita a los rangos permitidos. */
function ed_params(array $in): array {
    $p = [];
    foreach (ED_CONTROLES as $k => [, $min, $max, , $neutro]) {
        $v = isset($in[$k]) && is_numeric($in[$k]) ? (float) $in[$k] : (float) $neutro;
        $p[$k] = min((float) $max, max((float) $min, $v));
    }
    $p['ruido_tipo'] = array_key_exists((string) ($in['ruido_tipo'] ?? ''), ED_RUIDOS) ? (string) ($in['ruido_tipo'] ?? '') : '';
    $p['nota_voz'] = empty($in['nota_voz']) ? 0 : 1;
    $p['igualar'] = empty($in['igualar']) ? 0 : 1;
    return $p;
}

function ed_es_neutro(array $p): bool {
    foreach (ED_CONTROLES as $k => [, , , , $neutro]) {
        if ($k !== 'ruido_nivel' && abs($p[$k] - $neutro) > 0.0001) return false;
    }
    return !($p['ruido_tipo'] !== '' && $p['ruido_nivel'] > 0) && !$p['nota_voz'] && !$p['igualar'];
}

/** Descripción corta de lo aplicado, para mostrarla y guardarla. */
function ed_resumen(array $p): string {
    $t = [];
    if ($p['ruido_tipo'] !== '' && $p['ruido_nivel'] > 0) $t[] = 'ruido: ' . mb_strtolower_seguro(ED_RUIDOS[$p['ruido_tipo']]) . ' ' . $p['ruido_nivel'];
    foreach (ED_CONTROLES as $k => [$tit, , , , $neutro, $u]) {
        if ($k !== 'ruido_nivel' && abs($p[$k] - $neutro) > 0.0001) $t[] = mb_strtolower_seguro($tit) . ' ' . $p[$k] . ($u !== '' ? ' ' . $u : '');
    }
    if ($p['nota_voz']) $t[] = 'compresión de nota de voz';
    if ($p['igualar']) $t[] = 'volumen igualado';
    return implode(', ', $t);
}
function mb_strtolower_seguro(string $s): string { return function_exists('mb_strtolower') ? mb_strtolower($s) : strtolower($s); }

/** Cadena de filtros de FFmpeg. Orden: voz (tono, velocidad, eco) -> mezcla con ruido -> frecuencias y nivel. */
function ed_filtro(array $p): string {
    $n = fn(float $x): string => rtrim(rtrim(number_format($x, 4, '.', ''), '0'), '.');
    $voz = ['aformat=sample_rates=44100:channel_layouts=mono'];
    if (abs($p['tono']) > 0.0001) {   // cambia el tono sin cambiar la duración
        $r = 2 ** ($p['tono'] / 12);
        $voz[] = 'asetrate=' . (int) round(44100 * $r) . ',aresample=44100,atempo=' . $n(1 / $r);
    }
    if (abs($p['velocidad'] - 1) > 0.0001) $voz[] = 'atempo=' . $n($p['velocidad']);
    if ($p['eco'] > 0) $voz[] = 'aecho=0.9:0.9:35:' . $n(0.05 + $p['eco'] * 0.035);
    $grafo = '[0:a]' . implode(',', $voz) . '[voz];';
    $entrada = '[voz]';
    if ($p['ruido_tipo'] !== '' && $p['ruido_nivel'] > 0) {
        [$color, $base] = ['ambiente' => ['pink', 0.006], 'calle' => ['brown', 0.012], 'estatica' => ['white', 0.0025]][$p['ruido_tipo']];
        $grafo .= 'anoisesrc=color=' . $color . ':sample_rate=44100:amplitude=' . $n($base * $p['ruido_nivel']) . '[ruido];';
        $grafo .= '[voz][ruido]amix=inputs=2:duration=first:normalize=0[mezcla];';
        $entrada = '[mezcla]';
    }
    $fin = [];
    if ($p['corte_bajo'] > 0) $fin[] = 'highpass=f=' . $n($p['corte_bajo']);
    if ($p['corte_alto'] < ED_SIN_CORTE_ALTO) $fin[] = 'lowpass=f=' . $n($p['corte_alto']);
    if ($p['graves'] != 0) $fin[] = 'bass=g=' . $n($p['graves']);
    if ($p['medios'] != 0) $fin[] = 'equalizer=f=1500:t=q:w=1:g=' . $n($p['medios']);
    if ($p['agudos'] != 0) $fin[] = 'treble=g=' . $n($p['agudos']);
    if ($p['compresion'] > 0) $fin[] = 'acompressor=threshold=-' . $n(12 + $p['compresion'] * 1.5) . 'dB:ratio=' . $n(1 + $p['compresion'] * 0.6) . ':attack=10:release=150';
    if ($p['igualar']) $fin[] = 'loudnorm=I=-20:TP=-2:LRA=11';
    if ($p['volumen'] != 0) $fin[] = 'volume=' . $n($p['volumen']) . 'dB';   // después de igualar, para que no se anule
    $fin[] = 'alimiter=limit=0.95:level=false';
    $fin[] = 'aresample=44100';
    return $grafo . $entrada . implode(',', $fin) . '[out]';
}

function ed_binario(): string { $b = getenv('FFMPEG_BIN'); return $b ?: 'ffmpeg'; }

/** Ejecuta ffmpeg sin pasar por la consola (los argumentos van en una lista, así no se pueden inyectar comandos). */
function ed_ffmpeg(array $args): void {
    $err = tempnam(sys_get_temp_dir(), 'ffe');
    try {
        $proc = @proc_open(array_merge([ed_binario(), '-hide_banner', '-loglevel', 'error', '-nostdin', '-y'], $args),
                           [1 => ['file', $err, 'a'], 2 => ['file', $err, 'a']], $tubos);
        if (!is_resource($proc)) throw new RuntimeException('No se pudo ejecutar FFmpeg. ¿Está instalado en el servidor?');
        $rc = proc_close($proc);
        if ($rc !== 0) throw new RuntimeException('FFmpeg no pudo procesar el audio: ' . substr(trim((string) file_get_contents($err)), 0, 200));
    } finally { @unlink($err); }
}

/** Recibe los bytes del audio original y devuelve un MP3 nuevo (44,1 kHz, mono, 128 kbps) con los ajustes. */
function ed_procesar(string $original, array $p): string {
    $base = sys_get_temp_dir() . '/aud_' . bin2hex(random_bytes(6));
    $ent = $base . '_o.mp3'; $sal = $base . '_s.mp3'; $ogg = $base . '.ogg'; $mp3 = $base . '_f.mp3';
    $salida = ['-ac', '1', '-ar', '44100', '-c:a', 'libmp3lame', '-b:a', '128k'];
    try {
        file_put_contents($ent, $original);
        ed_ffmpeg(array_merge(['-i', $ent, '-filter_complex', ed_filtro($p), '-map', '[out]', '-t', '180'], $salida, [$sal]));
        if ($p['nota_voz']) {   // ida y vuelta por Opus a 16 kbps, como una nota de voz; el archivo final sigue siendo MP3
            ed_ffmpeg(['-i', $sal, '-c:a', 'libopus', '-b:a', '16k', '-ac', '1', $ogg]);
            ed_ffmpeg(array_merge(['-i', $ogg], $salida, [$mp3]));
            $sal = $mp3;
        }
        $bytes = (string) @file_get_contents($sal);
        if ($bytes === '') throw new RuntimeException('FFmpeg no generó el audio.');
        return $bytes;
    } finally {
        foreach ([$ent, $base . '_s.mp3', $ogg, $mp3] as $f) { @unlink($f); }
    }
}

/** ¿Ya se ejecutó sql/migracion_efectos.sql? Sin ella, el módulo sigue funcionando como antes. */
function ed_disponible(PDO $pdo): bool {
    static $ok = null;
    if ($ok === null) {
        $ok = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = current_schema() AND
                                 ((table_name = 'audio_borradores' AND column_name IN ('editado', 'edicion')) OR (table_name = 'audio_originales' AND column_name = 'datos'))")->fetchColumn() === 3;
    }
    return $ok;
}

/** Aplica los ajustes al original y guarda el resultado junto a él (sin tocar el original). */
function ed_previsualizar(PDO $pdo, int $id, array $p): void {
    if (ed_es_neutro($p)) { ed_restaurar($pdo, $id); return; }
    $st = $pdo->prepare('SELECT datos FROM audio_borradores WHERE id = ?');
    $st->execute([$id]);
    $datos = $st->fetchColumn();
    if ($datos === false) throw new RuntimeException('El borrador ya no existe.');
    $nuevo = ed_procesar(aia_leer_lob($datos), $p);
    $up = $pdo->prepare('UPDATE audio_borradores SET editado = ?, edicion = ? WHERE id = ?');
    $up->bindValue(1, aia_lob($nuevo), PDO::PARAM_LOB);
    $up->bindValue(2, json_encode($p));
    $up->bindValue(3, $id, PDO::PARAM_INT);
    $up->execute();
}

function ed_restaurar(PDO $pdo, int $id): void {
    $pdo->prepare('UPDATE audio_borradores SET editado = NULL, edicion = NULL WHERE id = ?')->execute([$id]);
}

/** Formulario de edición de un borrador (un bloque desplegable). */
function ed_editor(array $b, bool $abierto): void {
    $id = (int) $b['id'];
    $p = ed_params(json_decode((string) ($b['edicion'] ?? ''), true) ?: []);
    $modificado = !empty($b['edicion']);
    $url = 'admin_banco_audios.php?borrador=' . $id;
    $grupos = ['Ruido de fondo' => ['ruido_nivel'], 'Frecuencias' => ['corte_bajo', 'corte_alto'], 'Calidad del sonido' => ['graves', 'medios', 'agudos', 'volumen', 'compresion'], 'Naturalidad de la voz' => ['tono', 'velocidad', 'eco']];
    ?>
<details class="border rounded p-3 mb-3" id="editar-<?= $id ?>"<?= $abierto ? ' open' : '' ?>>
  <summary class="fw-semibold">Editar borrador <?= $id ?>: «<?= e(substr((string) $b['texto'], 0, 70)) ?>»<?= $modificado ? ' <span class="badge text-bg-warning">modificado</span>' : '' ?></summary>
  <div class="row g-3 my-1">
    <div class="col-md-6"><div class="small fw-semibold">Original</div><audio controls preload="none" src="<?= e($url) ?>" class="w-100"></audio></div>
    <div class="col-md-6"><div class="small fw-semibold">Modificado</div>
      <?php if ($modificado): ?><audio controls preload="none" src="<?= e($url . '&v=editado&h=' . md5((string) $b['edicion'] . ($b['marca'] ?? ''))) ?>" class="w-100"></audio>
        <div class="small text-muted"><?= e(ed_resumen($p)) ?></div>
      <?php else: ?><p class="small text-muted mb-0">Todavía no hay cambios. Ajusta los controles y pulsa «Previsualizar».</p><?php endif; ?></div>
  </div>
  <form method="post" class="form-efectos">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="borrador" value="<?= $id ?>">
    <div class="d-flex flex-wrap gap-2 mb-3">
      <span class="small align-self-center">Punto de partida:</span>
      <?php foreach (['nota' => 'Nota de voz', 'llamada' => 'Llamada', 'calle' => 'En la calle', 'sala' => 'En una habitación', 'variar' => 'Variación aleatoria'] as $k => $t): ?>
        <button type="button" class="btn btn-sm btn-outline-dark" data-preajuste="<?= $k ?>"><?= $t ?></button>
      <?php endforeach; ?>
    </div>
    <div class="row g-3">
      <?php foreach ($grupos as $titulo => $claves): ?>
      <fieldset class="col-md-6"><legend class="fs-6 fw-semibold"><?= e($titulo) ?></legend>
        <?php if ($titulo === 'Ruido de fondo'): ?>
          <label class="form-label small mb-0" for="ruido_tipo_<?= $id ?>">Tipo de ruido</label>
          <select class="form-select form-select-sm mb-2" id="ruido_tipo_<?= $id ?>" name="ruido_tipo">
            <?php foreach (ED_RUIDOS as $v => $t): ?><option value="<?= e($v) ?>"<?= $p['ruido_tipo'] === $v ? ' selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?>
          </select>
        <?php endif; ?>
        <?php foreach ($claves as $k): [$tit, $min, $max, $paso, $neutro, $u] = ED_CONTROLES[$k]; ?>
          <label class="form-label small mb-0 d-flex justify-content-between" for="<?= $k . '_' . $id ?>"><span><?= e($tit) ?></span><output data-para="<?= $k ?>"><?= e($p[$k] . ' ' . $u) ?></output></label>
          <input type="range" class="form-range" id="<?= $k . '_' . $id ?>" name="<?= $k ?>" min="<?= $min ?>" max="<?= $max ?>" step="<?= $paso ?>" value="<?= $p[$k] ?>" data-neutro="<?= $neutro ?>" data-unidad="<?= e($u) ?>">
        <?php endforeach; ?>
      </fieldset>
      <?php endforeach; ?>
    </div>
    <div class="form-check"><input class="form-check-input" type="checkbox" name="nota_voz" value="1" id="nota_<?= $id ?>"<?= $p['nota_voz'] ? ' checked' : '' ?>><label class="form-check-label small" for="nota_<?= $id ?>">Comprimir como nota de voz (Opus 16 kbps)</label></div>
    <div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="igualar" value="1" id="igualar_<?= $id ?>"<?= $p['igualar'] ? ' checked' : '' ?>><label class="form-check-label small" for="igualar_<?= $id ?>">Igualar el volumen (-20 LUFS)</label></div>
    <div class="d-flex flex-wrap gap-2">
      <button class="btn btn-primary btn-sm" type="submit" name="accion" value="previsualizar">Previsualizar cambios</button>
      <button class="btn btn-outline-danger btn-sm" type="submit" name="accion" value="restaurar"<?= $modificado ? '' : ' disabled' ?>>Restaurar original</button>
    </div>
  </form>
</details>
<?php }
