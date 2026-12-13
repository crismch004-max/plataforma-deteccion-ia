<?php
// Módulo de audios generados con IA (solo administrador): generación con Google Cloud Text-to-Speech, aprobación,
// numeración automática, registro en Neon y respaldo en GitHub. Solo toca audios con etiqueta "ia": los reales no se modifican.
//
// Variables de entorno (Render):
//   GOOGLE_TTS_API_KEY            clave de API de Google Cloud (Text-to-Speech API activada)
//   GOOGLE_TTS_LIMITE_CARACTERES  tope mensual propio para no salir de la cuota gratuita (por defecto 250000)
//   GOOGLE_TTS_SAMPLE_RATE        opcional (p. ej. 44100); si se omite se usa la frecuencia natural de la voz
//   GITHUB_TOKEN                  token con permiso de escritura de "Contents" solo sobre este repositorio
//   GITHUB_REPO                   usuario/repositorio        GITHUB_BRANCH  rama (por defecto main)
//   GOOGLE_TTS_URL, GITHUB_API_URL  solo para pruebas con servidores simulados

require_once __DIR__ . '/elevenlabs.php';
require_once __DIR__ . '/efectos_audio.php';

const AIA_RUTA_REPO = 'public/items/audios';   // carpeta del repositorio donde se guardan los .mp3
const AIA_MAX_CARACTERES = 1500;               // por audio (Google admite hasta 5000 bytes por solicitud)
const AIA_MAX_LOTE = 10;                       // audios por solicitud del formulario
const AIA_BLOQUEO = 724001;                    // clave del bloqueo para asignar números sin duplicados

function aia_env(string $clave, string $defecto = ''): string {
    $v = getenv($clave);
    return ($v === false || $v === '') ? $defecto : $v;
}
function aia_google_ok(): bool { return aia_env('GOOGLE_TTS_API_KEY') !== ''; }
function aia_tts_ok(): bool { return aia_google_ok() || el_ok(); }
function aia_motor(string $voz): string { return el_es_voz($voz) ? 'ElevenLabs' : 'Google Cloud TTS'; }
function aia_github_ok(): bool { return aia_env('GITHUB_TOKEN') !== '' && preg_match('#^[\w.-]+/[\w.-]+$#', aia_env('GITHUB_REPO')) === 1; }
function aia_limite_mensual(): int { return max(0, (int) aia_env('GOOGLE_TTS_LIMITE_CARACTERES', '250000')); }

function aia_http(string $metodo, string $url, array $cabeceras, ?string $cuerpo = null, int $espera = 40): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $cabeceras,
                            CURLOPT_TIMEOUT => $espera, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_USERAGENT => 'detecta-la-ia-admin']);
    if ($cuerpo !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, $cuerpo); }
    $resp = curl_exec($ch);
    if ($resp === false) { $e = curl_error($ch); curl_close($ch); throw new RuntimeException('No se pudo conectar con el servicio: ' . $e); }
    $codigo = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$codigo, (string) $resp];
}

// ---------------------------------------------------------------- Google Cloud Text-to-Speech

function aia_google(string $metodo, string $ruta, ?array $cuerpo = null): array {
    $url = rtrim(aia_env('GOOGLE_TTS_URL', 'https://texttospeech.googleapis.com'), '/') . $ruta;
    [$c, $r] = aia_http($metodo, $url, ['X-Goog-Api-Key: ' . aia_env('GOOGLE_TTS_API_KEY'), 'Content-Type: application/json'],
                        $cuerpo === null ? null : json_encode($cuerpo, JSON_UNESCAPED_UNICODE));
    $j = json_decode($r, true);
    if ($c < 200 || $c >= 300) { throw new RuntimeException('Google Text-to-Speech: ' . ($j['error']['message'] ?? ('error HTTP ' . $c))); }
    return is_array($j) ? $j : [];
}

/** Acentos / variantes del español según el código de idioma. */
function aia_nombre_idioma(string $codigo): string {
    static $n = ['es-ES' => 'España', 'es-US' => 'Latinoamérica (EE. UU.)', 'es-MX' => 'México', 'es-AR' => 'Argentina', 'es-CO' => 'Colombia',
                 'es-CL' => 'Chile', 'es-PE' => 'Perú', 'es-VE' => 'Venezuela', 'es-EC' => 'Ecuador', 'es-419' => 'Latinoamérica'];
    if ($codigo === EL_IDIOMA) return 'ElevenLabs (voces de tu cuenta)';
    return ($n[$codigo] ?? $codigo) . ' (' . $codigo . ')';
}
function aia_tipo_voz(string $nombre): string {
    foreach (['Chirp3-HD' => 'Chirp 3 HD', 'Chirp-HD' => 'Chirp HD', 'Neural2' => 'Neural2', 'Studio' => 'Studio', 'Wavenet' => 'WaveNet',
              'Polyglot' => 'Polyglot', 'Standard' => 'Standard', 'News' => 'News', 'Casual' => 'Casual'] as $k => $v) {
        if (stripos($nombre, $k) !== false) return $v;
    }
    return 'Otra';
}

