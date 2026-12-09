<?php
require __DIR__ . '/inc/layout.php';
$u = requerir_login();
if ($u['participante_id']) { header('Location: test.php'); exit; }
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['acepto'])) {
        $_SESSION['consentimiento'] = true;
        header('Location: registro.php'); exit;
    }
    $error = 'Para continuar debes aceptar el consentimiento informado.';
}
cabecera('Consentimiento informado', false); ?>
<?php pasos_barra(1); ?>
<div class="tarjeta-centro">
  <h1 class="h2">Consentimiento informado</h1>
  <p class="nota-ejemplo"><strong>Estudio:</strong> Diagnóstico de la capacidad de los usuarios para identificar contenido generado por inteligencia artificial mediante una plataforma web de evaluación. <strong>Responsables:</strong> Cristian Mañay y Francisco Carrión, Universidad de las Fuerzas Armadas ESPE (proyecto académico).</p>

  <div class="info-fila"><span class="info-ico"><?= icono('lista') ?></span><div><strong>Qué harás</strong>
    Observarás o escucharás 20 ítems y decidirás si son reales o generados con IA, indicando qué tan seguro estás de cada respuesta. Tu participación es voluntaria y puedes abandonar en cualquier momento.</div></div>
  <div class="info-fila"><span class="info-ico"><?= icono('ojo') ?></span><div><strong>Qué datos se guardan</strong>
    Un nombre de usuario (alias) y una contraseña cifrada para tu cuenta, edad, nivel educativo, familiaridad con la IA, tus respuestas y datos de cómo respondes: el tiempo que tardas, las veces que reproduces un audio, los cambios de opción antes de confirmar, el tipo de dispositivo (celular, tableta o computadora) y el ancho de pantalla.</div></div>
  <div class="info-fila"><span class="info-ico"><?= icono('no') ?></span><div><strong>Qué no se guarda</strong>
    Nombre, correo, cédula ni IP. No se usan la cámara ni el micrófono. Se te asigna un código anónimo y los datos se usan solo con fines académicos, de forma agrupada. No hay riesgos conocidos más allá del tiempo que dediques al test.</div></div>

  <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
  <form method="post">
    <div class="form-check mb-3">
      <input class="form-check-input" type="checkbox" name="acepto" id="acepto" required>
      <label class="form-check-label" for="acepto">Soy mayor de edad, he leído esta información y acepto participar de forma voluntaria.</label>
    </div>
    <div class="d-flex flex-wrap justify-content-end gap-2">
      <a class="btn btn-outline-dark" href="index.php">Volver</a>
      <button class="btn btn-primary" type="submit">Acepto y continuar <?= icono('flecha', 18) ?></button>
    </div>
  </form>
</div>
<?php pie();
