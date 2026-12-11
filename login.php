<?php
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
iniciar_sesion();
if (usuario_actual()) { header('Location: index.php'); exit; }

$errores = [];
$usuario = trim((string) ($_POST['usuario'] ?? ''));
$aviso = $_SESSION['aviso'] ?? '';
unset($_SESSION['aviso']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $clave = (string) ($_POST['clave'] ?? '');
    if (!csrf_valido()) {
        $errores['general'] = 'El formulario expiró. Vuelve a intentarlo.';
    } else {
        if ($usuario === '') $errores['usuario'] = 'Escribe tu nombre de usuario.';
        if ($clave === '')   $errores['clave'] = 'Escribe tu contraseña.';
        if (!$errores) {
            try {
                $r = autenticar(db(), $usuario, $clave);
                if ($r['ok']) {
                    abrir_sesion_usuario($r['usuario']);
                    header('Location: index.php'); exit;
                }
                $errores['general'] = $r['error'];
            } catch (Throwable $ex) {
                error_log($ex->getMessage());
                $errores['general'] = mensaje_error_bd($ex, 'No se pudo iniciar sesión en este momento. Intenta de nuevo en unos minutos.');
            }
        }
    }
}
cabecera('Iniciar sesión', false); ?>
<div class="tarjeta-centro" style="max-width:480px">
  <h1 class="h2">Iniciar sesión</h1>
  <p class="nota-ejemplo">Entra con tu cuenta para realizar una evaluación y consultar tus resultados anteriores.</p>
  <?php if ($aviso): ?><div class="alert alert-success" role="status"><?= e($aviso) ?></div><?php endif; ?>
  <?php if (!empty($errores['general'])): ?><div class="alert alert-danger" role="alert"><?= e($errores['general']) ?></div><?php endif; ?>
  <form method="post" novalidate id="form-login">
    <?= csrf_campo() ?>
    <div class="mb-3">
      <label class="form-label fw-semibold" for="usuario">Usuario</label>
      <input class="form-control<?= isset($errores['usuario']) ? ' is-invalid' : '' ?>" type="text" id="usuario" name="usuario" maxlength="30" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus value="<?= e($usuario) ?>">
      <?php if (isset($errores['usuario'])): ?><div class="invalid-feedback"><?= e($errores['usuario']) ?></div><?php endif; ?>
      <div class="form-text">Si otra persona usa tu mismo nombre, también puedes escribirlo con tu ID (ejemplo: lucia#31).</div>
    </div>
    <div class="mb-4">
      <label class="form-label fw-semibold" for="clave">Contraseña</label>
      <div class="input-group campo-clave">
        <input class="form-control<?= isset($errores['clave']) ? ' is-invalid' : '' ?>" type="password" id="clave" name="clave" maxlength="72" autocomplete="current-password" required>
        <button class="btn btn-outline-dark ver-clave" type="button" aria-controls="clave" aria-pressed="false"><?= icono('ojo', 18) ?><span class="visually-hidden">Mostrar contraseña</span></button>
        <?php if (isset($errores['clave'])): ?><div class="invalid-feedback"><?= e($errores['clave']) ?></div><?php endif; ?>
      </div>
    </div>
    <button class="btn btn-primary w-100" type="submit">Entrar <?= icono('flecha', 18) ?></button>
  </form>
  <p class="text-center mt-4 mb-0">¿Aún no tienes cuenta? <a href="crear-cuenta.php">Crear una cuenta</a></p>
</div>
<a class="btn btn-outline-dark btn-sm acceso-admin" href="admin.php"><?= icono('usuario', 16) ?> Entrar como admin</a>
<script src="assets/auth.js?v=<?= (int) @filemtime(__DIR__ . '/assets/auth.js') ?>" defer></script>
<?php pie();
