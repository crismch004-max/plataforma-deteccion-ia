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
    if ($item['tipo'] === 'audio') {   // igual que media.php: la copia de Neon manda
        $st = $pdo->prepare('SELECT datos FROM item_audio_datos WHERE item_id = ?'); $st->execute([$item['id']]);
        $d = $st->fetchColumn();
        if ($d !== false) return is_resource($d) ? (string) stream_get_contents($d) : (string) $d;
    }
    $f = __DIR__ . '/../items/' . $item['archivo'];
    if (is_file($f)) return (string) file_get_contents($f);
    throw new RuntimeException('No se encontró el archivo.');
}

/** Análisis de un ítem, con caché. Si $calcular es false y no está en caché devuelve null. */
function an_item(PDO $pdo, array $item, bool $calcular): ?array {
    $bytes = an_bytes($pdo, $item);
    $cache = sys_get_temp_dir() . '/analisis_' . AN_VERSION . '_' . sha1($item['tipo'] . $bytes) . '.json';
    if (is_file($cache)) { $r = json_decode((string) file_get_contents($cache), true); if (is_array($r)) return $r; }
    if (!$calcular) return null;
    $tmp = tempnam(sys_get_temp_dir(), 'ite');
    try {
        file_put_contents($tmp, $bytes);
        $r = $item['tipo'] === 'audio' ? an_audio($tmp) : an_imagen($tmp);
    } catch (Throwable $ex) {
        $r = ['error' => $ex->getMessage()];
    } finally { @unlink($tmp); }
    @file_put_contents($cache, json_encode($r));
    return $r;
}

/** Imagen PNG del espectrograma de un audio. */
function an_espectrograma(string $bytes): string {
    $cache = sys_get_temp_dir() . '/espectro_' . sha1($bytes) . '.png';
    if (is_file($cache)) return (string) file_get_contents($cache);
    $ent = tempnam(sys_get_temp_dir(), 'esp'); $sal = $ent . '.png';
    try {
        file_put_contents($ent, $bytes);
        an_ffmpeg(['-i', $ent, '-t', '120', '-lavfi', 'aformat=channel_layouts=mono,showspectrumpic=s=420x180:legend=1', '-frames:v', '1', $sal]);
        $png = (string) file_get_contents($sal);
        @file_put_contents($cache, $png);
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
        $res[] = ['nombre' => $nombre, 'ia' => $texto['ia'], 'real' => $texto['real'], 'separa' => $sep, 'visible' => $visible, 'hacer' => $hacer,
                  'nivel' => $sep >= 0.85 ? 'rojo' : ($sep >= 0.75 ? 'amarillo' : 'verde')];
    }
    usort($res, fn($a, $b) => $b['separa'] <=> $a['separa']);
    return $res;
}
