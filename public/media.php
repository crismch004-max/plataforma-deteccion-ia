<?php
// Entrega de los archivos del banco por token (media.php?t=<token>[&m=1]).
// Así el navegador nunca recibe el nombre del archivo (que deduce la etiqueta real/IA).
// Solo responde a participantes con sesión iniciada o al administrador.
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/auth.php';
require __DIR__ . '/inc/admin.php';
require __DIR__ . '/inc/audios_ia.php';
require __DIR__ . '/inc/metadatos.php';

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
    if (!$autorizado) {
        // PHP conserva el identificador de la sesión anterior: sin esto buscaría al participante con el de administrador,
        // no lo encontraría (imágenes y audios rechazados) y además le reemplazaría la cookie, cerrando su sesión.
        $propia = (string) ($_COOKIE['PHPSESSID'] ?? '');
        if (!preg_match('/^[A-Za-z0-9,-]{22,128}$/', $propia)) { media_error(403); }
        session_id($propia);
    }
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

// Audios e imágenes con copia en Neon (subidos o generados desde el panel): esa copia manda, porque en la carpeta
// puede quedar, hasta el próximo despliegue, un archivo eliminado (o su miniatura) con el mismo número.
if ($item['id']) {
    try {
        $bd = db()->prepare('SELECT mime, datos FROM item_audio_datos WHERE item_id = ?');
        $bd->execute([$item['id']]);
        $copia = $bd->fetch();
    } catch (Throwable $ex) { error_log('media.php (copia en Neon): ' . $ex->getMessage()); $copia = false; }
    if ($copia) { aia_enviar_bytes(quitar_metadatos(aia_leer_lob($copia['datos'])), $copia['mime']); }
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

aia_enviar_bytes(quitar_metadatos((string) file_get_contents($ruta)), $mime);   // atiende también los tramos (Range) que pide Safari
