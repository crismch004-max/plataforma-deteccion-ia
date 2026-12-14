<?php
// Botón «Ajustar» de los audios (lo usa admin_analisis.php): cambia el volumen, recorta en una pausa y convierte a MP3.
// Los valores salen calculados y se pueden mover. Primero se escucha; al guardar, el original queda en audio_ajustes.
// Siempre se procesa desde ese original, así que volver a ajustar no acumula cambios.
// Necesita inc/analisis_items.php e inc/audios_ia.php.

const AJ_SR = 16000;              // frecuencia de trabajo solo para buscar las pausas
const AJ_DIF_VOLUMEN = 1.0;       // LU: por debajo de esto no se propone tocar el volumen
const AJ_MAX_DB = 30;             // límite de las barras de volumen

/** Tabla de originales. Se crea sola la primera vez (también está en sql/migracion_ajustes.sql). */
function aj_tabla(PDO $pdo): void {
    $pdo->exec('CREATE TABLE IF NOT EXISTS audio_ajustes (
        item_id   INTEGER PRIMARY KEY REFERENCES items(id) ON DELETE CASCADE,
        mime      VARCHAR(40)  NOT NULL,
        datos     BYTEA        NOT NULL,
        archivo   VARCHAR(120) NOT NULL,
        cambios   TEXT         NOT NULL,
        creado_en TIMESTAMPTZ  NOT NULL DEFAULT now()
    )');
    $pdo->exec('ALTER TABLE audio_ajustes ADD COLUMN IF NOT EXISTS parametros TEXT');   // valores de las barras
}

/** Volumen al que se igualan los audios: la mediana de los activos. $filas como en admin_analisis.php. */
function aj_volumen_objetivo(array $filas): ?float {
    $v = [];
    foreach ($filas as $f) if (isset($f['an']['volumen'])) $v[] = (float) $f['an']['volumen'];
    return $v ? round(an_percentil($v, 0.5), 1) : null;
}

/** Lo necesario para ajustar un audio: desde qué bytes se parte y qué valores proponer. $limite: segundos o null. */
function aj_fuente(PDO $pdo, array $item, ?float $objetivo, ?float $limite): array {
    $st = $pdo->prepare('SELECT datos, parametros FROM audio_ajustes WHERE item_id = ?'); $st->execute([$item['id']]);
    $o = $st->fetch();
    $bytes = $o ? aia_leer_lob($o['datos']) : an_bytes($pdo, $item);
    $an = an_analizar($pdo, hash('sha256', $bytes), fn() => $bytes, 'audio', true);
    if (!empty($an['error'])) throw new RuntimeException($item['codigo'] . ': ' . $an['error']);
    $dif = ($objetivo === null || $an['volumen'] === null) ? 0.0 : $objetivo - $an['volumen'];
    $recomendado = abs($dif) >= AJ_DIF_VOLUMEN ? (int) max(-AJ_MAX_DB, min(AJ_MAX_DB, round($dif))) : 0;
    $tope = (int) ceil($an['duracion']);
    $guardado = $o ? (json_decode((string) $o['parametros'], true) ?: []) : [];
    return ['bytes' => $bytes, 'an' => $an, 'ajustado' => (bool) $o, 'recomendado' => $recomendado, 'tope' => $tope,
            'db' => (int) ($guardado['db'] ?? $recomendado),
            'max' => (int) min($tope, $guardado['max'] ?? ($limite ?? $tope))];
}

/** ¿Está en un formato distinto del que usa el banco (mono, 44,1 kHz)? */
function aj_otro_formato(array $an): bool { return ($an['canales'] ?? 'Mono') !== 'Mono' || ($an['muestreo'] ?? 44100) !== 44100; }

