<?php
// Carga de audios reales desde el panel (la usa admin_banco_audios.php).
// Cada archivo se convierte a MP3 (44,1 kHz, mono, 128 kbps, sin metadatos) y recibe el primer número libre del rango de reales.

const SUB_MAX_ARCHIVOS = 10;
const SUB_MAX_BYTES = 15 * 1024 * 1024;
const SUB_EXTENSIONES = ['mp3', 'wav', 'ogg', 'opus', 'm4a', 'aac'];

/** $f es $_FILES['audios']. Devuelve [códigos agregados, errores]. Un archivo con error no detiene a los demás. */
function sub_audios_reales(PDO $pdo, array $f, string $por): array {
    $nombres = array_values(array_filter((array) ($f['name'] ?? []), fn($n) => $n !== ''));
    if (!$nombres) return [[], ['No seleccionaste ningún archivo.']];
    if (count($nombres) > SUB_MAX_ARCHIVOS) return [[], ['Sube como máximo ' . SUB_MAX_ARCHIVOS . ' archivos a la vez.']];
    @set_time_limit(180);
    [$externos] = aia_numeros_externos($pdo);
    $carpeta = __DIR__ . '/../items/' . banco_config()['tipos']['audio']['carpeta'];
    $borrados = banco_borrados($pdo);
    $enCarpeta = [];   // huella de los archivos que ya están en la carpeta (sin contar los eliminados), para no repetirlos
    foreach (glob($carpeta . '/*') ?: [] as $a) {
        $datos = (string) file_get_contents($a);
        if (!isset($borrados[banco_config()['tipos']['audio']['carpeta'] . '/' . basename($a)][aia_sha_git($datos)])) $enCarpeta[hash('sha256', $datos)] = basename($a);
    }

    $agregados = []; $errores = [];
    foreach ((array) $f['name'] as $i => $original) {
        $salida = null;
        try {
            if ($f['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
            if (in_array($f['error'][$i], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $f['size'][$i] > SUB_MAX_BYTES) throw new RuntimeException('pesa más de 15 MB.');
            if ($f['error'][$i] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'][$i])) throw new RuntimeException('no se recibió completo.');
            $tmp = $f['tmp_name'][$i];
            if (!in_array(strtolower(pathinfo($original, PATHINFO_EXTENSION)), SUB_EXTENSIONES, true)) throw new RuntimeException('formato no admitido (usa ' . implode(', ', SUB_EXTENSIONES) . ').');
            $mime = function_exists('finfo_open') ? (string) finfo_file(finfo_open(FILEINFO_MIME_TYPE), $tmp) : 'audio/';
            if (!preg_match('#^(audio/|video/mp4|video/ogg|application/ogg|application/octet-stream)#', $mime)) throw new RuntimeException('el contenido no es un audio.');
            $previa = $enCarpeta[hash_file('sha256', $tmp)] ?? null;
            if ($previa) throw new RuntimeException("ya está en el banco ($previa).");

            $salida = tempnam(sys_get_temp_dir(), 'sub');
            try {
                ed_ffmpeg(['-i', $tmp, '-map', '0:a:0', '-map_metadata', '-1', '-t', '181', '-ac', '1', '-ar', '44100', '-c:a', 'libmp3lame', '-b:a', '128k', '-f', 'mp3', $salida]);
            } catch (Throwable $ex) { error_log('subida de audio: ' . $ex->getMessage()); throw new RuntimeException('no se pudo leer como audio.'); }
            $mp3 = (string) @file_get_contents($salida);
            $segundos = strlen($mp3) / 16000;   // 128 kbps
            if ($segundos < 1) throw new RuntimeException('dura menos de 1 segundo.');
            if ($segundos > 180) throw new RuntimeException('dura más de 3 minutos.');
            $sha = hash('sha256', $mp3);
            $st = $pdo->prepare('SELECT i.codigo FROM item_audio_datos d JOIN items i ON i.id = d.item_id WHERE d.sha256 = ?');
            $st->execute([$sha]);
            if ($igual = $st->fetchColumn()) throw new RuntimeException("ya está en el banco ($igual).");

            $agregados[] = sub_registrar($pdo, $mp3, $sha, $externos, $por);
        } catch (PDOException $ex) {
            error_log('subida de audio: ' . $ex->getMessage());
            $errores[] = $original . ': no se pudo guardar en la base.';
        } catch (Throwable $ex) {
            $errores[] = $original . ': ' . $ex->getMessage();
        } finally {
            if ($salida) { @unlink($salida); }
        }
    }
    return [$agregados, $errores];
}

/** Asigna el número y guarda en una sola transacción (con bloqueo, para que dos cargas no tomen el mismo). */
function sub_registrar(PDO $pdo, string $mp3, string $sha, array $externos, string $por): string {
    $pdo->beginTransaction();
    try {
        $pdo->query('SELECT pg_advisory_xact_lock(' . AIA_BLOQUEO . ')');
        $n = aia_siguientes_numeros($pdo, 1, $externos, 'real')[0];
        $codigo = aia_codigo($n); $archivo = aia_archivo($n); $herramienta = banco_config()['tipos']['audio']['herramienta']['real'];
        $it = $pdo->prepare("INSERT INTO items (codigo, tipo, categoria, etiqueta, herramienta, archivo, activo, subtipo, detalle, verificado, verificado_por, verificado_en)
                             VALUES (?, 'audio', ?, 'real', ?, ?, TRUE, 'voz', 'Audio real subido desde el panel', TRUE, ?, now()) RETURNING id");
        $it->execute([$codigo, banco_config()['tipos']['audio']['categoria'], $herramienta, $archivo, $por]);
        $id = (int) $it->fetchColumn();
        $d = $pdo->prepare("INSERT INTO item_audio_datos (item_id, mime, datos, sha256) VALUES (?, 'audio/mpeg', ?, ?)");
        $d->bindValue(1, $id, PDO::PARAM_INT); $d->bindValue(2, aia_lob($mp3), PDO::PARAM_LOB); $d->bindValue(3, $sha);
        $d->execute();
        aia_anotar_registro($pdo, ['numero' => $n, 'codigo' => $codigo, 'archivo' => $archivo, 'item_id' => $id, 'motor' => $herramienta, 'creado_por' => $por]);
        if (aia_hay_borrados($pdo)) {   // si se vuelve a subir un audio eliminado, deja de considerarse borrado
            $pdo->prepare('DELETE FROM audio_borrados WHERE archivo = ? AND sha_git = ?')->execute([$archivo, aia_sha_git($mp3)]);
        }
        $pdo->commit();
        return $codigo;
    } catch (Throwable $ex) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $ex; }
}
