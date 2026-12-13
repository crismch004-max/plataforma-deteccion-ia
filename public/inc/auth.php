<?php
require_once __DIR__ . '/sesion_bd.php';

const CLAVE_MIN = 8;
const CLAVE_MAX = 72;
const INTENTOS_MAX = 5;
const BLOQUEO_MINUTOS = 5;
const NIVELES_EDUCATIVOS = ['Bachillerato', 'Tercer nivel (grado)', 'Cuarto nivel (posgrado)'];
const HASH_RELLENO = '$2y$10$9a2da/5OKItKFfGo1Zm4Z.BLV51e1ihYsxRDiZsDwAr4ZUn5xuc26';

function iniciar_sesion(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    ini_set('session.gc_maxlifetime', '7200');
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
    sesiones_en_bd();
    session_start();
}

function usuario_actual(): ?array {
    if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['usuario_id'])) return null;
    return [
        'id' => (int) $_SESSION['usuario_id'],
        'usuario' => (string) ($_SESSION['usuario'] ?? ''),
        'participante_id' => (int) ($_SESSION['participante_id'] ?? 0),
        'codigo' => (string) ($_SESSION['codigo'] ?? ''),
    ];
}

function requerir_login(): array {
    iniciar_sesion();
    $u = usuario_actual();
    if (!$u) { header('Location: login.php'); exit; }
    return $u;
}

function abrir_sesion_usuario(array $u): void {
    session_regenerate_id(true);
    $_SESSION['usuario_id'] = (int) $u['id'];
    $_SESSION['usuario'] = $u['usuario'];
    if (!empty($u['participante_id'])) {
        $_SESSION['participante_id'] = (int) $u['participante_id'];
        $_SESSION['codigo'] = (string) ($u['codigo'] ?? '');
    }
    unset($_SESSION['consentimiento']);
}

function cerrar_sesion(): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $c = session_get_cookie_params();
        setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $c['path'], 'secure' => $c['secure'], 'httponly' => true, 'samesite' => 'Lax']);
    }
    session_destroy();
}

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(32)); }
    return $_SESSION['csrf'];
}

function csrf_campo(): string {
    return '<input type="hidden" name="csrf" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

function csrf_valido(): bool {
    return !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''));
}

function error_usuario(string $usuario): ?string {
    if ($usuario === '') return 'Escribe un nombre de usuario.';
    if (!preg_match('/^[A-Za-z0-9_.]{3,20}$/', $usuario)) {
        return 'Usa de 3 a 20 caracteres: letras sin tilde, números, punto o guion bajo.';
    }
    return null;
}

function error_clave(string $clave, string $usuario = ''): ?string {
    if ($clave === '') return 'Escribe una contraseña.';
    if (strlen($clave) < CLAVE_MIN) return 'La contraseña debe tener al menos ' . CLAVE_MIN . ' caracteres.';
    if (strlen($clave) > CLAVE_MAX) return 'La contraseña no puede superar ' . CLAVE_MAX . ' caracteres.';
    if (!preg_match('/[A-Za-z]/', $clave) || !preg_match('/\d/', $clave)) return 'Incluye al menos una letra y un número.';
    if ($usuario !== '' && strcasecmp($clave, $usuario) === 0) return 'La contraseña no puede ser igual al usuario.';
    return null;
}

function crear_usuario(PDO $pdo, string $usuario, string $clave): ?array {
    try {
        $st = $pdo->prepare('INSERT INTO usuarios (usuario, clave_hash) VALUES (?, ?) RETURNING id');
        $st->execute([$usuario, password_hash($clave, PASSWORD_DEFAULT)]);
        return ['id' => (int) $st->fetchColumn(), 'usuario' => $usuario, 'participante_id' => 0, 'codigo' => ''];
    } catch (PDOException $ex) {
        if ($ex->getCode() === '23505') return null;
        throw $ex;
    }
}

function autenticar(PDO $pdo, string $usuario, string $clave): array {
    $generico = ['ok' => false, 'error' => 'Usuario o contraseña incorrectos.'];
    $st = $pdo->prepare('SELECT u.id, u.usuario, u.clave_hash, u.participante_id, p.codigo,
                                (u.bloqueado_hasta IS NOT NULL AND u.bloqueado_hasta > now()) AS bloqueado,
                                CEIL(EXTRACT(EPOCH FROM (u.bloqueado_hasta - now())) / 60) AS espera
                         FROM usuarios u LEFT JOIN participantes p ON p.id = u.participante_id
                         WHERE lower(u.usuario) = lower(?)');
    $st->execute([$usuario]);
    $u = $st->fetch();
    if (!$u) { password_verify($clave, HASH_RELLENO); return $generico; }
    if ($u['bloqueado']) {
        $m = max(1, (int) $u['espera']);
        return ['ok' => false, 'error' => 'Demasiados intentos fallidos. Intenta de nuevo en ' . $m . ' minuto' . ($m === 1 ? '' : 's') . '.'];
    }
    if (!password_verify($clave, $u['clave_hash'])) {
        $pdo->prepare('UPDATE usuarios SET
                         intentos = CASE WHEN intentos + 1 >= ? THEN 0 ELSE intentos + 1 END,
                         bloqueado_hasta = CASE WHEN intentos + 1 >= ? THEN now() + make_interval(mins => ?) ELSE bloqueado_hasta END
                       WHERE id = ?')
            ->execute([INTENTOS_MAX, INTENTOS_MAX, BLOQUEO_MINUTOS, $u['id']]);
        return $generico;
    }
    $pdo->prepare('UPDATE usuarios SET intentos = 0, bloqueado_hasta = NULL WHERE id = ?')->execute([$u['id']]);
    if (password_needs_rehash($u['clave_hash'], PASSWORD_DEFAULT)) {
        $pdo->prepare('UPDATE usuarios SET clave_hash = ? WHERE id = ?')->execute([password_hash($clave, PASSWORD_DEFAULT), $u['id']]);
    }
    return ['ok' => true, 'usuario' => $u];
}

function validar_perfil(array $post): array {
    $edad = filter_var($post['edad'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 18, 'max_range' => 99]]);
    $nivel = (string) ($post['nivel'] ?? '');
    $fam = filter_var($post['familiaridad'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);
    $errores = [];
    if ($edad === false) $errores['edad'] = 'Indica una edad válida (mayor de 18 años).';
    if (!in_array($nivel, NIVELES_EDUCATIVOS, true)) $errores['nivel'] = 'Selecciona tu nivel educativo.';
    if ($fam === false) $errores['familiaridad'] = 'Indica tu familiaridad con la IA.';
    return [['edad' => $edad, 'nivel' => $nivel, 'familiaridad' => $fam], $errores];
}

function crear_participante(PDO $pdo, array $perfil): ?array {
    $st = $pdo->prepare('INSERT INTO participantes (codigo, edad, nivel_educativo, familiaridad_ia)
                         VALUES (?, ?, ?, ?) ON CONFLICT (codigo) DO NOTHING RETURNING id');
    for ($i = 0; $i < 5; $i++) {
        $codigo = 'P' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
        $st->execute([$codigo, $perfil['edad'], $perfil['nivel'], $perfil['familiaridad']]);
        if ($id = $st->fetchColumn()) return ['id' => (int) $id, 'codigo' => $codigo];
    }
    return null;
}
