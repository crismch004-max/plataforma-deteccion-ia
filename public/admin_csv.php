<?php
// Exportación a .csv (solo administrador). t=respuestas | items ; sep=pc usa punto y coma (Excel en español).
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/admin.php';
require __DIR__ . '/inc/analitica.php';

if (!admin_ok()) { http_response_code(403); exit('Acceso restringido.'); }

$tipo = $_GET['t'] ?? 'respuestas';
$sep = ($_GET['sep'] ?? '') === 'pc' ? ';' : ',';

// Evita que Excel interprete como fórmula un texto que empieza con = + - @
function celda($v) {
    if (is_string($v) && $v !== '' && strpbrk($v[0], '=+-@') !== false && !is_numeric($v)) { return "'" . $v; }
    return $v;
}

try {
    $pdo = db();
    if ($tipo === 'items') {
        $nombre = 'items';
        $cols = ['codigo', 'tipo', 'categoria', 'subtipo', 'etiqueta', 'herramienta', 'detalle', 'verificado', 'c2pa_detectado', 'archivo'];
        try {
            $filas = $pdo->query('SELECT codigo, tipo, categoria, subtipo, etiqueta, herramienta, detalle, verificado::int AS verificado, c2pa_detectado::int AS c2pa_detectado, archivo FROM items ORDER BY tipo, codigo')->fetchAll();
        } catch (PDOException $ex) {   // base sin las columnas de procedencia: se exporta lo básico
            $cols = ['codigo', 'tipo', 'categoria', 'etiqueta', 'herramienta', 'archivo'];
            $filas = $pdo->query('SELECT codigo, tipo, categoria, etiqueta, herramienta, archivo FROM items ORDER BY tipo, codigo')->fetchAll();
        }
    } else {
        $nombre = 'respuestas';
        $cols = COLUMNAS_DATASET;          // sin los participantes de prueba
        $filas = dataset($pdo);
    }
} catch (Throwable $ex) {
    error_log($ex->getMessage());
    http_response_code(500); exit('No se pudo generar el archivo.');
}

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $nombre . '_' . date('Ymd_His') . '.csv"');
header('Cache-Control: no-store');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");                       // BOM para que Excel respete los acentos
fputcsv($out, $cols, $sep);
foreach ($filas as $f) {
    $linea = [];
    foreach ($cols as $c) { $linea[] = celda($f[$c] ?? ''); }
    fputcsv($out, $linea, $sep);
}
fclose($out);
