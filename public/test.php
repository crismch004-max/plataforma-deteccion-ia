<?php
session_start();
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/test.php';

if (empty($_SESSION['participante_id'])) { header('Location: index.php'); exit; }
$pid = (int) $_SESSION['participante_id'];
$error = '';

try {
    $pdo = db();
    $orden = orden_items($pdo, $pid);
    $total = count($orden);
    $hechos = (int) $pdo->query('SELECT COUNT(*) FROM respuestas WHERE participante_id = ' . $pid)->fetchColumn();

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $hechos < $total) {
        $item_id = (int) $orden[$hechos];              // el ítem lo decide el servidor
        // Si el formulario no corresponde al ítem actual (doble clic o página vieja), se ignora.
        if ((int) ($_POST['item_id'] ?? 0) !== $item_id) { header('Location: test.php'); exit; }
        $resp = $_POST['respuesta'] ?? '';
        $conf = filter_var($_POST['confianza'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 5]]);
        $tiempo = filter_var($_POST['tiempo_ms'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3600000]]);
        if (!in_array($resp, ['real', 'ia'], true) || $conf === false) {
            $error = 'Elige una respuesta y tu nivel de seguridad para continuar.';
        } else {
            $st = $pdo->prepare('INSERT INTO respuestas (participante_id, item_id, respuesta, acierto, confianza, tiempo_ms)
                                 SELECT ?, i.id, ?, (i.etiqueta = ?), ?, ? FROM items i WHERE i.id = ?
                                 ON CONFLICT (participante_id, item_id) DO NOTHING');
            $st->execute([$pid, $resp, $resp, $conf, $tiempo === false ? null : $tiempo, $item_id]);
            header('Location: test.php'); exit;         // evita reenvío al recargar
        }
    }

    if ($total === 0) { $error = 'Aún no hay ítems cargados.'; }
    elseif ($hechos >= $total) { header('Location: resultado.php'); exit; }
    else {
        $st = $pdo->prepare('SELECT id, tipo, archivo FROM items WHERE id = ?');
        $st->execute([$orden[$hechos]]);
        $item = $st->fetch();
    }
} catch (Throwable $ex) {
    error_log($ex->getMessage());
    $error = 'No se pudo cargar el test en este momento. Intenta de nuevo en unos minutos.';
}

cabecera('Test');
if (empty($item)): ?>
  <div class="alert alert-danger" role="alert"><?= e($error ?: 'No hay ítems disponibles.') ?></div>
<?php else:
  $n = $hechos + 1; $pct = (int) round($hechos / $total * 100); $ruta = 'items/' . rawurlencode($item['archivo']); ?>
  <p class="mb-1" id="progreso">Ítem <?= $n ?> de <?= $total ?></p>
  <div class="progress mb-3" role="progressbar" aria-labelledby="progreso" aria-valuenow="<?= $pct ?>" aria-valuemin="0" aria-valuemax="100">
    <div class="progress-bar bg-dark" style="width:<?= $pct ?>%"></div></div>

  <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>

  <?php if ($item['tipo'] === 'imagen'): ?>
    <h1 class="h4">Observa la imagen</h1>
    <img class="img-fluid mb-3" style="max-height:480px;border:2px solid #111" src="<?= $ruta ?>" alt="Imagen del ítem <?= $n ?>. Decide si es real o fue generada con inteligencia artificial.">
  <?php else: ?>
    <h1 class="h4">Escucha el audio</h1>
    <audio class="w-100 mb-3" controls preload="auto" src="<?= $ruta ?>" aria-label="Audio del ítem <?= $n ?>"></audio>
  <?php endif; ?>

  <form method="post" id="form-item">
    <input type="hidden" name="item_id" value="<?= (int) $item['id'] ?>">
    <input type="hidden" name="tiempo_ms" id="tiempo_ms" value="">
    <fieldset class="mb-4"><legend class="form-label fs-6">¿Este contenido es real o fue generado por IA?</legend>
      <div class="form-check"><input class="form-check-input" type="radio" name="respuesta" id="r-real" value="real" required><label class="form-check-label" for="r-real">Real</label></div>
      <div class="form-check"><input class="form-check-input" type="radio" name="respuesta" id="r-ia" value="ia"><label class="form-check-label" for="r-ia">Generado por IA</label></div>
    </fieldset>
    <fieldset class="mb-4 escala"><legend class="form-label fs-6">¿Qué tan seguro estás de tu respuesta?</legend>
      <div class="d-flex flex-wrap">
      <?php foreach (['1 · Nada seguro', '2 · Poco seguro', '3 · Medianamente seguro', '4 · Bastante seguro', '5 · Totalmente seguro'] as $k => $t): $v = $k + 1; ?>
        <div class="form-check"><input class="form-check-input" type="radio" name="confianza" id="c<?= $v ?>" value="<?= $v ?>" <?= $v === 1 ? 'required' : '' ?>><label class="form-check-label" for="c<?= $v ?>"><?= e($t) ?></label></div>
      <?php endforeach; ?>
      </div>
    </fieldset>
    <button class="btn btn-primary" type="submit"><?= $n < $total ? 'Siguiente' : 'Finalizar' ?></button>
  </form>
  <script>
    var t0 = performance.now();
    document.getElementById('form-item').addEventListener('submit', function (ev) {
      var f = ev.target, b = f.querySelector('button[type=submit]');
      if (b.disabled) { ev.preventDefault(); return; }
      document.getElementById('tiempo_ms').value = Math.round(performance.now() - t0);
      b.disabled = true;   // evita doble envío
    });
  </script>
<?php endif;
pie();
