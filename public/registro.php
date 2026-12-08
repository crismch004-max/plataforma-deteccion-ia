<?php
require __DIR__ . '/inc/sesion.php';
sesion_participante();
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
if (empty($_SESSION['consentimiento'])) { header('Location: consentimiento.php'); exit; }

$niveles = ['Bachillerato', 'Tercer nivel (grado)', 'Cuarto nivel (posgrado)'];
$errores = []; $codigo = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $edad  = filter_var($_POST['edad'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 18, 'max_range' => 99]]);
    $nivel = $_POST['nivel'] ?? '';
    $fam   = filter_var($_POST['familiaridad'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);
    $usuario = normalizar_usuario((string) ($_POST['usuario'] ?? ''));
    $clave   = (string) ($_POST['clave'] ?? '');
    if (!usuario_valido($usuario))    $errores[] = 'El usuario debe tener de 4 a 20 caracteres: letras sin tildes, números, punto, guion o guion bajo.';
    if (strlen($clave) < 6 || strlen($clave) > 72) $errores[] = 'La contraseña debe tener al menos 6 caracteres.';
    elseif ($clave !== (string) ($_POST['clave2'] ?? '')) $errores[] = 'Las contraseñas no coinciden.';
    if ($edad === false)              $errores[] = 'Indica una edad válida (mayor de 18 años).';
    if (!in_array($nivel, $niveles, true)) $errores[] = 'Selecciona tu nivel educativo.';
    if ($fam === false)               $errores[] = 'Indica tu familiaridad con la IA.';
    if (!$errores) {
        try {
            $pdo = db();
            $st = $pdo->prepare('SELECT 1 FROM participantes WHERE usuario = ?');
            $st->execute([$usuario]);
            if ($st->fetchColumn()) { $errores[] = 'Ese usuario ya existe. Elige otro o inicia sesión.'; }
            $hash = password_hash($clave, PASSWORD_DEFAULT);
            for ($i = 0; $i < 5 && !$codigo && !$errores; $i++) {
                $c = 'P' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
                $st = $pdo->prepare('INSERT INTO participantes (codigo, edad, nivel_educativo, familiaridad_ia, usuario, password_hash)
                                     VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT (codigo) DO NOTHING RETURNING id');
                $st->execute([$c, $edad, $nivel, $fam, $usuario, $hash]);
                if ($id = $st->fetchColumn()) { session_regenerate_id(true); $codigo = $c; $_SESSION['participante_id'] = $id; $_SESSION['codigo'] = $c; }
            }
            if (!$codigo) { if (!$errores) $errores[] = 'No se pudo generar el código. Intenta de nuevo.'; }
            else { header('Location: test.php'); exit; }
        } catch (Throwable $ex) {
            error_log($ex->getMessage());
            $errores[] = 'No se pudo guardar el registro en este momento. Intenta de nuevo en unos minutos.';
        }
    }
}
cabecera('Registro', false); ?>
<?php pasos_barra(2); ?>
<div class="tarjeta-centro" style="max-width:560px">
  <h1 class="h2">Antes de empezar</h1>
  <p class="nota-ejemplo">Estos datos son anónimos y permiten analizar los resultados por grupos. No pedimos tu nombre ni tu correo.</p>
  <?php if ($errores): ?><div class="alert alert-danger" role="alert"><ul class="mb-0"><?php foreach ($errores as $m): ?><li><?= e($m) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
  <form method="post" novalidate>
    <div class="mb-3">
      <label class="form-label fw-semibold" for="usuario">Crea un usuario</label>
      <input class="form-control" type="text" id="usuario" name="usuario" autocomplete="username" autocapitalize="none" maxlength="20" required aria-describedby="ayuda-usuario" value="<?= e($_POST['usuario'] ?? '') ?>">
      <div class="form-text" id="ayuda-usuario">De 4 a 20 caracteres. No uses tu nombre real ni tu correo.</div>
    </div>
    <div class="mb-3">
      <label class="form-label fw-semibold" for="clave">Crea una contraseña</label>
      <input class="form-control" type="password" id="clave" name="clave" autocomplete="new-password" minlength="6" maxlength="72" required aria-describedby="ayuda-clave">
      <div class="form-text" id="ayuda-clave">Mínimo 6 caracteres. Anótala: no se puede recuperar.</div>
    </div>
    <div class="mb-3">
      <label class="form-label fw-semibold" for="clave2">Repite la contraseña</label>
      <input class="form-control" type="password" id="clave2" name="clave2" autocomplete="new-password" maxlength="72" required>
    </div>
    <div class="mb-3">
      <label class="form-label fw-semibold" for="edad">Edad (años)</label>
      <input class="form-control" type="number" id="edad" name="edad" min="18" max="99" inputmode="numeric" placeholder="Ej.: 24" required value="<?= e($_POST['edad'] ?? '') ?>">
    </div>
    <div class="mb-3">
      <label class="form-label fw-semibold" for="nivel">Nivel educativo</label>
      <select class="form-select" id="nivel" name="nivel" required>
        <option value="">Selecciona una opción</option>
        <?php foreach ($niveles as $n): ?><option <?= (($_POST['nivel'] ?? '') === $n) ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?>
      </select>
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
    </fieldset>
    <div class="d-flex justify-content-end"><button class="btn btn-primary" type="submit">Iniciar test <?= icono('flecha', 18) ?></button></div>
  </form>
</div>
<p class="text-center mt-3">¿Ya tienes cuenta? <a href="ingresar.php">Iniciar sesión</a></p>
<?php pie();