/** Lo que se cambiaría con los valores propuestos, sin llamar a FFmpeg (el texto exacto sale al preparar el audio). */
function aj_previsto(array $f): array {
    $c = [];
    if ($f['max'] < $f['tope']) $c[] = 'Recorta a ' . $f['max'] . ' s como máximo';
    if ($f['db']) $c[] = ($f['db'] > 0 ? 'Sube' : 'Baja') . ' el volumen ' . abs($f['db']) . ' dB';
    if ($f['an']['codec'] !== 'MP3') $c[] = 'Convierte de ' . $f['an']['codec'] . ' a MP3';
    if (aj_otro_formato($f['an'])) $c[] = 'Convierte a mono 44,1 kHz';
    return $c;
}

/** Momento (en segundos) donde cortar para no pasar de $max: la última pausa; si no hay, el punto más silencioso. [segundos, ¿había pausa?] */
function aj_punto_corte(string $ruta, float $max): array {
    $pcm = tempnam(sys_get_temp_dir(), 'ajp');
    try {
        an_ffmpeg(['-i', $ruta, '-map', '0:a:0', '-t', '180', '-ac', '1', '-ar', (string) AJ_SR, '-f', 's16le', $pcm]);
        $tramo = (int) (AJ_SR * 0.05); $niveles = [];
        $f = fopen($pcm, 'rb');
        while (($b = fread($f, $tramo * 2)) !== false && strlen($b) >= 2) {
            $x = array_values(unpack('v*', strlen($b) % 2 ? substr($b, 0, -1) : $b));
            $s = 0.0;
            foreach ($x as $v) { $v = ($v > 32767 ? $v - 65536 : $v) / 32768; $s += $v * $v; }
            $niveles[] = an_db(sqrt($s / count($x)));
        }
        fclose($f);
    } finally { @unlink($pcm); }
    if (!$niveles) throw new RuntimeException('El audio está vacío.');
    $umbral = an_percentil($niveles, 0.95) - 30;   // misma definición de pausa que el análisis
    $tope = min(count($niveles), (int) floor($max / 0.05));
    $corte = null; $seguidos = 0;
    for ($i = (int) ($tope * 0.5); $i < $tope; $i++) {
        if ($niveles[$i] >= $umbral) { $seguidos = 0; continue; }
        if (++$seguidos >= 4) $corte = ($i - $seguidos + 1) * 0.05 + 0.2;   // 0,2 s dentro de la pausa
    }
    if ($corte !== null) return [round($corte, 2), true];
    $mejor = max(0, $tope - 1);
    for ($i = (int) ($tope * 0.7); $i < $tope; $i++) if ($niveles[$i] < $niveles[$mejor]) $mejor = $i;
    return [round(($mejor + 1) * 0.05, 2), false];
}

/**
 * Prepara la versión ajustada (con caché temporal). $db: cambio de volumen; $max: duración máxima en segundos.
 * Devuelve ['mp3' => bytes, 'cambios' => [textos], 'sin_pausa' => bool].
 */