/** Voces disponibles de los proveedores configurados (se guardan 6 horas en un archivo temporal para no consultar a cada visita).
 *  Si un proveedor falla y el otro responde, se muestran las voces del que respondió y el fallo queda en $GLOBALS['aia_aviso_voces']. */
function aia_voces(bool $forzar = false): array {
    $cache = sys_get_temp_dir() . '/aia_voces_' . md5('v2' . aia_env('GOOGLE_TTS_URL') . aia_env('GOOGLE_TTS_API_KEY') . '|' . aia_env('ELEVENLABS_URL') . aia_env('ELEVENLABS_API_KEY')) . '.json';
    if (!$forzar && is_file($cache) && time() - filemtime($cache) < 21600) {
        $v = json_decode((string) file_get_contents($cache), true);
        if (is_array($v) && $v) return $v;
    }
    $voces = []; $fallos = [];
    if (el_ok()) { try { $voces = el_voces(); } catch (Throwable $ex) { $fallos[] = $ex->getMessage(); } }
    if (aia_google_ok()) { try { $voces = array_merge($voces, aia_voces_google()); } catch (Throwable $ex) { $fallos[] = $ex->getMessage(); } }
    if (!$voces && $fallos) throw new RuntimeException(implode(' ', $fallos));
    $GLOBALS['aia_aviso_voces'] = implode(' ', $fallos);
    if ($voces && !$fallos) { @file_put_contents($cache, json_encode($voces)); }
    return $voces;
}

function aia_voces_google(): array {
    $j = aia_google('GET', '/v1/voices');
    $voces = [];
    foreach ($j['voices'] ?? [] as $v) {
        $idioma = $v['languageCodes'][0] ?? '';
        if (strpos($idioma, 'es-') !== 0 || empty($v['name'])) continue;
        $voces[] = ['nombre' => $v['name'], 'idioma' => $idioma, 'genero' => strtolower($v['ssmlGender'] ?? ''), 'tipo' => aia_tipo_voz($v['name'])];
    }
    usort($voces, fn($a, $b) => [$a['idioma'], $a['tipo'], $a['nombre']] <=> [$b['idioma'], $b['tipo'], $b['nombre']]);
    return $voces;
}

function aia_sintetizar(string $texto, string $idioma, string $voz, float $velocidad, float $tono, ?array $op = null): string {
    if (el_es_voz($voz)) return el_sintetizar($texto, $voz, $velocidad, $op);
    $audio = ['audioEncoding' => 'MP3', 'speakingRate' => $velocidad];
    if (abs($tono) > 0.001 && stripos($voz, 'chirp') === false) { $audio['pitch'] = $tono; }   // las voces Chirp no admiten tono
    if (aia_env('GOOGLE_TTS_SAMPLE_RATE') !== '') { $audio['sampleRateHertz'] = (int) aia_env('GOOGLE_TTS_SAMPLE_RATE'); }
    $j = aia_google('POST', '/v1/text:synthesize', ['input' => ['text' => $texto], 'voice' => ['languageCode' => $idioma, 'name' => $voz], 'audioConfig' => $audio]);
    $bin = base64_decode((string) ($j['audioContent'] ?? ''), true);
    if ($bin === false || $bin === '') { throw new RuntimeException('Google no devolvió audio.'); }
    return $bin;
}

function aia_uso_mes(PDO $pdo): int {
    return (int) $pdo->query("SELECT COALESCE(SUM(caracteres), 0) FROM audio_tts_uso WHERE creado_en >= date_trunc('month', now())")->fetchColumn();
}

/** Cantidad de caracteres (no de bytes), sin depender de la extensión mbstring. */
function aia_largo(string $s): int { return function_exists('mb_strlen') ? mb_strlen($s) : (int) preg_match_all('/./su', $s); }

function aia_lob(string $datos) {
    $f = fopen('php://temp', 'r+'); fwrite($f, $datos); rewind($f); return $f;
}
function aia_leer_lob($v): string { return is_resource($v) ? (string) stream_get_contents($v) : (string) $v; }

