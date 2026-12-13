<?php
// Imágenes del banco desde el panel (lo usa admin_imagenes.php): subir, retirar, reactivar, eliminar y sincronizar.
// Cada imagen se convierte a JPEG, con el lado mayor de 1024 px como máximo y sin metadatos.
// La copia se guarda en Neon en item_audio_datos (la tabla de archivos subidos desde el panel, también para imágenes)
// y los eliminados en audio_borrados, así que no hace falta crear tablas nuevas.

const IMG_MAX_ARCHIVOS = 10;
const IMG_LADO = 1024;
const IMG_RUTA_REPO = 'public/items/imagenes';
const IMG_HERRAMIENTAS = ['ChatGPT', 'Gemini', 'Otra IA'];

function img_carpeta(): string { return banco_config()['tipos']['imagen']['carpeta']; }

/** Números ocupados en la carpeta y en GitHub, sin contar los archivos eliminados desde el panel. */
function img_numeros_externos(PDO $pdo): array {
    $u = []; $borrados = banco_borrados($pdo);
    $dir = __DIR__ . '/../items/' . img_carpeta();
    foreach (is_dir($dir) ? scandir($dir) : [] as $n) {
        if (!preg_match('/^(\d{1,4})\./', $n, $m)) continue;
        $b = $borrados[img_carpeta() . '/' . $n] ?? null;
        if ($b && isset($b[aia_sha_git((string) file_get_contents($dir . '/' . $n))])) continue;
        $u[(int) $m[1]] = true;
    }
    if (aia_github_ok()) {
        try {
            foreach (aia_gh_listar(IMG_RUTA_REPO) as $n => $sha) {
                if (preg_match('/^(\d{1,4})\./', $n, $m) && !isset($borrados[img_carpeta() . '/' . $n][$sha])) $u[(int) $m[1]] = true;
            }
        } catch (Throwable $ex) { error_log('img_numeros_externos: ' . $ex->getMessage()); }
    }
    return $u;
}

/** Primer número libre del rango de la etiqueta: rellena los espacios de los eliminados. */
function img_siguiente_numero(PDO $pdo, string $etiqueta, array $externos): int {
    $usados = $externos;
    foreach ($pdo->query("SELECT codigo FROM items WHERE tipo = 'imagen'")->fetchAll(PDO::FETCH_COLUMN) as $c) {
        if (preg_match('/-(\d+)$/', $c, $m)) $usados[(int) $m[1]] = true;
    }
    foreach (aia_rangos($etiqueta) as $r) {
        for ($n = $r['desde']; $n <= $r['hasta']; $n++) if (!isset($usados[$n])) return $n;
    }
    throw new RuntimeException('se agotaron los números de esa categoría.');
}

/** Convierte a JPEG normalizado: gira según la cámara, reduce, pone fondo blanco a las transparencias y quita metadatos. */
function img_normalizar(string $ruta, int $tipo, bool $cuadrada): string {
    $filtros = [];
    if ($tipo === IMAGETYPE_JPEG && function_exists('exif_read_data')) {   // fotos de celular guardadas "acostadas"
        $o = (int) ((@exif_read_data($ruta))['Orientation'] ?? 1);
        $giro = [2 => 'hflip', 3 => 'hflip,vflip', 4 => 'vflip', 5 => 'transpose=0', 6 => 'transpose=1', 7 => 'transpose=3', 8 => 'transpose=2'][$o] ?? '';
        if ($giro !== '') $filtros[] = $giro;
    }
    if ($cuadrada) $filtros[] = "crop='min(iw,ih)':'min(iw,ih)'";
    $filtros[] = "scale='if(gt(iw,ih),min(" . IMG_LADO . ",iw),-2)':'if(gt(iw,ih),-2,min(" . IMG_LADO . ",ih))':flags=lanczos";
    $grafo = '[0:v]' . implode(',', $filtros) . ',format=rgba,split[img][base];[base]drawbox=x=0:y=0:w=iw:h=ih:color=white:t=fill:replace=1[fondo];[fondo][img]overlay=format=auto,format=yuvj420p[out]';
    $salida = tempnam(sys_get_temp_dir(), 'jpg');
    try {
        ed_ffmpeg(['-noautorotate', '-i', $ruta, '-filter_complex', $grafo, '-map', '[out]', '-frames:v', '1', '-map_metadata', '-1', '-c:v', 'mjpeg', '-q:v', '3', '-f', 'image2', '-update', '1', $salida]);
        $jpg = (string) file_get_contents($salida);
        if ($jpg === '') throw new RuntimeException('FFmpeg no generó la imagen.');
        return $jpg;
    } finally { @unlink($salida); }
}

