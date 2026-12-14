<?php
// Análisis técnico automático de audios e imágenes del banco (lo usa admin_analisis.php).
// Usa FFmpeg y PHP; no necesita tablas nuevas. Los resultados se guardan en archivos temporales del servidor.
// Describe los archivos: NO detecta si algo fue hecho con IA.
require_once __DIR__ . '/efectos_audio.php';   // ed_binario()

const AN_VERSION = 1;
const AN_SR = 44100;

/** Ejecuta ffmpeg con una lista de argumentos (sin consola) y devuelve lo que informa. */
function an_ffmpeg(array $args): string {
    $log = tempnam(sys_get_temp_dir(), 'anl');
    try {
        $proc = @proc_open(array_merge([ed_binario(), '-hide_banner', '-nostdin', '-y'], $args), [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $t);
        if (!is_resource($proc)) throw new RuntimeException('No se pudo ejecutar FFmpeg.');
        $rc = proc_close($proc);
        $salida = (string) file_get_contents($log);
        if ($rc !== 0) throw new RuntimeException('FFmpeg no pudo leer el archivo.');
        return $salida;
    } finally { @unlink($log); }
}

/** Transformada rápida de Fourier (radix 2, en el mismo arreglo). */
function an_fft(array &$re, array &$im): void {
    $n = count($re);
    for ($i = 1, $j = 0; $i < $n; $i++) {
        for ($bit = $n >> 1; $j & $bit; $bit >>= 1) $j ^= $bit;
        $j ^= $bit;
        if ($i < $j) { [$re[$i], $re[$j]] = [$re[$j], $re[$i]]; [$im[$i], $im[$j]] = [$im[$j], $im[$i]]; }
    }
    for ($len = 2; $len <= $n; $len <<= 1) {
        $a = -2 * M_PI / $len; $wr = cos($a); $wi = sin($a); $m = $len >> 1;
        for ($i = 0; $i < $n; $i += $len) {
            $cr = 1.0; $ci = 0.0;
            for ($k = $i; $k < $i + $m; $k++) {
                $q = $k + $m;
                $vr = $re[$q] * $cr - $im[$q] * $ci; $vi = $re[$q] * $ci + $im[$q] * $cr;
                $re[$q] = $re[$k] - $vr; $im[$q] = $im[$k] - $vi; $re[$k] += $vr; $im[$k] += $vi;
                $t = $cr * $wr - $ci * $wi; $ci = $cr * $wi + $ci * $wr; $cr = $t;
            }
        }
    }
}

function an_percentil(array $v, float $p): float { sort($v); return (float) $v[(int) round($p * (count($v) - 1))]; }
function an_db(float $rms): float { return 20 * log10(max($rms, 1e-6)); }

function an_audio(string $ruta): array {
    $pcm = tempnam(sys_get_temp_dir(), 'pcm');
    try {
        $info = an_ffmpeg(['-i', $ruta, '-map', '0:a:0', '-t', '120', '-af', 'ebur128=framelog=verbose', '-ac', '1', '-ar', (string) AN_SR, '-f', 's16le', $pcm]);
        $r = [];
        preg_match('/Audio: ([a-z0-9_]+)[^,\n]*, (\d+) Hz, ([^,\n]+)/i', $info, $m);
        $r['codec'] = strtoupper($m[1] ?? '?'); $r['muestreo'] = (int) ($m[2] ?? 0);
        $r['canales'] = isset($m[3]) ? (str_starts_with($m[3], 'mono') ? 'Mono' : (str_starts_with($m[3], 'stereo') ? 'Estéreo' : $m[3])) : '?';
        $r['kbps'] = preg_match('/bitrate: (\d+) kb/', $info, $m) ? (int) $m[1] : null;
        $r['contenedor'] = preg_match('/Input #0, ([a-z0-9]+)/i', $info, $m) ? strtolower($m[1]) : '';
        $r['volumen'] = preg_match_all('/I:\s+(-?[\d.]+) LUFS/', $info, $m) ? (float) end($m[1]) : null;

        // Nivel en tramos de 50 ms (para pausas y ruido de fondo) y espectro de los tramos con voz.
        $tramo = (int) (AN_SR * 0.05); $niveles = []; $ventanas = [];
        $f = fopen($pcm, 'rb');
        while (($b = fread($f, $tramo * 2)) !== false && strlen($b) >= 2) {
            $x = array_values(unpack('v*', strlen($b) % 2 ? substr($b, 0, -1) : $b));
            $s = 0.0;
            foreach ($x as &$v) { $v = ($v > 32767 ? $v - 65536 : $v) / 32768; $s += $v * $v; }
            unset($v);
            $niveles[] = an_db(sqrt($s / count($x)));
            if (count($x) >= 2048 && count($niveles) % 3 === 0 && count($ventanas) < 120) $ventanas[] = [end($niveles), array_slice($x, 0, 2048)];
        }
        fclose($f);
        if (!$niveles) throw new RuntimeException('El audio está vacío.');
        $r['duracion'] = round(filesize($pcm) / 2 / AN_SR, 1);
        $voz = an_percentil($niveles, 0.95);
        $pausas = 0; $seguidos = 0; $hubo_voz = false;
        foreach ($niveles as $n) {
            if ($n < $voz - 30) { $seguidos++; continue; }
            if ($hubo_voz && $seguidos >= 4) $pausas++;   // silencio de 0,2 s o más entre dos partes habladas
            $seguidos = 0; $hubo_voz = true;
        }
        $r['pausas'] = $pausas;
        $r['pausas_10s'] = $r['duracion'] > 0 ? round($pausas / $r['duracion'] * 10, 1) : 0;
        $r['fondo'] = round($voz - an_percentil($niveles, 0.10));   // cuánto más bajo que la voz está el fondo

        $potencia = array_fill(0, 1024, 0.0);
        foreach ($ventanas as [$nivel, $x]) {
            if ($nivel < $voz - 25) continue;
            foreach ($x as $i => &$v) $v *= 0.5 - 0.5 * cos(2 * M_PI * $i / 2047);
            unset($v);
            $im = array_fill(0, 2048, 0.0);
            an_fft($x, $im);
            for ($k = 0; $k < 1024; $k++) $potencia[$k] += $x[$k] * $x[$k] + $im[$k] * $im[$k];
        }
        $total = array_sum($potencia); $r['hasta_khz'] = null;
        if ($total > 0) {
            $ac = 0.0;
            for ($k = 0; $k < 1024; $k++) { $ac += $potencia[$k]; if ($ac >= 0.99 * $total) break; }
            $r['hasta_khz'] = round($k * AN_SR / 2048 / 1000, 1);
        }
        return $r;
    } finally { @unlink($pcm); }
}

function an_imagen(string $ruta): array {
    $g = @getimagesize($ruta);
    if (!$g) throw new RuntimeException('No es una imagen que se pueda leer.');
    [$w, $h] = $g;
    $datos = (string) file_get_contents($ruta);
    $r = ['ancho' => $w, 'alto' => $h, 'lado' => max($w, $h), 'peso_kb' => (int) round(strlen($datos) / 1024),
          'formato' => strtoupper(str_replace('image/', '', (string) $g['mime'])),
          'forma' => abs($w / $h - 1) < 0.02 ? 'Cuadrada' : ($w > $h ? 'Horizontal' : 'Vertical')];

    // Marcas de origen (se lee el texto del archivo; no se valida ninguna firma).
    $camara = '';
    if ($g['mime'] === 'image/jpeg' && function_exists('exif_read_data')) {
        $x = @exif_read_data($ruta);
        if ($x) $camara = trim((string) ($x['Make'] ?? '') . ' ' . (string) ($x['Model'] ?? ''));
    }
    $herramienta = str_contains($datos, 'ChatGPT') || str_contains($datos, 'OpenAI') ? 'ChatGPT / OpenAI' : (str_contains($datos, 'Google') ? 'Google' : '');
    if (str_contains($datos, 'trainedAlgorithmicMedia')) { $r['origen'] = 'Declara IA'; $r['origen_detalle'] = 'El archivo declara que fue generado con IA' . ($herramienta ? " ($herramienta)" : ''); }
    elseif ($camara !== '') { $r['origen'] = 'Datos de cámara'; $r['origen_detalle'] = 'Cámara: ' . $camara; }
    elseif (str_contains($datos, 'c2pa')) { $r['origen'] = 'Credencial C2PA'; $r['origen_detalle'] = 'Tiene credenciales de contenido (C2PA)'; }
    else { $r['origen'] = 'Sin datos'; $r['origen_detalle'] = 'Sin datos de origen (esto no prueba que sea real)'; }

    // Brillo, contraste y nitidez sobre una copia en grises de 384 px de ancho.
    $gris = tempnam(sys_get_temp_dir(), 'img');
    try {
        an_ffmpeg(['-i', $ruta, '-frames:v', '1', '-vf', 'scale=384:-2,format=gray', '-f', 'rawvideo', $gris]);
        $p = array_values(unpack('C*', (string) file_get_contents($gris)));
    } finally { @unlink($gris); }
    $n = count($p); $an = 384; $al = intdiv($n, $an);
    $media = array_sum($p) / $n; $var = 0.0;
    foreach ($p as $v) $var += ($v - $media) ** 2;
    $s = 0.0; $s2 = 0.0; $c = 0;
    for ($y = 1; $y < $al - 1; $y++) {
        for ($x = 1; $x < $an - 1; $x++) {
            $i = $y * $an + $x;
            $l = 4 * $p[$i] - $p[$i - 1] - $p[$i + 1] - $p[$i - $an] - $p[$i + $an];
            $s += $l; $s2 += $l * $l; $c++;
        }
    }
    $r['brillo'] = (int) round($media / 255 * 100);
    $r['contraste'] = (int) round(sqrt($var / $n) / 128 * 100);
    $r['nitidez'] = $c ? (int) round($s2 / $c - ($s / $c) ** 2) : 0;
    return $r;
}

/** Bytes del archivo que ve el participante (carpeta del servidor o, para audios nuevos, la copia de Neon). */
function an_bytes(PDO $pdo, array $item): string {
    // igual que media.php: si hay copia en Neon, esa manda
    $st = $pdo->prepare('SELECT datos FROM item_audio_datos WHERE item_id = ?'); $st->execute([$item['id']]);
    $d = $st->fetchColumn();
    if ($d !== false) return is_resource($d) ? (string) stream_get_contents($d) : (string) $d;
    $f = __DIR__ . '/../items/' . $item['archivo'];
    if (is_file($f)) return (string) file_get_contents($f);
    throw new RuntimeException('No se encontró el archivo.');
}

/* Los resultados se guardan en Neon (tabla analisis_cache, se crea sola): Render borra sus archivos temporales
   en cada reinicio y volver a analizar todo es muy lento en el plan gratuito. La clave cambia si cambia el archivo. */
function an_cache(PDO $pdo, string $sql, array $v): PDOStatement {
    try {
        $st = $pdo->prepare($sql); $st->execute($v);
    } catch (PDOException $ex) {
        if ($ex->getCode() !== '42P01') throw $ex;
        $pdo->exec('CREATE TABLE IF NOT EXISTS analisis_cache (clave VARCHAR(90) PRIMARY KEY, datos TEXT NOT NULL, creado_en TIMESTAMPTZ NOT NULL DEFAULT now())');
        $st = $pdo->prepare($sql); $st->execute($v);
    }
    return $st;
}

function an_cache_leer(PDO $pdo, string $clave): ?string {
    static $todos = null;   // los análisis son pequeños: se traen juntos en una sola consulta
    if (str_starts_with($clave, 'a')) {
        $todos ??= an_cache($pdo, "SELECT clave, datos FROM analisis_cache WHERE clave LIKE 'a%'", [])->fetchAll(PDO::FETCH_KEY_PAIR);
        return $todos[$clave] ?? null;
    }
    $d = an_cache($pdo, 'SELECT datos FROM analisis_cache WHERE clave = ?', [$clave])->fetchColumn();
    return $d === false ? null : (string) $d;
}

function an_cache_guardar(PDO $pdo, string $clave, string $datos): void {
    an_cache($pdo, 'INSERT INTO analisis_cache (clave, datos) VALUES (?, ?) ON CONFLICT (clave) DO NOTHING', [$clave, $datos]);
}

/** Huella SHA-256 del archivo publicado, sin descargarlo de la base. */
function an_huella(PDO $pdo, array $item): string {
    static $neon = null;
    $neon ??= $pdo->query('SELECT item_id, sha256 FROM item_audio_datos')->fetchAll(PDO::FETCH_KEY_PAIR);
    if (!empty($neon[$item['id']])) return $neon[$item['id']];
    $f = __DIR__ . '/../items/' . $item['archivo'];
    return !array_key_exists($item['id'], $neon) && is_file($f) ? (string) hash_file('sha256', $f) : hash('sha256', an_bytes($pdo, $item));
}

/** Análisis de un ítem. Si $calcular es false y no está guardado devuelve null. */
function an_item(PDO $pdo, array $item, bool $calcular): ?array {
    return an_analizar($pdo, an_huella($pdo, $item), fn() => an_bytes($pdo, $item), $item['tipo'], $calcular);
}

/** $sha: huella SHA-256 del contenido; $leer: entrega los bytes (solo se llama si hay que analizar). */
function an_analizar(PDO $pdo, string $sha, callable $leer, string $tipo, bool $calcular): ?array {
    $huella = substr($sha, 0, 8);   // cambia con el archivo: evita que el navegador repita uno viejo
    $clave = 'a' . AN_VERSION . '_' . $tipo . '_' . $sha;
    $r = json_decode((string) an_cache_leer($pdo, $clave), true);
    if (is_array($r)) return $r + ['huella' => $huella];
    if (!$calcular) return null;
    $tmp = tempnam(sys_get_temp_dir(), 'ite');
    try {
        file_put_contents($tmp, $leer());
        $r = $tipo === 'audio' ? an_audio($tmp) : an_imagen($tmp);
        an_cache_guardar($pdo, $clave, (string) json_encode($r));
    } catch (Throwable $ex) {
        $r = ['error' => $ex->getMessage()];   // los errores no se guardan: se reintenta la próxima vez
    } finally { @unlink($tmp); }
    return $r + ['huella' => $huella];
}

/** Imagen PNG del espectrograma de un audio. */
function an_espectrograma(PDO $pdo, array $item): string {
    $clave = 'e_' . an_huella($pdo, $item);
    $guardado = an_cache_leer($pdo, $clave);
    if ($guardado !== null) return (string) base64_decode($guardado);
    $ent = tempnam(sys_get_temp_dir(), 'esp'); $sal = $ent . '.png';
    try {
        file_put_contents($ent, an_bytes($pdo, $item));
        an_ffmpeg(['-i', $ent, '-t', '120', '-lavfi', 'aformat=channel_layouts=mono,showspectrumpic=s=420x180:legend=1', '-frames:v', '1', $sal]);
        $png = (string) file_get_contents($sal);
        an_cache_guardar($pdo, $clave, base64_encode($png));
        return $png;
    } finally { @unlink($ent); @unlink($sal); }
}

/* ------------------------------------------------------------------ semáforo de pistas ------------------------------------------------------------------ */

/** clave => [nombre, 'n'úmero o 'c'ategoría, unidad, decimales, ¿la persona lo puede notar?, qué hacer] */
const AN_RASGOS = [
    'imagen' => [
        'forma'     => ['Forma de la imagen', 'c', '', 0, true, 'Recortar para que los dos grupos tengan la misma proporción.'],
        'lado'      => ['Tamaño (lado mayor)', 'n', 'px', 0, true, 'Redimensionar todas al mismo tamaño.'],
        'formato'   => ['Formato del archivo', 'c', '', 0, false, 'Guardar todas en el mismo formato (por ejemplo, JPEG con la misma calidad).'],
        'peso_kb'   => ['Peso del archivo', 'n', 'KB', 0, false, 'Volver a guardar todas con la misma compresión.'],
        'nitidez'   => ['Nitidez', 'n', '', 0, true, 'Elegir imágenes con enfoque parecido o usar la misma compresión.'],
        'brillo'    => ['Brillo', 'n', '%', 0, true, 'Buscar escenas con iluminación parecida en ambos grupos.'],
        'contraste' => ['Contraste', 'n', '%', 0, true, 'Buscar imágenes con contraste parecido en ambos grupos.'],
        'origen'    => ['Marcas de origen en el archivo', 'c', '', 0, false, 'Volver a guardar las imágenes sin metadatos (conservando aparte los originales como evidencia).'],
    ],
    'audio' => [
        'duracion'  => ['Duración', 'n', 's', 1, true, 'Recortar para que ambos grupos duren parecido.'],
        'volumen'   => ['Volumen', 'n', 'LUFS', 1, true, 'Igualar el volumen de todos (opción «Igualar el volumen» del editor).'],
        'fondo'     => ['Silencio de fondo (dB bajo la voz)', 'n', 'dB', 0, true, 'Igualar el ruido ambiente: agregar ruido a los muy limpios o elegir grabaciones parecidas.'],
        'pausas_10s' => ['Pausas por cada 10 s', 'n', '', 1, true, 'Escribir textos con pausas y frases parecidas a las de los audios reales.'],
        'hasta_khz' => ['Frecuencias hasta (99 % de la energía)', 'n', 'kHz', 1, true, 'Usar en ambos grupos el mismo corte de agudos.'],
        'codec'     => ['Códec', 'c', '', 0, false, 'Convertir todos al mismo formato (MP3 44,1 kHz mono).'],
        'muestreo'  => ['Frecuencia de muestreo (Hz)', 'c', '', 0, false, 'Convertir todos a 44 100 Hz.'],
        'canales'   => ['Canales', 'c', '', 0, false, 'Convertir todos a mono.'],
        'kbps'      => ['Bitrate', 'n', 'kbps', 0, false, 'Exportar todos con el mismo bitrate.'],
    ],
];

function an_num(float $x, int $dec): string { return number_format($x, $dec, ',', '.'); }

function an_reparto(array $v): string {
    $c = array_count_values($v); arsort($c);
    return implode(', ', array_map(fn($k, $n) => round($n / count($v) * 100) . ' % ' . $k, array_keys($c), $c));
}

/** Qué tan bien separa un solo rasgo a los dos grupos: 0,5 = nada, 1 = los delata por completo (promedio de aciertos por grupo). */
function an_separa(array $ia, array $real, bool $numero): float {
    $mejor = 0.5;
    if ($numero) {
        $u = array_values(array_unique(array_merge($ia, $real))); sort($u);
        for ($i = 0; $i < count($u) - 1; $i++) {
            $t = ($u[$i] + $u[$i + 1]) / 2;
            $a = (count(array_filter($ia, fn($x) => $x > $t)) / count($ia) + count(array_filter($real, fn($x) => $x <= $t)) / count($real)) / 2;
            $mejor = max($mejor, $a, 1 - $a);
        }
        return $mejor;
    }
    $ci = array_count_values($ia); $cr = array_count_values($real); $s = 0.0;
    foreach (array_keys($ci + $cr) as $k) $s += max(($ci[$k] ?? 0) / count($ia), ($cr[$k] ?? 0) / count($real));
    return max($mejor, $s / 2);
}

/** $filas: [['etiqueta' => 'ia'|'real', 'an' => [...]]]. Devuelve los rasgos ordenados de más a menos delatores. */
function an_semaforo(array $filas, string $tipo): array {
    $res = [];
    foreach (AN_RASGOS[$tipo] as $k => [$nombre, $clase, $unidad, $dec, $visible, $hacer]) {
        $g = ['ia' => [], 'real' => []];
        foreach ($filas as $f) if (isset($f['an'][$k])) $g[$f['etiqueta']][] = $clase === 'n' ? (float) $f['an'][$k] : (string) $f['an'][$k];
        if (count($g['ia']) < 3 || count($g['real']) < 3) continue;
        $sep = an_separa($g['ia'], $g['real'], $clase === 'n');
        $texto = [];
        foreach (['ia', 'real'] as $e_) {
            $texto[$e_] = $clase === 'n' ? an_num(an_percentil($g[$e_], 0.5), $dec) . ($unidad ? " $unidad" : '') : an_reparto($g[$e_]);
        }
        $res[] = ['clave' => $k, 'nombre' => $nombre, 'ia' => $texto['ia'], 'real' => $texto['real'], 'separa' => $sep, 'visible' => $visible, 'hacer' => $hacer,
                  'nivel' => $sep >= 0.85 ? 'rojo' : ($sep >= 0.75 ? 'amarillo' : 'verde')];
    }
    usort($res, fn($a, $b) => $b['separa'] <=> $a['separa']);
    return $res;
}

/* ------------------------------------------------------------------ qué arreglar en cada ítem ------------------------------------------------------------------ */

/**
 * Avisos por ítem. $filas: [['codigo' => , 'etiqueta' => 'ia'|'real', 'archivo' => , 'an' => [...]]].
 * Devuelve [codigo => ['etiqueta' => , 'lista' => [['rasgo', 'solo', 'nivel' => urgente|revisar|detalle, 'texto', 'arreglo']]]].
 * 'solo' = el ítem queda fuera de todo lo que tiene el otro grupo, así que ese rasgo basta para saber a qué grupo pertenece.
 */
function an_problemas(array $filas, string $tipo): array {
    $g = ['ia' => [], 'real' => []];
    foreach ($filas as $f) $g[$f['etiqueta']][] = $f['an'];
    $todos = array_merge($g['ia'], $g['real']);
    // Valores del otro grupo (solo si tiene al menos 3, para que la comparación signifique algo).
    $otro = function (string $etiqueta, string $k) use ($g): array {
        $v = array_values(array_filter(array_column($g[$etiqueta === 'ia' ? 'real' : 'ia'], $k), fn($x) => $x !== null));
        return count($v) >= 3 ? $v : [];
    };
    $med = fn(array $v): float => $v ? an_percentil($v, 0.5) : 0.0;
    $vol = array_values(array_filter(array_column($todos, 'volumen'), fn($x) => $x !== null));
    $vol_med = $med($vol);
    $grupo = ['ia' => 'los de IA', 'real' => 'los reales'];
    $grupo_f = ['ia' => 'las de IA', 'real' => 'las reales'];

    $res = [];
    foreach ($filas as $f) {
        $a = $f['an']; $e_ = $f['etiqueta']; $o = $e_ === 'ia' ? 'real' : 'ia'; $l = [];
        $avisa = function (string $rasgo, bool $solo, string $nivel, string $texto, string $arreglo, ?float $ajuste = null) use (&$l): void {
            // 'ajuste': lo puede corregir el botón «Ajustar» (en la duración, es el máximo de segundos).
            $l[] = compact('rasgo', 'solo', 'nivel', 'texto', 'arreglo', 'ajuste');
        };
        if (!empty($a['error'])) {
            $avisa('error', false, 'urgente', 'El archivo no se pudo leer: ' . $a['error'], 'Reemplazarlo por otro archivo.');
        } elseif ($tipo === 'audio') {
            $v = $otro($e_, 'duracion');
            if ($v && $a['duracion'] > max($v) * 1.15 && $a['duracion'] > max($v) + 2) {
                $avisa('duracion', true, 'urgente', 'Dura ' . an_num($a['duracion'], 0) . ' s, más que cualquiera de ' . $grupo[$o] . ' (máximo ' . an_num(max($v), 0) . ' s).',
                       '«Ajustar» lo recorta en una pausa.', floor(max($v)));
            } elseif ($v && $a['duracion'] < min($v) * 0.75) {
                $avisa('duracion', true, 'urgente', 'Dura ' . an_num($a['duracion'], 0) . ' s, menos que cualquiera de ' . $grupo[$o] . '.', 'Usar un fragmento más largo.');
            }
            if ($a['volumen'] !== null && count($vol) >= 3 && abs($a['volumen'] - $vol_med) >= 6) {
                $bajo = $a['volumen'] < $vol_med;
                $avisa('volumen', false, abs($a['volumen'] - $vol_med) >= 10 ? 'urgente' : 'revisar',
                       'Se oye ' . (abs($a['volumen'] - $vol_med) >= 10 ? 'mucho ' : '') . ($bajo ? 'más bajo' : 'más fuerte') . ' que los demás.', '«Ajustar» iguala el volumen.', 1.0);
            }
            $v = $otro($e_, 'hasta_khz');
            if ($v && $a['hasta_khz'] !== null && $a['hasta_khz'] < min($v) * 0.8) {
                $avisa('hasta_khz', true, 'revisar', 'Suena apagado (casi sin sonidos agudos), y ninguno de ' . $grupo[$o] . ' suena así.', 'Reemplazarlo por una grabación más clara («Ajustar» no puede recuperar lo perdido).');
            }
            $v = $otro($e_, 'fondo');
            if ($v && $a['fondo'] > max($v) * 1.2) {
                $avisa('fondo', true, 'revisar', 'El silencio de fondo es total, más limpio que en cualquiera de ' . $grupo[$o] . '.', 'Reemplazarlo por una grabación con algo de ruido ambiente natural.');
            }
            if (($a['canales'] ?? 'Mono') !== 'Mono' || ($a['muestreo'] ?? 44100) !== 44100) {
                $avisa('canales', false, 'revisar', 'No es mono a 44,1 kHz (' . $a['canales'] . ', ' . an_num($a['muestreo'], 0) . ' Hz), a diferencia de los audios nuevos.', '«Ajustar» lo convierte y conserva el original.', 1.0);
            }
            $v = $otro($e_, 'codec');
            if ($v && !in_array($a['codec'], $v, true)) {
                $avisa('codec', true, 'detalle', 'Está en formato ' . $a['codec'] . ', que no usa ninguno de ' . $grupo[$o] . '.', '«Ajustar» lo convierte a MP3.', 1.0);
            }
        } else {
            $formas = $otro($e_, 'forma');
            if ($formas && !in_array($a['forma'], $formas, true)) {
                $avisa('forma', true, 'urgente', 'Es ' . mb_strtolower_seguro($a['forma']) . ', y ninguna de ' . $grupo_f[$o] . ' lo es.', 'Subirla de nuevo con el recorte cuadrado.');
            }
            $v = $otro($e_, 'brillo');
            if ($v && $a['brillo'] < min($v) * 0.6) {
                $avisa('brillo', true, 'revisar', 'Es mucho más oscura que cualquiera de ' . $grupo_f[$o] . '.', 'Elegir una foto con mejor luz.');
            }
            $v = $otro($e_, 'nitidez');
            if ($v && $a['nitidez'] < min($v) * 0.5) {
                $avisa('nitidez', true, 'revisar', 'Está mucho más borrosa que cualquiera de ' . $grupo_f[$o] . '.', 'Elegir una foto más nítida.');
            }
            if ($e_ === 'real' && ($a['origen'] ?? '') === 'Declara IA') {
                $avisa('origen', false, 'revisar', 'Está como real, pero el archivo declara que se generó con IA.', 'Comprobar de dónde salió y guardar la foto original como evidencia.');
            }
            if ($a['peso_kb'] > 1500 || $a['lado'] > 2000) {
                $avisa('peso_kb', false, 'detalle', 'Es muy grande (' . $a['ancho'] . ' × ' . $a['alto'] . ', ' . an_num($a['peso_kb'], 0) . ' KB) y puede cargar lento en el celular.', 'Comprimirla y reducirla a 1024 px.');
            }
        }
        if ($l) $res[$f['codigo']] = ['etiqueta' => $e_, 'lista' => $l];
    }
    $orden = fn(array $x): int => min(array_map(fn($p) => ['urgente' => 0, 'revisar' => 1, 'detalle' => 2][$p['nivel']], $x['lista']));
    uksort($res, fn($i, $j) => [$orden($res[$i]), $i] <=> [$orden($res[$j]), $j]);
    return $res;
}

/** El promedio por grupo puede ocultar que unos pocos ítems se delatan solos: en ese caso se sube el nivel del rasgo. */
function an_marcar_solo(array $semaforo, array $problemas): array {
    foreach ($semaforo as &$s) {
        $s['solo'] = [];
        foreach ($problemas as $codigo => $p) {
            foreach ($p['lista'] as $x) if ($x['solo'] && $x['rasgo'] === $s['clave']) $s['solo'][] = $codigo;
        }
        sort($s['solo']);
        if (!$s['solo'] || !$s['visible']) continue;
        if (count($s['solo']) >= 3) $s['nivel'] = 'rojo';
        elseif ($s['nivel'] === 'verde') $s['nivel'] = 'amarillo';
    }
    unset($s);
    $peso = ['rojo' => 0, 'amarillo' => 1, 'verde' => 2];
    usort($semaforo, fn($a, $b) => [$peso[$a['nivel']], $b['separa']] <=> [$peso[$b['nivel']], $a['separa']]);
    return $semaforo;
}