/** ¿Ya existe la columna donde se anota la interpretación (sql/migracion_interpretacion.sql)? */
function aia_hay_ajustes(PDO $pdo): bool {
    static $ok = null;
    if ($ok === null) {
        $ok = (bool) $pdo->query("SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'audio_borradores' AND column_name = 'ajustes'")->fetchColumn();
    }
    return $ok;
}

/** Recorta la ficha si la columna items.detalle tiene un largo máximo, para que no falle la aprobación. */
function aia_recortar_detalle(PDO $pdo, string $detalle): string {
    static $max = null;
    if ($max === null) {
        $max = (int) $pdo->query("SELECT character_maximum_length FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'items' AND column_name = 'detalle'")->fetchColumn();
    }
    if ($max <= 0 || aia_largo($detalle) <= $max) return $detalle;
    preg_match('/^.{0,' . $max . '}/su', $detalle, $m);
    return $m[0];
}

/** Genera un borrador por cada texto. Devuelve [creados, errores, ids]. Respeta el tope mensual de caracteres. */
function aia_generar(PDO $pdo, array $textos, string $idioma, string $voz, string $genero, float $velocidad, float $tono, array $opciones = []): array {
    if (el_es_voz($voz) ? !el_ok() : !aia_google_ok()) throw new RuntimeException('Falta la variable ' . (el_es_voz($voz) ? 'ELEVENLABS_API_KEY' : 'GOOGLE_TTS_API_KEY') . '.');
    if (!preg_match('/^[a-z]{2,3}-[A-Za-z0-9]{2,4}$/', $idioma) || !preg_match('/^[A-Za-z0-9._-]{3,80}$/', $voz)) throw new RuntimeException('Voz o idioma no válidos.');
    $velocidad = min(1.3, max(0.7, $velocidad)); $tono = min(6.0, max(-6.0, $tono));
    $op = el_es_voz($voz) ? el_opciones($opciones) : null;
    if ($op) {   // ElevenLabs: se guarda la velocidad realmente enviada (v4 no la admite) y no hay control de tono
        $velocidad = (float) (el_ajustes($op, $velocidad)['speed'] ?? 1.0); $tono = 0.0;
    }
    $creados = 0; $errores = []; $ids = [];
    foreach (array_slice($textos, 0, AIA_MAX_LOTE) as $i => $t) {
        if ($op) $t = el_etiquetas($op) . $t;   // la emoción queda escrita en el texto del borrador
        $n = aia_largo($t);
        $etq = 'Texto ' . ($i + 1);
        if ($n < 3) { $errores[] = "$etq: es demasiado corto."; continue; }
        if ($n > AIA_MAX_CARACTERES) { $errores[] = "$etq: supera $n de " . AIA_MAX_CARACTERES . ' caracteres.'; continue; }
        if (aia_uso_mes($pdo) + $n > aia_limite_mensual()) { $errores[] = "$etq: se alcanzaría el tope mensual de " . number_format(aia_limite_mensual(), 0, ',', '.') . ' caracteres.'; continue; }
        try {
            $mp3 = aia_sintetizar($t, $idioma, $voz, $velocidad, $tono, $op);
        } catch (Throwable $ex) { $errores[] = "$etq: " . $ex->getMessage(); continue; }
        $pdo->beginTransaction();
        $st = $pdo->prepare('INSERT INTO audio_borradores (texto, idioma, voz, genero, velocidad, tono, caracteres, mime, datos) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id');
        $st->bindValue(1, $t); $st->bindValue(2, $idioma); $st->bindValue(3, $voz); $st->bindValue(4, $genero ?: null);
        $st->bindValue(5, $velocidad); $st->bindValue(6, $tono); $st->bindValue(7, $n, PDO::PARAM_INT); $st->bindValue(8, 'audio/mpeg');
        $st->bindValue(9, aia_lob($mp3), PDO::PARAM_LOB);
        $st->execute();
        $nuevo = (int) $st->fetchColumn();
        if ($op && aia_hay_ajustes($pdo)) {
            $pdo->prepare('UPDATE audio_borradores SET ajustes = ? WHERE id = ?')->execute([el_resumen($op, $velocidad), $nuevo]);
        }
        $pdo->prepare('INSERT INTO audio_tts_uso (caracteres, voz) VALUES (?, ?)')->execute([$n, $voz]);
        $pdo->commit();
        $creados++; $ids[] = $nuevo;
    }
    return [$creados, $errores, $ids];
}

// ---------------------------------------------------------------- numeración

function aia_prefijo(): string { return banco_config()['tipos']['audio']['prefijo']; }

/** Rangos de números de una etiqueta ('ia' o 'real'), de menor a mayor (de banco_config.php). */
function aia_rangos(string $etiqueta): array {
    $r = array_values(array_filter(banco_config()['rangos'], fn($x) => $x['etiqueta'] === $etiqueta));
    usort($r, fn($a, $b) => $a['desde'] <=> $b['desde']);
    return $r;
}