function aj_procesar(string $original, array $an, float $db, float $max): array {
    $db = max(-AJ_MAX_DB, min(AJ_MAX_DB, $db));
    $clave = sys_get_temp_dir() . '/ajuste_2_' . sha1($original . '|' . $db . '|' . $max);
    if (is_file("$clave.mp3") && is_file("$clave.json")) {
        $j = json_decode((string) file_get_contents("$clave.json"), true);
        if (is_array($j)) return $j + ['mp3' => (string) file_get_contents("$clave.mp3")];
    }
    $ent = tempnam(sys_get_temp_dir(), 'aje'); $sal = $ent . '.mp3';
    try {
        file_put_contents($ent, $original);
        $filtros = []; $cambios = []; $sin_pausa = false;
        $dur = (float) ($an['duracion'] ?? 0);
        if ($dur > $max) {
            [$corte, $pausa] = aj_punto_corte($ent, $max);
            $sin_pausa = !$pausa;
            $filtros[] = 'atrim=end=' . number_format($corte, 2, '.', '') . ',afade=t=out:st=' . number_format(max(0, $corte - 0.15), 2, '.', '') . ':d=0.15';
            $cambios[] = 'Recorta de ' . an_num($dur, 1) . ' s a ' . an_num($corte, 1) . ' s';
        }
        if (abs($db) >= 0.5) {
            $filtros[] = 'volume=' . number_format($db, 2, '.', '') . 'dB,alimiter=limit=0.95:level=false';   // el limitador evita que se distorsione al subir
            $cambios[] = ($db > 0 ? 'Sube' : 'Baja') . ' el volumen ' . an_num(abs($db), 0) . ' dB';
        }
        if (($an['codec'] ?? '') !== 'MP3') $cambios[] = 'Convierte de ' . ($an['codec'] ?? '?') . ' a MP3';
        if (aj_otro_formato($an)) $cambios[] = 'Convierte a mono 44,1 kHz';
        $args = ['-i', $ent, '-map', '0:a:0', '-map_metadata', '-1'];
        if ($filtros) { $args[] = '-af'; $args[] = implode(',', $filtros); }
        ed_ffmpeg(array_merge($args, ['-ac', '1', '-ar', '44100', '-c:a', 'libmp3lame', '-b:a', '128k', '-f', 'mp3', $sal]));
        $mp3 = (string) @file_get_contents($sal);
        if ($mp3 === '') throw new RuntimeException('FFmpeg no generó el audio.');
    } finally { @unlink($ent); @unlink($sal); }
    $info = ['cambios' => $cambios, 'sin_pausa' => $sin_pausa];
    @file_put_contents("$clave.mp3", $mp3);
    @file_put_contents("$clave.json", json_encode($info));
    return $info + ['mp3' => $mp3];
}

