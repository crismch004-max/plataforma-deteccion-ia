<?php
require __DIR__ . '/inc/sesion.php';
sesion_participante();
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
if (empty($_SESSION['consentimiento']) || empty($_SESSION['alta'])) { header('Location: ingresar.php?modo=crear'); exit; }
$usuario = $_SESSION['alta']['usuario'];
$hash = $_SESSION['alta']['hash'];

$niveles = ['Bachillerato', 'Tercer nivel (grado)', 'Cuarto nivel (posgrado)'];
$errores = []; $codigo = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $edad  = filter_var($_POST['edad'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 18, 'max_range' => 99]]);
    $nivel = $_POST['nivel'] ?? '';
    $fam   = filter_var($_POST['familiaridad'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);
    if ($edad === false)              $errores[] = 'Indica una edad válida (mayor de 18 años).';
    if (!in_array($nivel, $niveles, true)) $errores[] = 'Selecciona tu nivel educativo.';
    if ($fam === false)               $errores[] = 'Indica tu familiaridad con la IA.';
    if (!$errores) {
        try {
            $pdo = db();
            $st = $pdo->prepare('SELECT 1 FROM participantes WHERE usuario = ?');
            $st->execute([$usuario]);
            if ($st->fetchColumn()) { $errores[] = 'Ese usuario ya existe. Vuelve a "Crear cuenta" y elige otro.'; }
            for ($i = 0; $i < 5 && !$codigo && !$errores; $i++) {
                $c = 'P' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
                $st = $pdo->prepare('INSERT INTO participantes (codigo, edad, nivel_educativo, familiaridad_ia, usuario, password_hash)
                                     VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT (codigo) DO NOTHING RETURNING id');
                $st->execute([$c, $edad, $nivel, $fam, $usuario, $hash]);
                if ($id = $st->fetchColumn()) { session_regenerate_id(true); unset($_SESSION['alta']); $codigo = $c; $_SESSION['participante_id'] = $id; $_SESSION['codigo'] = $c; }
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
<?php pie();