/** Números ocupados fuera de la tabla items: carpeta del servidor y GitHub (si está configurado).
 *  Los archivos eliminados desde el panel no cuentan, aunque todavía no se hayan borrado de ahí. */
function aia_numeros_externos(PDO $pdo): array {
    $u = []; $aviso = null;
    $carpeta = banco_config()['tipos']['audio']['carpeta'];
    $dir = __DIR__ . '/../items/' . $carpeta;
    $borrados = banco_borrados($pdo);
    foreach (is_dir($dir) ? scandir($dir) : [] as $n) {
        if (!preg_match('/^(\d{1,4})\./', $n, $m)) continue;
        $b = $borrados[$carpeta . '/' . $n] ?? null;
        if ($b && isset($b[aia_sha_git((string) file_get_contents($dir . '/' . $n))])) continue;
        $u[(int) $m[1]] = true;
    }
    if (aia_github_ok()) {
        try {
            foreach (aia_gh_listar() as $n => $sha) {
                if (preg_match('/^(\d{1,4})\./', $n, $m) && !isset($borrados[$carpeta . '/' . $n][$sha])) { $u[(int) $m[1]] = true; }
            }
        } catch (Throwable $ex) { $aviso = 'No se pudo consultar GitHub para comprobar números usados: ' . $ex->getMessage(); }
    }
    return [$u, $aviso];
}

/** Primeros $cuantos números libres de la etiqueta: rellena los espacios que dejaron los eliminados. */
function aia_siguientes_numeros(PDO $pdo, int $cuantos, array $externos, string $etiqueta = 'ia'): array {
    $usados = $externos;
    foreach ($pdo->query("SELECT codigo FROM items WHERE tipo = 'audio'")->fetchAll(PDO::FETCH_COLUMN) as $c) {
        if (preg_match('/-(\d+)$/', $c, $m)) { $usados[(int) $m[1]] = true; }
    }
    foreach ($pdo->query("SELECT numero FROM audio_ia_registro WHERE estado <> 'eliminado'")->fetchAll(PDO::FETCH_COLUMN) as $n) { $usados[(int) $n] = true; }
    $res = [];
    foreach (aia_rangos($etiqueta) as $r) {
        for ($n = $r['desde']; $n <= $r['hasta'] && count($res) < $cuantos; $n++) {
            if (!isset($usados[$n])) { $res[] = $n; }
        }
    }
    if (count($res) < $cuantos) throw new RuntimeException('Se agotaron los números para audios ' . ($etiqueta === 'ia' ? 'IA' : 'reales') . '. Agrega otro rango en public/inc/banco_config.php.');
    return $res;
}

