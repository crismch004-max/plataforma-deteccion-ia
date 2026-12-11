<?php
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/banco.php';
iniciar_sesion();
$u = usuario_actual();
if ($u && $u['participante_id']) { header('Location: index.php'); exit; }
$completar = (bool) $u;

$errores = [];
$usuario = trim((string) ($_POST['usuario'] ?? ''));
$acepto = ($_POST['consentimiento'] ?? '') === '1';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $clave = (string) ($_POST['clave'] ?? '');
    $repite = (string) ($_POST['clave2'] ?? '');
    if (!csrf_valido()) {
        $errores['general'] = 'El formulario expiró. Vuelve a intentarlo.';
    } else {
        if (!$completar) {
            if ($m = error_usuario($usuario)) $errores['usuario'] = $m;
            if ($m = error_clave($clave, $usuario)) $errores['clave'] = $m;
            if (!isset($errores['clave']) && $repite !== $clave) $errores['clave2'] = 'Las contraseñas no coinciden.';
        }
        [$perfil, $errores_perfil] = validar_perfil($_POST);
        $errores += $errores_perfil;
        if (!$acepto) $errores['consentimiento'] = 'Debes revisar y aceptar el consentimiento informado para continuar.';
        if (!$errores) {
            try {
                $pdo = db();
                $pdo->beginTransaction();
                $paso = 'crear_usuario';
                $cuenta = $completar ? $u : crear_usuario($pdo, $usuario, $clave);
                if (($paso = 'crear_participante') && !($participante = crear_participante($pdo, $perfil))) {
                    $pdo->rollBack();
                    $errores['general'] = 'No se pudo generar el código. Intenta de nuevo.';
                } else {
                    $paso = 'enlazar';
                    enlazar_participante($pdo, (int) $cuenta['id'], (int) $participante['id']);
                    $paso = 'commit';
                    $pdo->commit();
                    $cuenta['participante_id'] = $participante['id'];
                    $cuenta['codigo'] = $participante['codigo'];
                    if ($completar) {
                        $_SESSION['participante_id'] = $participante['id'];
                        $_SESSION['codigo'] = $participante['codigo'];
                    } else {
                        abrir_sesion_usuario($cuenta);
                    }
                    $_SESSION['aviso'] = ($completar ? 'Registro completado.' : 'Cuenta creada.')
                        . ' Tu ID es ' . (int) $cuenta['id'] . ': anótalo. Ya puedes comenzar tu primera evaluación.';
                    header('Location: index.php'); exit;
                }
            } catch (Throwable $ex) {
                if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
                error_log('crear-cuenta, paso ' . ($paso ?? 'conexion') . ': ' . get_class($ex) . ' ' . $ex->getMessage());
                // Si la base aún tiene el índice de "nombre único", se dice cuál es el problema real.
                $errores['general'] = preg_match('/(usuarios|participantes)_usuario/', $ex->getMessage())
                    ? 'La base de datos todavía exige nombres únicos. Falta ejecutar sql/nombres_repetidos.sql.'
                    : mensaje_error_bd($ex, 'No se pudo crear la cuenta en este momento. Intenta de nuevo en unos minutos.');
            }
        }
    }
}
$total_items = items_por_test();
cabecera($completar ? 'Completar registro' : 'Crear cuenta', false); ?>
<div class="tarjeta-centro" style="max-width:560px">
  <h1 class="h2"><?= $completar ? 'Completa tu registro' : 'Crear una cuenta' ?></h1>
  <p class="nota-ejemplo"><?= $completar ? 'Falta un último paso antes de comenzar.' : 'Elige un nombre de usuario (no uses tu nombre real) y una contraseña. No pedimos correo.' ?></p>
  <?php if (!empty($errores['general'])): ?><div class="alert alert-danger" role="alert"><?= e($errores['general']) ?></div><?php endif; ?>
  <form method="post" novalidate id="form-cuenta">
    <?= csrf_campo() ?>
    <?php if (!$completar): ?>
    <div class="mb-3">
      <label class="form-label fw-semibold" for="usuario">Usuario</label>
      <input class="form-control<?= isset($errores['usuario']) ? ' is-invalid' : '' ?>" type="text" id="usuario" name="usuario" minlength="3" maxlength="20" autocomplete="username" autocapitalize="none" spellcheck="false" required aria-describedby="ayuda-usuario" value="<?= e($usuario) ?>">
      <?php if (isset($errores['usuario'])): ?><div class="invalid-feedback"><?= e($errores['usuario']) ?></div><?php endif; ?>
      <div class="form-text" id="ayuda-usuario">De 3 a 20 caracteres: letras sin tilde, números, punto o guion bajo.</div>
    </div>
    <div class="mb-3">
      <label class="form-label fw-semibold" for="clave">Contraseña</label>
      <div class="input-group campo-clave">
        <input class="form-control<?= isset($errores['clave']) ? ' is-invalid' : '' ?>" type="password" id="clave" name="clave" maxlength="72" autocomplete="new-password" required aria-describedby="reglas-clave">
        <button class="btn btn-outline-dark ver-clave" type="button" aria-controls="clave" aria-pressed="false"><?= icono('ojo', 18) ?><span class="visually-hidden">Mostrar contraseña</span></button>
        <?php if (isset($errores['clave'])): ?><div class="invalid-feedback"><?= e($errores['clave']) ?></div><?php endif; ?>
      </div>
      <ul class="clave-reglas" id="reglas-clave">
        <li data-regla="largo">Al menos 8 caracteres</li>
        <li data-regla="letra">Una letra</li>
        <li data-regla="numero">Un número</li>
      </ul>
    </div>
    <div class="mb-4">
      <label class="form-label fw-semibold" for="clave2">Repite la contraseña</label>
      <input class="form-control<?= isset($errores['clave2']) ? ' is-invalid' : '' ?>" type="password" id="clave2" name="clave2" maxlength="72" autocomplete="new-password" required>
      <?php if (isset($errores['clave2'])): ?><div class="invalid-feedback"><?= e($errores['clave2']) ?></div><?php endif; ?>
    </div>
    <hr class="my-4">
    <?php endif; ?>

    <h2 class="h5">Antes de empezar</h2>
    <p class="nota-ejemplo">Estos datos son anónimos y permiten analizar los resultados por grupos. No pedimos tu nombre ni tu correo: se te asignará un código anónimo.</p>
    <div class="mb-3">
      <label class="form-label fw-semibold" for="edad">Edad (años)</label>
      <input class="form-control<?= isset($errores['edad']) ? ' is-invalid' : '' ?>" type="number" id="edad" name="edad" min="18" max="99" inputmode="numeric" placeholder="Ej.: 24" required value="<?= e($_POST['edad'] ?? '') ?>">
      <?php if (isset($errores['edad'])): ?><div class="invalid-feedback"><?= e($errores['edad']) ?></div><?php endif; ?>
    </div>
    <div class="mb-3">
      <label class="form-label fw-semibold" for="nivel">Nivel educativo</label>
      <select class="form-select<?= isset($errores['nivel']) ? ' is-invalid' : '' ?>" id="nivel" name="nivel" required>
        <option value="">Selecciona una opción</option>
        <?php foreach (NIVELES_EDUCATIVOS as $n): ?><option <?= (($_POST['nivel'] ?? '') === $n) ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?>
      </select>
      <?php if (isset($errores['nivel'])): ?><div class="invalid-feedback"><?= e($errores['nivel']) ?></div><?php endif; ?>
    </div>
    <fieldset class="mb-4">
      <legend class="form-label fs-6 fw-semibold">¿Qué tan familiarizado estás con la inteligencia artificial?</legend>
      <?php $f = [1 => 'Nada', 2 => 'Poco', 3 => 'Algo', 4 => 'Bastante', 5 => 'Mucho']; ?>
      <div class="num-opciones">
      <?php foreach ($f as $v => $t): ?>
        <input class="visually-hidden" type="radio" name="familiaridad" id="f<?= $v ?>" value="<?= $v ?>" <?= (($_POST['familiaridad'] ?? '') === (string) $v) ? 'checked' : '' ?>>
        <label for="f<?= $v ?>"><span aria-hidden="true"><?= $v ?></span><span class="visually-hidden"><?= $v ?> · <?= e($t) ?></span></label>
      <?php endforeach; ?>
      </div>
      <div class="extremos" aria-hidden="true"><span>Nada</span><span>Mucho</span></div>
      <?php if (isset($errores['familiaridad'])): ?><div class="text-danger small mt-2"><?= e($errores['familiaridad']) ?></div><?php endif; ?>
    </fieldset>

    <input type="hidden" name="consentimiento" id="consentimiento" value="<?= $acepto ? '1' : '' ?>">
    <div class="consent-bloque<?= isset($errores['consentimiento']) ? ' consent-error' : '' ?>" id="consent-bloque">
      <p class="mb-1" id="consent-linea">He leído esta información y <a href="#modal-consentimiento" id="abrir-consentimiento" class="enlace-acepto" role="button" aria-haspopup="dialog">acepto</a> participar de forma voluntaria.</p>
      <p class="consent-estado" id="consent-estado" role="status"<?= $acepto ? '' : ' hidden' ?>><?= icono('ok', 18) ?> Consentimiento aceptado</p>
      <p class="text-danger small mb-0" id="consent-error"<?= isset($errores['consentimiento']) ? '' : ' hidden' ?>><?= e($errores['consentimiento'] ?? 'Debes revisar y aceptar el consentimiento informado para continuar.') ?></p>
    </div>
    <button class="btn btn-primary w-100 mt-3" type="submit"><?= $completar ? 'Continuar' : 'Crear cuenta' ?> <?= icono('flecha', 18) ?></button>
  </form>
  <?php if (!$completar): ?><p class="text-center mt-4 mb-0">¿Ya tienes cuenta? <a href="login.php">Iniciar sesión</a></p><?php endif; ?>
