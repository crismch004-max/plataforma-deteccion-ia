<?php
// Auditoría del banco de ítems (solo consola):  php herramientas/auditar_banco.php [--guardar]
// Para cada archivo de public/items/ calcula su huella SHA-256, busca credenciales de contenido C2PA (marca de
// origen que incluyen ChatGPT, Gemini y otras herramientas) y compara con la etiqueta (real / IA) del banco.
// Es una AYUDA para el equipo: lee el texto del archivo, no valida firmas. La etiqueta correcta la confirma una persona.
// Con --guardar escribe sha256 y c2pa_detectado en la tabla items (requiere sql/migracion_p1.sql).
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__ . '/../public/inc/db.php';
require __DIR__ . '/../public/inc/banco.php';

$guardar = in_array('--guardar', $argv, true);
[$archivos, $avisos] = archivos_del_banco();
foreach ($avisos as $a) { echo "Aviso: $a\n"; }

// Si la base está disponible, la etiqueta y la verificación salen de ahí (puede haberse corregido a mano).
$bd = [];
$pdo = null;
try {
    $pdo = db();
    foreach ($pdo->query('SELECT codigo, etiqueta, verificado FROM items')->fetchAll() as $f) { $bd[$f['codigo']] = $f; }
} catch (Throwable $ex) {
    echo "Sin conexión a la base: se usa la etiqueta deducida del número del archivo.\n";
    if ($guardar) { exit("No se puede usar --guardar sin base de datos.\n"); }
}

$hashes = [];
$revisar = 0;
printf("%-9s %-6s %-10s %-4s %-24s %s\n", 'Código', 'Etiq.', 'Verificado', 'C2PA', 'Marca de origen', 'Observaciones');
foreach ($archivos as $codigo => $a) {
    $ruta = __DIR__ . '/../public/items/' . $a['archivo'];
    $datos = file_get_contents($ruta);
    $sha = hash('sha256', $datos);
    $c2pa = stripos($datos, 'c2pa') !== false;
    $ia_declarada = strpos($datos, 'trainedAlgorithmicMedia') !== false;
    $pistas = [];
    foreach (['ChatGPT' => 'ChatGPT', 'OpenAI' => 'OpenAI', 'Google' => 'Google', 'Gemini' => 'Gemini', 'Firefly' => 'Firefly', 'Midjourney' => 'Midjourney'] as $buscar => $nombre) {
        if (strpos($datos, $buscar) !== false) { $pistas[] = $nombre; }
    }
    $etiqueta = $bd[$codigo]['etiqueta'] ?? $a['etiqueta'];
    $verificado = !empty($bd[$codigo]['verificado']);
    $obs = [];
    if ($etiqueta === 'real' && ($ia_declarada || $c2pa)) { $obs[] = 'REVISAR: etiquetado real pero declara origen ' . ($ia_declarada ? 'generado por IA' : 'C2PA'); $revisar++; }
    if ($etiqueta === 'ia' && !$c2pa) { $obs[] = 'sin metadatos de origen: no se puede comprobar desde el archivo'; }
    if (isset($hashes[$sha])) { $obs[] = 'archivo idéntico a ' . $hashes[$sha]; }
    $hashes[$sha] = $codigo;
    $mime = function_exists('finfo_open') ? (string) finfo_file(finfo_open(FILEINFO_MIME_TYPE), $ruta) : '';
    $ext = strtolower(pathinfo($ruta, PATHINFO_EXTENSION));
    $esperado = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'mp3' => 'audio/mpeg', 'wav' => 'audio/', 'ogg' => 'audio/ogg', 'm4a' => 'audio/mp4'][$ext] ?? '';
    if ($mime !== '' && $esperado !== '' && strpos($mime, rtrim($esperado, '/')) !== 0) { $obs[] = "la extensión .$ext no coincide con el contenido ($mime)"; }
    printf("%-9s %-6s %-10s %-4s %-24s %s\n", $codigo, $etiqueta, $verificado ? 'sí' : 'no', $c2pa ? 'sí' : 'no',
           $ia_declarada ? 'IA' . ($pistas ? ' (' . implode('/', $pistas) . ')' : '') : ($pistas ? implode('/', $pistas) : '-'), implode('; ', $obs));
    if ($guardar && isset($bd[$codigo])) {
        $pdo->prepare('UPDATE items SET sha256 = ?, c2pa_detectado = ? WHERE codigo = ?')->execute([$sha, $c2pa ? 't' : 'f', $codigo]);
    }
}
echo "\n" . ($revisar ? "$revisar ítem(s) para revisar con el equipo antes de usarlos como \"reales\".\n" : "Ningún ítem real declara origen de IA en sus metadatos.\n");
echo "Que no haya marca no prueba que sea real: muchas herramientas y casi cualquier captura o recompresión la eliminan.\n";
if ($guardar) { echo "Huella y C2PA guardados en la base.\n"; }