/** Anota un audio nuevo en el registro (la cola de sincronización con GitHub). Reemplaza lo que hubiera con ese número. */
function aia_anotar_registro(PDO $pdo, array $d): void {
    $d += ['item_id' => null, 'motor' => null, 'idioma' => null, 'voz' => null, 'genero' => null, 'velocidad' => null, 'tono' => null, 'texto' => null, 'caracteres' => null, 'creado_por' => null];
    $campos = ['numero', 'codigo', 'archivo', 'item_id', 'motor', 'idioma', 'voz', 'genero', 'velocidad', 'tono', 'texto', 'caracteres', 'creado_por'];
    $pdo->prepare('INSERT INTO audio_ia_registro (' . implode(', ', $campos) . ", estado) VALUES (" . str_repeat('?, ', count($campos)) . "'activo')
                   ON CONFLICT (numero) DO UPDATE SET " . implode(', ', array_map(fn($c) => "$c = EXCLUDED.$c", array_slice($campos, 1))) . ",
                   estado = 'activo', github_estado = 'pendiente', github_error = NULL, github_commit = NULL, actualizado_en = now()")
        ->execute(array_map(fn($c) => $d[$c], $campos));
}

function aia_codigo(int $n): string { return aia_prefijo() . '-' . sprintf('%03d', $n); }
function aia_archivo(int $n): string { return banco_config()['tipos']['audio']['carpeta'] . '/' . sprintf('%03d', $n) . '.mp3'; }

// ---------------------------------------------------------------- aprobación, retiro y eliminación

/** Aprueba borradores: les asigna el siguiente número libre, los registra como ítems IA en Neon y los sube a GitHub. */
function aia_aprobar(PDO $pdo, array $ids, string $por): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($x) => $x > 0)));
    if (!$ids) throw new RuntimeException('No se seleccionó ningún borrador.');
    [$externos, $aviso] = aia_numeros_externos($pdo);   // antes de abrir la transacción: no mantiene la base bloqueada mientras espera a GitHub
    $codigos = [];
    $pdo->beginTransaction();
    try {
        $pdo->query('SELECT pg_advisory_xact_lock(' . AIA_BLOQUEO . ')');
        $st = $pdo->prepare('SELECT id, texto, idioma, voz, genero, velocidad, tono, caracteres FROM audio_borradores WHERE id = ANY (?::int[]) ORDER BY id');
        $st->execute(['{' . implode(',', $ids) . '}']);
        $borradores = $st->fetchAll();
        if (!$borradores) throw new RuntimeException('Los borradores seleccionados ya no existen.');
        $nums = aia_siguientes_numeros($pdo, count($borradores), $externos);
        foreach ($borradores as $i => $b) {
            $n = $nums[$i]; $codigo = aia_codigo($n); $archivo = aia_archivo($n);
            $origen = est_origen((string) $b['voz']);
            if ($origen) {   // copia editada de un audio del banco: hereda su voz y herramienta
                $src = est_item($pdo, $origen);
                if (!$src) throw new RuntimeException('El audio que se estaba editando ya no existe.');
                $st = $pdo->prepare("SELECT encode(sha256(COALESCE(editado, datos)), 'hex') FROM audio_borradores WHERE id = ?");
                $st->execute([$b['id']]);
                if ($st->fetchColumn() === hash('sha256', est_bytes_banco($pdo, $src))) {
                    throw new RuntimeException('No hiciste cambios en la copia de ' . $src['codigo'] . ': ya está en el banco.');
                }
                $b['voz'] = (string) ($src['voz'] ?: 'desconocida');
                $motor = (string) $src['herramienta'];
                $detalle = 'Copia de ' . $src['codigo'] . ' · ' . $motor . ' · ' . $b['voz'];
            } else {
                $motor = aia_motor($b['voz']);
                $detalle = $motor . ' · ' . $b['voz'] . ' · velocidad ' . $b['velocidad'] . ' · tono ' . $b['tono'];
            }
            if (ed_disponible($pdo)) {   // deja constancia en la ficha; los ajustes exactos quedan en audio_originales.edicion
                $st = $pdo->prepare('SELECT 1 FROM audio_borradores WHERE id = ? AND editado IS NOT NULL');
                $st->execute([$b['id']]);
                if ($st->fetchColumn()) $detalle .= ' · editado con FFmpeg';
            }
            if (aia_hay_ajustes($pdo)) {
                $st = $pdo->prepare('SELECT ajustes FROM audio_borradores WHERE id = ?');
                $st->execute([$b['id']]);
                if ($a = $st->fetchColumn()) $detalle .= ' · ' . $a;
            }
            $detalle = aia_recortar_detalle($pdo, $detalle);
            $it = $pdo->prepare("INSERT INTO items (codigo, tipo, categoria, etiqueta, herramienta, archivo, activo, subtipo, detalle, verificado, verificado_por, verificado_en)
                                 VALUES (?, 'audio', ?, 'ia', ?, ?, TRUE, 'voz', ?, TRUE, ?, now()) RETURNING id");
            $it->execute([$codigo, banco_config()['tipos']['audio']['categoria'], $motor, $archivo, $detalle, $por]);
            $item_id = (int) $it->fetchColumn();
            $final = ed_disponible($pdo) ? 'COALESCE(editado, datos)' : 'datos';   // la versión editada, si la hay
            $pdo->prepare("INSERT INTO item_audio_datos (item_id, mime, datos, sha256) SELECT ?, mime, $final, encode(sha256($final), 'hex') FROM audio_borradores WHERE id = ?")
                ->execute([$item_id, $b['id']]);
            if (ed_disponible($pdo)) {   // el original se conserva aparte, con los ajustes que se le aplicaron
                $pdo->prepare('INSERT INTO audio_originales (item_id, mime, datos, edicion) SELECT ?, mime, datos, edicion FROM audio_borradores WHERE id = ? AND editado IS NOT NULL')
                    ->execute([$item_id, $b['id']]);
            }
            aia_anotar_registro($pdo, ['numero' => $n, 'codigo' => $codigo, 'archivo' => $archivo, 'item_id' => $item_id, 'motor' => $motor,
                'idioma' => $b['idioma'], 'voz' => $b['voz'], 'genero' => $b['genero'], 'velocidad' => $b['velocidad'], 'tono' => $b['tono'],
                'texto' => $b['texto'], 'caracteres' => $b['caracteres'], 'creado_por' => $por]);
            $pdo->prepare('DELETE FROM audio_borradores WHERE id = ?')->execute([$b['id']]);
            $codigos[] = $codigo;
        }
        $pdo->commit();
    } catch (Throwable $ex) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $ex; }
    return ['codigos' => $codigos, 'aviso' => $aviso];
}