</div>

<dialog class="modal-consent" id="modal-consentimiento" aria-labelledby="consent-titulo">
  <div class="modal-consent-caja">
    <div class="modal-consent-cab">
      <h2 class="h4 mb-0" id="consent-titulo">Consentimiento informado</h2>
      <button type="button" class="modal-consent-x" id="consent-cerrar" aria-label="Cerrar">&times;</button>
    </div>
    <div class="modal-consent-cuerpo" id="consent-cuerpo" tabindex="0">
      <p class="nota-ejemplo"><strong>Estudio:</strong> Diagnóstico de la capacidad de los usuarios para identificar contenido generado por inteligencia artificial mediante una plataforma web de evaluación. <strong>Responsables:</strong> Cristian Mañay y Francisco Carrión, Universidad de las Fuerzas Armadas ESPE (proyecto académico).</p>
      <div class="info-fila"><span class="info-ico"><?= icono('lista') ?></span><div><strong>Qué harás</strong>
        Observarás o escucharás <?= $total_items ?> ítems y decidirás si son reales o generados con IA, indicando qué tan seguro estás de cada respuesta. Tu participación es voluntaria y puedes abandonar en cualquier momento.</div></div>
      <div class="info-fila"><span class="info-ico"><?= icono('ojo') ?></span><div><strong>Qué datos se guardan</strong>
        Un nombre de usuario (alias) y una contraseña cifrada para tu cuenta, edad, nivel educativo, familiaridad con la IA, tus respuestas y datos de cómo respondes: el tiempo que tardas, las veces que reproduces un audio, los cambios de opción antes de confirmar, el tipo de dispositivo (celular, tableta o computadora) y el ancho de pantalla.</div></div>
      <div class="info-fila"><span class="info-ico"><?= icono('no') ?></span><div><strong>Qué no se guarda</strong>
        Nombre, correo, cédula ni IP. No se usan la cámara ni el micrófono. Se te asigna un código anónimo y los datos se usan solo con fines académicos, de forma agrupada. No hay riesgos conocidos más allá del tiempo que dediques al test.</div></div>
    </div>
    <div class="modal-consent-pie">
      <p class="small mb-2" id="consent-pista" aria-live="polite">Desplázate hasta el final del texto para poder aceptar.</p>
      <div class="form-check mb-3">
        <input class="form-check-input" type="checkbox" id="consent-check" disabled aria-describedby="consent-pista">
        <label class="form-check-label" for="consent-check">Soy mayor de edad, he leído esta información y acepto participar de forma voluntaria.</label>
      </div>
      <div class="d-flex flex-wrap justify-content-end gap-2">
        <button type="button" class="btn btn-outline-dark" id="consent-cancelar">Cancelar</button>
        <button type="button" class="btn btn-primary" id="consent-confirmar" disabled>Confirmar aceptación</button>
      </div>
    </div>
  </div>
</dialog>
<script src="assets/consentimiento.js?v=<?= (int) @filemtime(__DIR__ . '/assets/consentimiento.js') ?>" defer></script>
<script src="assets/auth.js?v=<?= (int) @filemtime(__DIR__ . '/assets/auth.js') ?>" defer></script>
<?php pie();
