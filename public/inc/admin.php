<?php
// Sesión del administrador (equipo investigador). Usa su propia cookie, separada de la de los participantes.
// La clave es la variable de entorno ADMIN_KEY (en Render, junto a DATABASE_URL). Nunca va en el repositorio.

require_once __DIR__ . '/sesion_bd.php';

function admin_sesion(): void {
    if (session_status() === PHP_SESSION_ACTIVE) { return; }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
          || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');   // Render termina HTTPS en su proxy
    session_name('admin_sid');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
    sesiones_en_bd();
    session_start();
}

function admin_ok(): bool {
    admin_sesion();
    return !empty($_SESSION['admin']);
}

function admin_requerir(): void {
    if (!admin_ok()) { header('Location: admin.php'); exit; }
}

const ADMIN_INTENTOS = 5;
const ADMIN_BLOQUEO_SEG = 300;

// El contador es común a todos (no se guarda la IP): tras 5 claves erradas nadie puede intentar durante 5 minutos.
// Quien ya tiene la sesión abierta no se ve afectado.

/** Segundos que faltan para poder intentar otra vez (0 si no hay bloqueo). Crea la tabla la primera vez. */
function admin_bloqueo_restante(PDO $pdo): int {
    try {
        $hasta = $pdo->query('SELECT hasta FROM admin_acceso WHERE id = 1')->fetchColumn();
    } catch (PDOException $ex) { $hasta = false; }
    if ($hasta === false) {
        $pdo->exec('CREATE TABLE IF NOT EXISTS admin_acceso (id INTEGER PRIMARY KEY, intentos INTEGER NOT NULL DEFAULT 0, hasta BIGINT NOT NULL DEFAULT 0)');
        $pdo->exec('INSERT INTO admin_acceso (id) VALUES (1) ON CONFLICT (id) DO NOTHING');
        return 0;
    }
    return max(0, (int) $hasta - time());
}

function admin_intento_fallido(PDO $pdo): void {
    $pdo->prepare('UPDATE admin_acceso SET intentos = CASE WHEN intentos + 1 >= ' . ADMIN_INTENTOS . ' THEN 0 ELSE intentos + 1 END,
                                           hasta = CASE WHEN intentos + 1 >= ' . ADMIN_INTENTOS . ' THEN ? ELSE hasta END WHERE id = 1')
        ->execute([time() + ADMIN_BLOQUEO_SEG]);
}

function admin_intento_correcto(PDO $pdo): void {
    $pdo->exec('UPDATE admin_acceso SET intentos = 0, hasta = 0 WHERE id = 1');
}