/** Retira del banco (o reactiva) audios IA sin borrar nada. Un audio retirado no vuelve a activarse con la sincronización. */
function aia_retirar(PDO $pdo, array $item_ids, bool $retirar, string $etiqueta = 'ia'): int {
    $ids = array_values(array_unique(array_filter(array_map('intval', $item_ids), fn($x) => $x > 0)));
    if (!$ids) return 0;
    $n = 0;
    foreach ($ids as $id) {
        if ($retirar) {
            $st = $pdo->prepare("UPDATE items SET retirado = TRUE, activo = FALSE WHERE id = ? AND tipo = 'audio' AND etiqueta = ?");
            $st->execute([$id, $etiqueta]); $n += $st->rowCount();
        } else {
            $st = $pdo->prepare("UPDATE items SET retirado = FALSE, activo = TRUE
                                 WHERE id = ? AND tipo = 'audio' AND etiqueta = ?
                                   AND (EXISTS (SELECT 1 FROM item_audio_datos d WHERE d.item_id = items.id) OR ?)");
            $st->execute([$id, $etiqueta, aia_archivo_local($pdo, $id) ? 't' : 'f']); $n += $st->rowCount();
        }
    }
    return $n;
}
function aia_archivo_local(PDO $pdo, int $item_id): bool {
    $st = $pdo->prepare('SELECT archivo FROM items WHERE id = ?'); $st->execute([$item_id]);
    $a = $st->fetchColumn();
    return $a && is_file(__DIR__ . '/../items/' . $a);
}

/** ¿Ya se ejecutó sql/migracion_audios_reales.sql? */
function aia_hay_borrados(PDO $pdo): bool {
    static $ok = null;
    return $ok ??= (bool) $pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = 'audio_borrados'")->fetchColumn();
}

/** Elimina audios de una etiqueta de Neon y (al sincronizar) de GitHub. Solo si nunca se usaron en una evaluación.
 *  El número queda libre. Devuelve [eliminados, rechazados]. */
function aia_eliminar(PDO $pdo, array $item_ids, string $etiqueta = 'ia'): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $item_ids), fn($x) => $x > 0)));
    $eliminados = []; $rechazados = [];
    if (!$ids) return [$eliminados, $rechazados];
    if (!aia_hay_borrados($pdo)) throw new RuntimeException('Antes de eliminar, ejecuta sql/migracion_audios_reales.sql en la base de datos.');
    $pdo->beginTransaction();
    try {
        $pdo->query('SELECT pg_advisory_xact_lock(' . AIA_BLOQUEO . ')');
        foreach ($ids as $id) {
            $st = $pdo->prepare("SELECT id, codigo, archivo, tipo, etiqueta,
                                        (SELECT COUNT(*) FROM respuestas r WHERE r.item_id = items.id) AS resp,
                                        (SELECT COUNT(*) FROM evaluacion_items e WHERE e.item_id = items.id) AS planes
                                 FROM items WHERE id = ?");
            $st->execute([$id]);
            $it = $st->fetch();
            if (!$it || $it['tipo'] !== 'audio' || $it['etiqueta'] !== $etiqueta) { $rechazados[] = ($it['codigo'] ?? "#$id") . ': no pertenece a esta sección.'; continue; }
            if ((int) $it['resp'] > 0 || (int) $it['planes'] > 0) { $rechazados[] = $it['codigo'] . ': ya se usó en evaluaciones; solo se puede retirar, para conservar el historial.'; continue; }
            // Se anota la huella de cada copia del archivo (carpeta y Neon).
            $copias = [];
            $f = __DIR__ . '/../items/' . $it['archivo'];
            if (is_file($f)) $copias[] = (string) file_get_contents($f);
            $d = $pdo->prepare('SELECT datos FROM item_audio_datos WHERE item_id = ?'); $d->execute([$id]);
            if (($x = $d->fetchColumn()) !== false) $copias[] = aia_leer_lob($x);
            foreach ($copias as $datos) {
                $pdo->prepare("INSERT INTO audio_borrados (archivo, sha_git) VALUES (?, ?) ON CONFLICT (archivo, sha_git) DO UPDATE SET github_estado = 'pendiente'")
                    ->execute([$it['archivo'], aia_sha_git($datos)]);
            }
            preg_match('/-(\d+)$/', $it['codigo'], $m);
            $pdo->prepare('DELETE FROM audio_ia_registro WHERE numero = ?')->execute([(int) $m[1]]);
            $pdo->prepare('DELETE FROM items WHERE id = ?')->execute([$id]);   // también borra su copia en item_audio_datos
            $eliminados[] = $it['codigo'];
        }
        $pdo->commit();
    } catch (Throwable $ex) { if ($pdo->inTransaction()) { $pdo->rollBack(); } throw $ex; }
    return [$eliminados, $rechazados];
}

