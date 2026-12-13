<?php
// Entrega de los archivos del banco por token (media.php?t=<token>[&m=1]).
// Así el navegador nunca recibe el nombre del archivo (que deduce la etiqueta real/IA).
// Solo responde a participantes con sesión iniciada o al administrador.
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/auth.php';
require __DIR__ . '/inc/admin.php';
require __DIR__ . '/inc/audios_ia.php';

function media_error(int $codigo): void {
    http_response_code($codigo);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    exit;
}

// Sesión de solo lectura: se cierra enseguida para no bloquear otras peticiones del mismo usuario (p. ej. el audio).
$autorizado = false;
if (!empty($_COOKIE['admin_sid'])) {
    $autorizado = admin_ok();
    if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
    session_name('PHPSESSID');   // admin_sesion() cambió el nombre de la sesión; se restablece para la de participantes
}
if (!$autorizado) { iniciar_sesion(); $autorizado = usuario_actual() !== null; }
if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
if (!$autorizado) { media_error(403); }

$token = (string) ($_GET['t'] ?? '');
if (!preg_match('/^[a-f0-9]{32}$/', $token)) { media_error(404); }

try {
    $st = db()->prepare('SELECT id, tipo, archivo FROM items WHERE token = ?');
    $st->execute([$token]);
    $item = $st->fetch();
} catch (Throwable $ex) {
    error_log('media.php: ' . $ex->getMessage());
    media_error(500);
}
if (!$item) { media_error(404); }

// Audios con copia en Neon (subidos o generados desde el panel): esa copia manda, porque en la carpeta
// puede quedar, hasta el próximo despliegue, un archivo eliminado que tenía el mismo número.
if ($item['tipo'] === 'audio' && empty($_GET['m'])) {
    try {
        $bd = db()->prepare('SELECT mime, datos FROM item_audio_datos WHERE item_id = ?');
        $bd->execute([$item['id']]);
        $copia = $bd->fetch();
    } catch (Throwable $ex) { error_log('media.php (copia en Neon): ' . $ex->getMessage()); $copia = false; }
    if ($copia) { aia_enviar_bytes(aia_leer_lob($copia['datos']), $copia['mime']); }
}

$base = realpath(__DIR__ . '/items');
$ruta = $base ? realpath($base . '/' . $item['archivo']) : false;
if (!empty($_GET['m'])) {   // miniatura, si existe; si no, el archivo original
    $mini = realpath($base . '/thumbs/' . pathinfo($item['archivo'], PATHINFO_FILENAME) . '.jpg');
    if ($mini !== false) { $ruta = $mini; }
}
if ($ruta === false || strpos($ruta, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($ruta)) {
    media_error(404);
}

// El tipo se deduce del contenido, no de la extensión (hay archivos Opus/MP4 con extensión .mp3 o .png con JPEG).
$mime = function_exists('finfo_open') ? (string) finfo_file(finfo_open(FILEINFO_MIME_TYPE), $ruta) : '';
if ($mime === 'video/mp4') { $mime = 'audio/mp4'; }
if ($mime === 'application/ogg') { $mime = 'audio/ogg'; }
$validos = $item['tipo'] === 'audio' ? '#^audio/#' : '#^image/#';
if (!preg_match($validos, $mime)) {
    $ext = strtolower(pathinfo($ruta, PATHINFO_EXTENSION));
    $mime = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
             'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'm4a' => 'audio/mp4'][$ext] ?? 'application/octet-stream';
}

$tam = filesize($ruta);
$ini = 0; $fin = $tam - 1; $parcial = false;
if (isset($_SERVER['HTTP_RANGE'])) {   // Safari y los reproductores de audio piden el archivo por tramos
    if (!preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m) || ($m[1] === '' && $m[2] === '')) {
        header('Content-Range: bytes */' . $tam); media_error(416);
    }
    if ($m[1] === '') { $ini = max(0, $tam - (int) $m[2]); }
    else { $ini = (int) $m[1]; if ($m[2] !== '') { $fin = min($fin, (int) $m[2]); } }
    if ($ini > $fin || $ini >= $tam) { header('Content-Range: bytes */' . $tam); media_error(416); }
    $parcial = true;
}

while (ob_get_level() > 0) { ob_end_clean(); }
http_response_code($parcial ? 206 : 200);
header('Content-Type: ' . $mime);
header('Accept-Ranges: bytes');
header('Content-Length: ' . ($fin - $ini + 1));
if ($parcial) { header('Content-Range: bytes ' . $ini . '-' . $fin . '/' . $tam); }
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: inline');

$f = fopen($ruta, 'rb');
fseek($f, $ini);
$resta = $fin - $ini + 1;
while ($resta > 0 && !feof($f)) {
    $trozo = fread($f, min(65536, $resta));
    if ($trozo === false || $trozo === '') { break; }
    echo $trozo; $resta -= strlen($trozo);
}
fclose($f);
