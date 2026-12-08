<?php
require __DIR__ . '/inc/sesion.php';
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
sesion_participante();
if (!empty($_SESSION['participante_id'])) { header('Location: test.php'); exit; }

$error = ''; $usuario = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $usuario = normalizar_usuario((string) ($_POST['usuario'] ?? ''));
    $clave = (string) ($_POST['clave'] ?? '');
    if (!token_valido((string) ($_POST['token'] ?? ''))) {
        $error = 'La sesión expiró. Intenta de nuevo.';
    } else {
        try {
            $st = db()->prepare('SELECT id, codigo, password_hash FROM participantes WHERE usuario = ?');
            $st->execute([$usuario]);
            $p = $st->fetch();
            if ($p && password_verify($clave, (string) $p['password_hash'])) {
                session_regenerate_id(true);
                $_SESSION['participante_id'] = (int) $p['id'];
                $_SESSION['codigo'] = $p['codigo'];
                header('Location: test.php'); exit;      // test.php continúa donde quedó o muestra el resultado
            }
            usleep(600000);                              // pausa para frenar intentos repetidos
            $error = 'Usuario o contraseña incorrectos.';
        } catch (Throwable $ex) {
            error_log($ex->getMessage());
            $error = 'No se pudo iniciar sesión en este momento. Intenta de nuevo en unos minutos.';
        }
    }
}
cabecera('Iniciar sesión', false); ?>
<div class="tarjeta-centro" style="max-width:460px">
  <h1 class="h2">Iniciar sesión</h1>
  <p class="nota-ejemplo">Entra con el usuario y la contraseña que creaste para continuar donde quedaste.</p>
  <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
  <form method="post">
    <input type="hidden" name="token" value="<?= e(token_form()) ?>">
    <div class="mb-3">
      <label class="form-label fw-semibold" for="usuario">Usuario</label>
      <input class="form-control" type="text" id="usuario" name="usuario" autocomplete="username" autocapitalize="none" required value="<?= e($usuario) ?>">
    </div>
    <div class="mb-4">
      <label class="form-label fw-semibold" for="clave">Contraseña</label>
      <input class="form-control" type="password" id="clave" name="clave" autocomplete="current-password" required>
    </div>
    <button class="btn btn-primary w-100" type="submit">Entrar <?= icono('flecha', 18) ?></button>
  </form>
  <p class="mt-3 mb-0 text-center">¿Primera vez? <a href="consentimiento.php">Participar en el estudio</a></p>
</div>
<?php pie();