/** $f es $_FILES['imagenes']. Devuelve [códigos agregados, errores]. Un archivo con error no detiene a los demás. */
function img_subir(PDO $pdo, array $f, array $datos, string $por): array {
    $etiqueta = $datos['etiqueta'] ?? '';
    if ($etiqueta !== 'ia' && $etiqueta !== 'real') return [[], ['Indica si las imágenes son reales o generadas con IA.']];
    $subtipo = ($datos['subtipo'] ?? '') === 'rostro' ? 'rostro' : 'otro';
    if ($etiqueta === 'ia') {
        $herramienta = in_array($datos['herramienta'] ?? '', IMG_HERRAMIENTAS, true) ? $datos['herramienta'] : IMG_HERRAMIENTAS[0];
    } else {
        $fuente = trim((string) preg_replace('/\s+/u', ' ', (string) ($datos['fuente'] ?? '')));
        preg_match('/^.{0,30}/su', $fuente, $m);
        $herramienta = 'Fuente: ' . (($m[0] ?? '') !== '' ? $m[0] : '(indicar)');
    }
    $nombres = array_filter((array) ($f['name'] ?? []), fn($n) => $n !== '');
    if (!$nombres) return [[], ['No seleccionaste ningún archivo.']];
    if (count($nombres) > IMG_MAX_ARCHIVOS) return [[], ['Sube como máximo ' . IMG_MAX_ARCHIVOS . ' imágenes a la vez.']];
    @set_time_limit(180);
    $externos = img_numeros_externos($pdo);
    $borrados = banco_borrados($pdo);
    $enCarpeta = [];
    foreach (glob(__DIR__ . '/../items/' . img_carpeta() . '/*') ?: [] as $a) {
        $d = (string) file_get_contents($a);
        if (!isset($borrados[img_carpeta() . '/' . basename($a)][aia_sha_git($d)])) $enCarpeta[hash('sha256', $d)] = basename($a);
    }

    $agregados = []; $errores = [];
    foreach ((array) $f['name'] as $i => $original) {
        try {
            if ($f['error'][$i] === UPLOAD_ERR_NO_FILE) continue;
            if (in_array($f['error'][$i], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $f['size'][$i] > SUB_MAX_BYTES) throw new RuntimeException('pesa más de 15 MB.');
            if ($f['error'][$i] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'][$i])) throw new RuntimeException('no se recibió completa.');
            $tmp = $f['tmp_name'][$i];
            $g = @getimagesize($tmp);
            if (!$g || !in_array($g[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) throw new RuntimeException('no es una imagen JPG, PNG o WEBP.');
            if (min($g[0], $g[1]) < 256) throw new RuntimeException('es muy pequeña (mínimo 256 px por lado).');
            if ($g[0] * $g[1] > 40000000) throw new RuntimeException('es demasiado grande (máximo 40 megapíxeles).');
            $previa = $enCarpeta[hash_file('sha256', $tmp)] ?? null;
            if ($previa) throw new RuntimeException("ya está en el banco ($previa).");
            try { $jpg = img_normalizar($tmp, $g[2], !empty($datos['cuadrada'])); }
            catch (Throwable $ex) { error_log('subida de imagen: ' . $ex->getMessage()); throw new RuntimeException('no se pudo convertir.'); }
            $sha = hash('sha256', $jpg);
            $st = $pdo->prepare('SELECT i.codigo FROM item_audio_datos d JOIN items i ON i.id = d.item_id WHERE d.sha256 = ?');
            $st->execute([$sha]);
            if ($igual = $st->fetchColumn()) throw new RuntimeException("ya está en el banco ($igual).");
            $agregados[] = img_registrar($pdo, $jpg, $sha, $etiqueta, $subtipo, $herramienta, $externos, $por);
        } catch (PDOException $ex) {
            error_log('subida de imagen: ' . $ex->getMessage());
            $errores[] = $original . ': no se pudo guardar en la base.';
        } catch (Throwable $ex) {
            $errores[] = $original . ': ' . $ex->getMessage();
        }
    }
    return [$agregados, $errores];
}

function img_registrar(PDO $pdo, string $jpg, string $sha, string $etiqueta, string $subtipo, string $herramienta, array $externos, string $por): string {
    $pdo->beginTransaction();
    try {
        $pdo->query('SELECT pg_advisory_xact_lock(' . AIA_BLOQUEO . ')');
        $n = img_siguiente_numero($pdo, $etiqueta, $externos);
        $codigo = banco_config()['tipos']['imagen']['prefijo'] . '-' . sprintf('%03d', $n);
        $archivo = img_carpeta() . '/' . sprintf('%03d', $n) . '.jpg';
        $it = $pdo->prepare("INSERT INTO items (codigo, tipo, categoria, etiqueta, herramienta, archivo, activo, subtipo, detalle, verificado, verificado_por, verificado_en)
                             VALUES (?, 'imagen', ?, ?, ?, ?, TRUE, ?, 'Imagen subida desde el panel', TRUE, ?, now()) RETURNING id");
        $it->execute([$codigo, $subtipo === 'rostro' ? 'Rostro' : 'Otro', $etiqueta, $herramienta, $archivo, $subtipo, $por]);
        $id = (int) $it->fetchColumn();
        $d = $pdo->prepare("INSERT INTO item_audio_datos (item_id, mime, datos, sha256) VALUES (?, 'image/jpeg', ?, ?)");
        $d->bindValue(1, $id, PDO::PARAM_INT); $d->bindValue(2, aia_lob($jpg), PDO::PARAM_LOB); $d->bindValue(3, $sha);
        $d->execute();
        if (aia_hay_borrados($pdo)) $pdo->prepare('DELETE FROM audio_borrados WHERE archivo = ? AND sha_git = ?')->execute([$archivo, aia_sha_git($jpg)]);
        $pdo->commit();
        return $codigo;
    } catch (Throwable $ex) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $ex; }
}

function img_ids(array $ids): array { return array_values(array_unique(array_filter(array_map('intval', $ids), fn($x) => $x > 0))); }

function img_retirar(PDO $pdo, array $ids, bool $retirar): int {
    $st = $pdo->prepare("UPDATE items SET retirado = ?, activo = ? WHERE id = ? AND tipo = 'imagen'");
    $n = 0;
    foreach (img_ids($ids) as $id) { $st->execute([$retirar ? 't' : 'f', $retirar ? 'f' : 't', $id]); $n += $st->rowCount(); }
    return $n;
}

/** Elimina imágenes que nunca se usaron en una evaluación. El número queda libre. Devuelve [eliminadas, rechazadas]. */
function img_eliminar(PDO $pdo, array $ids): array {
    $ids = img_ids($ids); $eliminadas = []; $rechazadas = [];
    if (!$ids) return [$eliminadas, $rechazadas];
    if (!aia_hay_borrados($pdo)) throw new RuntimeException('Antes de eliminar, ejecuta sql/migracion_audios_reales.sql en la base de datos.');
    $pdo->beginTransaction();
    try {
        $pdo->query('SELECT pg_advisory_xact_lock(' . AIA_BLOQUEO . ')');
        foreach ($ids as $id) {
            $st = $pdo->prepare("SELECT codigo, archivo, (SELECT COUNT(*) FROM respuestas r WHERE r.item_id = items.id) + (SELECT COUNT(*) FROM evaluacion_items e WHERE e.item_id = items.id) AS usos
                                 FROM items WHERE id = ? AND tipo = 'imagen'");
            $st->execute([$id]);
            $it = $st->fetch();
            if (!$it) continue;
            if ((int) $it['usos'] > 0) { $rechazadas[] = $it['codigo'] . ': ya se usó en evaluaciones; solo se puede retirar, para conservar el historial.'; continue; }
            $copias = [];
            $f = __DIR__ . '/../items/' . $it['archivo'];
            if (is_file($f)) $copias[] = (string) file_get_contents($f);
            $d = $pdo->prepare('SELECT datos FROM item_audio_datos WHERE item_id = ?'); $d->execute([$id]);
            if (($x = $d->fetchColumn()) !== false) $copias[] = aia_leer_lob($x);
            foreach ($copias as $datos) {
                $pdo->prepare("INSERT INTO audio_borrados (archivo, sha_git) VALUES (?, ?) ON CONFLICT (archivo, sha_git) DO UPDATE SET github_estado = 'pendiente'")
                    ->execute([$it['archivo'], aia_sha_git($datos)]);
            }
            $pdo->prepare('DELETE FROM items WHERE id = ?')->execute([$id]);
            $eliminadas[] = $it['codigo'];
        }
        $pdo->commit();
    } catch (Throwable $ex) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $ex; }
    return [$eliminadas, $rechazadas];
}

/** Deja GitHub igual que el panel: sube las imágenes guardadas en Neon que falten y borra las eliminadas. */
function img_sincronizar_github(PDO $pdo): array {
    if (!aia_github_ok()) return [false, 'GitHub no está configurado (faltan GITHUB_TOKEN y GITHUB_REPO). Las imágenes funcionan desde Neon.'];
    try {
        $listado = aia_gh_listar(IMG_RUTA_REPO);
        $cambios = []; $borradas = 0; $subidas = 0;
        $borr = aia_hay_borrados($pdo) ? $pdo->query("SELECT id, archivo, sha_git FROM audio_borrados WHERE github_estado <> 'ok' AND archivo LIKE 'imagenes/%'")->fetchAll() : [];
        foreach ($borr as $x) {
            if (($listado[basename($x['archivo'])] ?? null) === trim($x['sha_git'])) { $cambios[IMG_RUTA_REPO . '/' . basename($x['archivo'])] = null; $borradas++; }
        }
        $guardadas = $pdo->query("SELECT i.id, i.archivo FROM items i JOIN item_audio_datos d ON d.item_id = i.id WHERE i.tipo = 'imagen'")->fetchAll();
        $leer = $pdo->prepare('SELECT datos FROM item_audio_datos WHERE item_id = ?');
        foreach ($guardadas as $g) {
            $leer->execute([$g['id']]);
            $datos = aia_leer_lob($leer->fetchColumn());
            $nombre = basename($g['archivo']); $ruta = IMG_RUTA_REPO . '/' . $nombre;
            if (array_key_exists($ruta, $cambios) && $cambios[$ruta] === null) { $borradas--; unset($cambios[$ruta]); }
            if (($listado[$nombre] ?? null) !== aia_sha_git($datos)) { $cambios[$ruta] = $datos; $subidas++; }
        }
        if ($cambios) aia_gh_commit($cambios, "Imagenes: $subidas agregada(s), $borradas eliminada(s) desde el panel de administrador");
        if ($borr) $pdo->prepare("UPDATE audio_borrados SET github_estado = 'ok' WHERE id = ANY (?::int[])")->execute(['{' . implode(',', array_column($borr, 'id')) . '}']);
        return [true, $cambios ? "GitHub actualizado: $subidas subida(s), $borradas eliminada(s). Render puede tardar unos minutos en redesplegar el sitio." : 'GitHub ya estaba al día.'];
    } catch (Throwable $ex) {
        return [false, 'No se pudo sincronizar con GitHub: ' . $ex->getMessage() . '. Los cambios en Neon se conservaron.'];
    }
}
