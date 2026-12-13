<?php
function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $url = getenv('DATABASE_URL');
    if (!$url && is_file(__DIR__ . '/config.local.php')) {
        $url = ((array) require __DIR__ . '/config.local.php')['url'] ?? '';
    }
    if ($url) {
        $p = parse_url($url);
        if (!$p || empty($p['host']) || empty($p['path'])) {
            throw new RuntimeException('La cadena de conexión (DATABASE_URL) no es válida.');
        }
        parse_str($p['query'] ?? '', $opciones);
        $ssl = in_array($opciones['sslmode'] ?? '', ['disable', 'prefer', 'require', 'verify-ca', 'verify-full'], true) ? $opciones['sslmode'] : 'require';
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=%s',
            $p['host'], $p['port'] ?? 5432, ltrim($p['path'], '/'), $ssl);
        $user = urldecode($p['user'] ?? '');
        $pass = urldecode($p['pass'] ?? '');
    } else {
        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s',
            getenv('DB_HOST') ?: 'localhost', getenv('DB_PORT') ?: '5432', getenv('DB_NAME') ?: 'postgres');
        $user = getenv('DB_USER') ?: 'postgres';
        $pass = getenv('DB_PASS') ?: '';
    }
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    return $pdo;
}

function mensaje_error_bd(Throwable $ex, string $generico): string {
    if (getenv('DEBUG_ERRORES') === '1') return get_class($ex) . ': ' . $ex->getMessage();
    $local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    if (!$local) return $generico;
    $m = $ex->getMessage();
    if ($ex instanceof Error || stripos($m, 'could not find driver') !== false) {
        return 'PHP no tiene habilitada la extensión pdo_pgsql. Actívala en php.ini (extension=pdo_pgsql y extension=pgsql) y reinicia Apache.';
    }
    if ($ex instanceof RuntimeException && stripos($m, 'DATABASE_URL') !== false) {
        return $m . ' Defínela como variable de entorno o en inc/config.local.php (clave "url").';
    }
    $codigo = (string) $ex->getCode();
    if ($codigo === '42P01' || stripos($m, 'does not exist') !== false && stripos($m, 'relation') !== false) {
        return 'La base de datos no tiene las tablas necesarias. Ejecuta sql/schema.sql (SQL Editor de Neon, o pgAdmin/psql si es local).';
    }
    if (strpos($codigo, '08') === 0 || strpos($m, 'SQLSTATE[08') !== false || stripos($m, 'connection') !== false || stripos($m, 'authentication') !== false || stripos($m, 'role') !== false || stripos($m, 'database') !== false) {
        return 'No se pudo conectar con la base de datos. Revisa la cadena de conexión (DATABASE_URL o inc/config.local.php) y que PostgreSQL esté activo.';
    }
    return $generico;
}
