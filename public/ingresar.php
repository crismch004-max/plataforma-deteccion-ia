<?php
// Acceso: iniciar sesión o crear cuenta (con el consentimiento informado).
require __DIR__ . '/inc/sesion.php';
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
sesion_participante();
if (!empty($_SESSION['participante_id'])) { header('Location: test.php'); exit; }

$modo = ($_GET['modo'] ?? '') === 'crear' ? 'crear' : 'ingresar';
$errores = [];
$usuario = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $usuario = normalizar_usuario((string) ($_POST['usuario'] ?? ''));
    $clave = (string) ($_POST['clave'] ?? '');
    if (!token_valido((string) ($_POST['token'] ?? ''))) {
        $errores[] = 'La sesión expiró. Intenta de nuevo.';
    } elseif ($modo === 'crear') {
        if (!isset($_POST['acepto']))  $errores[] = 'Para continuar debes aceptar el consentimiento informado.';
        if (!usuario_valido($usuario)) $errores[] = 'El usuario debe tener de 4 a 20 caracteres: letras sin tildes, números, punto, guion o guion bajo.';
        if (strlen($clave) < 6 || strlen($clave) > 72) $errores[] = 'La contraseña debe tener al menos 6 caracteres.';
        elseif ($clave !== (string) ($_POST['clave2'] ?? '')) $errores[] = 'Las contraseñas no coinciden.';
        if (!$errores) {
            try {
                $st = db()->prepare('SELECT 1 FROM participantes WHERE usuario = ?');
                $st->execute([$usuario]);
                if ($st->fetchColumn()) {
                    $errores[] = 'Ese usuario ya existe. Elige otro o inicia sesión.';
                } else {
                    // La cuenta se guarda junto con los datos del perfil, en el paso siguiente.
                    $_SESSION['consentimiento'] = true;
                    $_SESSION['alta'] = ['usuario' => $usuario, 'hash' => password_hash($clave, PASSWORD_DEFAULT)];
                    header('Location: registro.php'); exit;
                }
            } catch (Throwable $ex) {
                error_log($ex->getMessage());
                $errores[] = 'No se pudo crear la cuenta en este momento. Intenta de nuevo en unos minutos.';
            }
        }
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
            $errores[] = 'Usuario o contraseña incorrectos.';
        } catch (Throwable $ex) {
            error_log($ex->getMessage());
            $errores[] = 'No se pudo iniciar sesión en este momento. Intenta de nuevo en unos minutos.';
        }
    }
}
cabecera($modo === 'crear' ? 'Crear cuenta' : 'Iniciar sesión', false); ?>
<?php if ($modo === 'crear') { pasos_barra(1); } ?>
<div class="tarjeta-centro" style="max-width:<?= $modo === 'crear' ? '680px' : '480px' ?>">
  <nav class="pestanas" aria-label="Acceso">
    <a href="ingresar.php"<?= $modo === 'ingresar' ? ' class="activa" aria-current="page"' : '' ?>>Iniciar sesión</a>
    <a href="ingresar.php?modo=crear"<?= $modo === 'crear' ? ' class="activa" aria-current="page"' : '' ?>>Crear cuenta</a>
  </nav>
  <h1 class="h3"><?= $modo === 'crear' ? 'Consentimiento informado y cuenta' : 'Iniciar sesión' ?></h1>
  <?php if ($errores): ?><div class="alert alert-danger" role="alert"><ul class="mb-0"><?php foreach ($errores as $m): ?><li><?= e($m) ?></li><?php endforeach; ?></ul></div><?php endif; ?>

<?php if ($modo === 'ingresar'): ?>
  <p class="nota-ejemplo">Entra con tu usuario y contraseña para continuar donde quedaste.</p>
  <form method="post" action="ingresar.php">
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
  <p class="mt-3 mb-0 text-center">¿Primera vez? <a href="ingresar.php?modo=crear">Crear cuenta</a></p>
<?php else: ?>
  <p class="nota-ejemplo"><strong>Estudio:</strong> Diagnóstico de la capacidad de los usuarios para identificar contenido generado por inteligencia artificial mediante una plataforma web de evaluación. <strong>Responsables:</strong> Cristian Mañay y Francisco Carrión, Universidad de las Fuerzas Armadas ESPE (proyecto académico).</p>
  <div class="info-fila"><span class="info-ico"><?= icono('lista') ?></span><div><strong>Qué harás</strong>
    Observarás o escucharás 20 ítems y decidirás si son reales o generados con IA, indicando qué tan seguro estás de cada respuesta. Tu participación es voluntaria y puedes abandonar en cualquier momento.</div></div>
  <div class="info-fila"><span class="info-ico"><?= icono('ojo') ?></span><div><strong>Qué datos se guardan</strong>
    Edad, nivel educativo, familiaridad con la IA, tus respuestas y datos de cómo respondes: el tiempo que tardas, las veces que reproduces un audio, los cambios de opción antes de confirmar, el tipo de dispositivo (celular, tableta o computadora) y el ancho de pantalla.</div></div>
  <div class="info-fila"><span class="info-ico"><?= icono('no') ?></span><div><strong>Qué no se guarda</strong>
    Nombre, correo, cédula ni IP. No se usan la cámara ni el micrófono. Crearás un usuario (sin tu nombre real) y una contraseña, que se guarda cifrada, solo para poder volver; se te asigna un código y los datos se usan solo con fines académicos, de forma agrupada. No hay riesgos conocidos más allá del tiempo que dediques al test.</div></div>
  <form method="post" action="ingresar.php?modo=crear">
    <input type="hidden" name="token" value="<?= e(token_form()) ?>">
    <div class="form-check my-3">
      <input class="form-check-input" type="checkbox" name="acepto" id="acepto" required <?= isset($_POST['acepto']) ? 'checked' : '' ?>>
      <label class="form-check-label" for="acepto">Soy mayor de edad, he leído esta información y acepto participar de forma voluntaria.</label>
    </div>
    <div class="mb-3">
      <label class="form-label fw-semibold" for="usuario">Crea un usuario</label>
      <input class="form-control" type="text" id="usuario" name="usuario" autocomplete="username" autocapitalize="none" maxlength="20" required aria-describedby="ayuda-usuario" value="<?= e($usuario) ?>">
      <div class="form-text" id="ayuda-usuario">De 4 a 20 caracteres. No uses tu nombre real ni tu correo.</div>
    </div>
    <div class="mb-3">
      <label class="form-label fw-semibold" for="clave">Crea una contraseña</label>
      <input class="form-control" type="password" id="clave" name="clave" autocomplete="new-password" minlength="6" maxlength="72" required aria-describedby="ayuda-clave">
      <div class="form-text" id="ayuda-clave">Mínimo 6 caracteres. Anótala: no se puede recuperar.</div>
    </div>
    <div class="mb-4">
      <label class="form-label fw-semibold" for="clave2">Repite la contraseña</label>
      <input class="form-control" type="password" id="clave2" name="clave2" autocomplete="new-password" maxlength="72" required>
    </div>
    <div class="d-flex flex-wrap justify-content-end gap-2">
      <a class="btn btn-outline-dark" href="index.php">Volver</a>
      <button class="btn btn-primary" type="submit">Acepto y continuar <?= icono('flecha', 18) ?></button>
    </div>
  </form>
<?php endif; ?>
</div>
<?php pie();
