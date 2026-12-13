<?php
// Sesión del participante. El usuario y la contraseña sirven para volver y continuar el estudio.
require_once __DIR__ . '/sesion_bd.php';

function sesion_participante(): void {
    if (session_status() === PHP_SESSION_ACTIVE) { return; }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
          || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');   // Render termina HTTPS en su proxy
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
    sesiones_en_bd();
    session_start();
}

function token_form(): string {
    sesion_participante();
    if (empty($_SESSION['token'])) { $_SESSION['token'] = bin2hex(random_bytes(16)); }
    return $_SESSION['token'];
}

function token_valido(string $t): bool {
    sesion_participante();
    return !empty($_SESSION['token']) && hash_equals($_SESSION['token'], $t);
}

// El nombre de usuario se guarda siempre en minúsculas.
function normalizar_usuario(string $u): string { return strtolower(trim($u)); }
function usuario_valido(string $u): bool { return (bool) preg_match('/^[a-z0-9._-]{4,20}$/', $u); }
