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