// ---------------------------------------------------------------- GitHub

function aia_gh(string $metodo, string $ruta, ?array $cuerpo = null, bool $permitir404 = false): ?array {
    $url = rtrim(aia_env('GITHUB_API_URL', 'https://api.github.com'), '/') . '/repos/' . aia_env('GITHUB_REPO') . $ruta;
    [$c, $r] = aia_http($metodo, $url, ['Authorization: Bearer ' . aia_env('GITHUB_TOKEN'), 'Accept: application/vnd.github+json',
                                        'X-GitHub-Api-Version: 2022-11-28', 'Content-Type: application/json'],
                        $cuerpo === null ? null : json_encode($cuerpo), 60);
    if ($c === 404 && $permitir404) return null;
    $j = json_decode($r, true);
    if ($c < 200 || $c >= 300) { throw new RuntimeException('GitHub: ' . ($j['message'] ?? ('error HTTP ' . $c)) . ' (' . $c . ')'); }
    return is_array($j) ? $j : [];
}
function aia_rama(): string { return aia_env('GITHUB_BRANCH', 'main'); }

/** Archivos de la carpeta de audios en GitHub: [nombre => sha]. */
function aia_gh_listar(string $carpeta = AIA_RUTA_REPO): array {
    $j = aia_gh('GET', '/contents/' . $carpeta . '?ref=' . rawurlencode(aia_rama()), null, true);
    $r = [];
    foreach ($j ?? [] as $f) { if (($f['type'] ?? '') === 'file') { $r[$f['name']] = $f['sha']; } }
    return $r;
}
function aia_sha_git(string $datos): string { return sha1('blob ' . strlen($datos) . "\0" . $datos); }

/** Un solo commit con varios cambios: [ruta => contenido binario] para agregar o actualizar, [ruta => null] para borrar. Devuelve el sha del commit. */
function aia_gh_commit(array $cambios, string $mensaje): string {
    $mensaje .= ' [skip render]';   // Render no vuelve a desplegar: los archivos nuevos ya se leen desde Neon
    for ($intento = 1; ; $intento++) {
        $ref = aia_gh('GET', '/git/ref/heads/' . rawurlencode(aia_rama()));
        $padre = $ref['object']['sha'];
        $base = aia_gh('GET', '/git/commits/' . $padre)['tree']['sha'];
        $arbol = [];
        foreach ($cambios as $ruta => $datos) {
            if ($datos === null) { $arbol[] = ['path' => $ruta, 'mode' => '100644', 'type' => 'blob', 'sha' => null]; continue; }
            $b = aia_gh('POST', '/git/blobs', ['content' => base64_encode($datos), 'encoding' => 'base64']);
            $arbol[] = ['path' => $ruta, 'mode' => '100644', 'type' => 'blob', 'sha' => $b['sha']];
        }
        $t = aia_gh('POST', '/git/trees', ['base_tree' => $base, 'tree' => $arbol]);
        $c = aia_gh('POST', '/git/commits', ['message' => $mensaje, 'tree' => $t['sha'], 'parents' => [$padre]]);
        try {
            aia_gh('PATCH', '/git/refs/heads/' . rawurlencode(aia_rama()), ['sha' => $c['sha']]);
            return $c['sha'];
        } catch (RuntimeException $ex) {
            if ($intento >= 2 || strpos($ex->getMessage(), '(422)') === false) throw $ex;   // alguien hizo otro commit a la vez: se reintenta una vez
        }
    }
}