/** Guarda la copia publicada y deja pendiente la subida a GitHub. */
function aj_publicar(PDO $pdo, array $item, string $datos, string $mime, string $archivo): void {
    $id = (int) $item['id'];
    $previo = $archivo !== $item['archivo'] ? an_bytes($pdo, $item) : null;   // lo publicado hasta ahora, antes de reemplazarlo
    $st = $pdo->prepare('INSERT INTO item_audio_datos (item_id, mime, datos, sha256) VALUES (?, ?, ?, ?)
                         ON CONFLICT (item_id) DO UPDATE SET mime = EXCLUDED.mime, datos = EXCLUDED.datos, sha256 = EXCLUDED.sha256');
    $st->bindValue(1, $id, PDO::PARAM_INT); $st->bindValue(2, $mime); $st->bindValue(3, aia_lob($datos), PDO::PARAM_LOB); $st->bindValue(4, hash('sha256', $datos));
    $st->execute();

    if (aia_hay_borrados($pdo)) {
        if ($previo !== null) {   // cambió la extensión: el archivo anterior se borra del repositorio y no vuelve al banco
            $pdo->prepare("INSERT INTO audio_borrados (archivo, sha_git) VALUES (?, ?) ON CONFLICT (archivo, sha_git) DO UPDATE SET github_estado = 'pendiente'")
                ->execute([$item['archivo'], aia_sha_git($previo)]);
        }
        $pdo->prepare('DELETE FROM audio_borrados WHERE archivo = ? AND sha_git = ?')->execute([$archivo, aia_sha_git($datos)]);
    }
    $pdo->prepare('UPDATE items SET archivo = ? WHERE id = ?')->execute([$archivo, $id]);

    preg_match('/-(\d+)$/', $item['codigo'], $m);
    $n = (int) ($m[1] ?? 0);
    $up = $pdo->prepare("UPDATE audio_ia_registro SET archivo = ?, item_id = ?, estado = 'activo', github_estado = 'pendiente', github_error = NULL, actualizado_en = now() WHERE numero = ?");
    $up->execute([$archivo, $id, $n]);
    if (!$up->rowCount()) {
        aia_anotar_registro($pdo, ['numero' => $n, 'codigo' => $item['codigo'], 'archivo' => $archivo, 'item_id' => $id, 'motor' => $item['herramienta'], 'creado_por' => 'admin']);
    }
}

function aj_item(PDO $pdo, int $id): ?array {
    $st = $pdo->prepare("SELECT id, codigo, tipo, etiqueta, herramienta, archivo, token FROM items WHERE id = ? AND tipo = 'audio' AND activo");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Guarda el ajuste de un audio. El original se conserva la primera vez y de él se parte siempre. */
function aj_guardar(PDO $pdo, int $id, float $db, float $max): array {
    aj_tabla($pdo);
    $item = aj_item($pdo, $id);
    if (!$item) throw new RuntimeException('El audio ya no está en el banco.');
    $f = aj_fuente($pdo, $item, null, null);
    $r = aj_procesar($f['bytes'], $f['an'], $db, $max);
    if (!$r['cambios']) throw new RuntimeException($item['codigo'] . ': con esos valores queda igual que el original' . ($f['ajustado'] ? '; usa «Deshacer».' : '.'));
    $codec = $f['an']['codec'];
    $mime = ['MP3' => 'audio/mpeg', 'AAC' => 'audio/mp4', 'OPUS' => 'audio/ogg', 'VORBIS' => 'audio/ogg'][$codec] ?? (str_starts_with($codec, 'PCM') ? 'audio/wav' : 'audio/mpeg');
    $archivo = preg_replace('/\.[A-Za-z0-9]+$/', '.mp3', $item['archivo']);
    $pdo->beginTransaction();
    try {
        $pdo->query('SELECT pg_advisory_xact_lock(' . AIA_BLOQUEO . ')');
        // Si ya había una fila, el original y su nombre se quedan como estaban.
        $st = $pdo->prepare('INSERT INTO audio_ajustes (item_id, mime, datos, archivo, cambios, parametros) VALUES (?, ?, ?, ?, ?, ?)
                             ON CONFLICT (item_id) DO UPDATE SET cambios = EXCLUDED.cambios, parametros = EXCLUDED.parametros, creado_en = now()');
        $st->bindValue(1, $id, PDO::PARAM_INT); $st->bindValue(2, $mime); $st->bindValue(3, aia_lob($f['bytes']), PDO::PARAM_LOB);
        $st->bindValue(4, $item['archivo']); $st->bindValue(5, implode('; ', $r['cambios'])); $st->bindValue(6, json_encode(['db' => $db, 'max' => $max]));
        $st->execute();
        aj_publicar($pdo, $item, $r['mp3'], 'audio/mpeg', $archivo);
        $pdo->commit();
    } catch (Throwable $ex) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $ex; }
    return $r['cambios'];
}

/** Vuelve a publicar el original y borra la copia guardada. */
function aj_deshacer(PDO $pdo, int $id): string {
    aj_tabla($pdo);
    $item = aj_item($pdo, $id);
    $st = $pdo->prepare('SELECT mime, datos, archivo FROM audio_ajustes WHERE item_id = ?'); $st->execute([$id]);
    $o = $st->fetch();
    if (!$item || !$o) throw new RuntimeException('No hay un original guardado de ese audio.');
    $datos = aia_leer_lob($o['datos']);
    $pdo->beginTransaction();
    try {
        $pdo->query('SELECT pg_advisory_xact_lock(' . AIA_BLOQUEO . ')');
        aj_publicar($pdo, $item, $datos, $o['mime'], $o['archivo']);
        $pdo->prepare('DELETE FROM audio_ajustes WHERE item_id = ?')->execute([$id]);
        $pdo->commit();
    } catch (Throwable $ex) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $ex; }
    return $item['codigo'];
}

/** Audios activos con un original guardado: [['id', 'codigo', 'cambios']]. */
function aj_ajustados(PDO $pdo): array {
    aj_tabla($pdo);
    return $pdo->query('SELECT i.id, i.codigo, a.cambios FROM audio_ajustes a JOIN items i ON i.id = a.item_id WHERE i.activo ORDER BY i.codigo')->fetchAll();
}