/** Sube o borra en GitHub lo que quedó pendiente en el registro. Devuelve [ok, mensaje]. */
function aia_sincronizar_github(PDO $pdo): array {
    if (!aia_github_ok()) return [false, 'GitHub no está configurado (faltan GITHUB_TOKEN y GITHUB_REPO). Los audios funcionan desde Neon.'];
    $pend = $pdo->query("SELECT numero, codigo, archivo, estado, item_id FROM audio_ia_registro WHERE github_estado <> 'ok' ORDER BY numero")->fetchAll();
    $borr = aia_hay_borrados($pdo) ? $pdo->query("SELECT id, archivo, sha_git FROM audio_borrados WHERE github_estado <> 'ok' AND archivo LIKE 'audios/%'")->fetchAll() : [];
    if (!$pend && !$borr) return [true, 'GitHub ya estaba al día.'];
    try {
        $listado = aia_gh_listar();
        $cambios = []; $ya_ok = []; $subidos = 0; $borrados = 0; $sin_datos = [];
        foreach ($borr as $x) {   // solo se borra si en GitHub sigue exactamente el archivo eliminado
            $nombre = basename($x['archivo']);
            if (($listado[$nombre] ?? null) === trim($x['sha_git'])) { $cambios[AIA_RUTA_REPO . '/' . $nombre] = null; $borrados++; }
        }
        foreach ($pend as $p) {
            $nombre = basename($p['archivo']); $ruta = AIA_RUTA_REPO . '/' . $nombre;
            if ($p['estado'] === 'eliminado') {
                if (isset($listado[$nombre])) { $cambios[$ruta] = null; $borrados++; }
                $ya_ok[] = $p['numero']; continue;
            }
            $st = $pdo->prepare('SELECT datos FROM item_audio_datos WHERE item_id = ?'); $st->execute([$p['item_id']]);
            $datos = $st->fetchColumn();
            $datos = $datos === false ? null : aia_leer_lob($datos);
            if ($datos === null || $datos === '') { $sin_datos[] = $p['codigo']; continue; }
            if (array_key_exists($ruta, $cambios) && $cambios[$ruta] === null) { $borrados--; unset($cambios[$ruta]); }   // el archivo nuevo reemplaza al borrado
            if (($listado[$nombre] ?? null) !== aia_sha_git($datos)) { $cambios[$ruta] = $datos; $subidos++; }
            $ya_ok[] = $p['numero'];
        }
        $commit = $cambios ? aia_gh_commit($cambios, 'Audios: ' . $subidos . ' agregado(s), ' . $borrados . ' eliminado(s) desde el panel de administrador') : null;
        $up = $pdo->prepare("UPDATE audio_ia_registro SET github_estado = 'ok', github_error = NULL, github_commit = COALESCE(?, github_commit), actualizado_en = now() WHERE numero = ANY (?::int[])");
        $up->execute([$commit, '{' . implode(',', $ya_ok) . '}']);
        if ($borr) { $pdo->prepare("UPDATE audio_borrados SET github_estado = 'ok' WHERE id = ANY (?::int[])")->execute(['{' . implode(',', array_column($borr, 'id')) . '}']); }
        $msg = "GitHub actualizado: $subidos subido(s), $borrados eliminado(s)." . ($commit ? ' El sitio no se reinicia: ya usa la copia de Neon.' : '');
        if ($sin_datos) { $msg .= ' Sin copia en Neon (no se pudo subir): ' . implode(', ', $sin_datos) . '.'; }
        return [!$sin_datos, $msg];
    } catch (Throwable $ex) {
        $pdo->exec("UPDATE audio_ia_registro SET github_estado = 'error', github_error = " . $pdo->quote(substr($ex->getMessage(), 0, 300)) . " WHERE github_estado <> 'ok'");
        return [false, 'No se pudo sincronizar con GitHub: ' . $ex->getMessage() . '. Los cambios en Neon se conservaron; reintenta con "Sincronizar con GitHub".'];
    }
}

// ---------------------------------------------------------------- entrega de audio guardado en la base (con soporte de rangos)

function aia_enviar_bytes(string $datos, string $mime): void {
    $tam = strlen($datos); $ini = 0; $fin = $tam - 1; $parcial = false;
    if (isset($_SERVER['HTTP_RANGE'])) {
        if (!preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m) || ($m[1] === '' && $m[2] === '')) {
            http_response_code(416); header('Content-Range: bytes */' . $tam); exit;
        }
        if ($m[1] === '') { $ini = max(0, $tam - (int) $m[2]); } else { $ini = (int) $m[1]; if ($m[2] !== '') { $fin = min($fin, (int) $m[2]); } }
        if ($ini > $fin || $ini >= $tam) { http_response_code(416); header('Content-Range: bytes */' . $tam); exit; }
        $parcial = true;
    }
    while (ob_get_level() > 0) { ob_end_clean(); }
    http_response_code($parcial ? 206 : 200);
    header('Content-Type: ' . $mime); header('Accept-Ranges: bytes'); header('Content-Length: ' . ($fin - $ini + 1));
    if ($parcial) { header('Content-Range: bytes ' . $ini . '-' . $fin . '/' . $tam); }
    header('Cache-Control: private, max-age=3600'); header('X-Content-Type-Options: nosniff'); header('Content-Disposition: inline');
    echo substr($datos, $ini, $fin - $ini + 1);
    exit;
}
