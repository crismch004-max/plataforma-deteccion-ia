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
        // Entero dentro de un rango, o null si falta o es inválido (la telemetría nunca bloquea el envío).
        $entero = function (string $campo, int $min, int $max) {
            $v = filter_var($_POST[$campo] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
            return $v === false ? null : $v;
        };
        $tiempo = $entero('tiempo_ms', 0, 3600000);
        if (!in_array($resp, ['real', 'ia'], true) || $conf === false) {
            $error = 'Elige una respuesta y tu nivel de seguridad para continuar.';
        } else {
            $st = $pdo->prepare('INSERT INTO respuestas (participante_id, item_id, respuesta, acierto, confianza, tiempo_ms,
                                                         orden, reproducciones, cambios, tiempo_confianza_ms)
                                 SELECT ?, i.id, ?, (i.etiqueta = ?), ?, ?, ?, ?, ?, ? FROM items i WHERE i.id = ?
                                 ON CONFLICT (participante_id, item_id) DO NOTHING');
            $st->execute([$pid, $resp, $resp, $conf, $tiempo, $hechos + 1,
                          $entero('reproducciones', 0, 255), $entero('cambios', 0, 255),
                          $entero('tiempo_conf_ms', 0, 3600000), $item_id]);

            // Dispositivo y ancho de pantalla: se guardan una sola vez por participante (no se guarda el user agent).
            $disp = $_POST['dispositivo'] ?? '';
            $ancho = $entero('ancho', 200, 10000);
            if (in_array($disp, ['movil', 'tablet', 'computadora'], true) && $ancho !== null) {
                $pdo->prepare('UPDATE participantes SET dispositivo = ?, ancho_pantalla = ? WHERE id = ? AND dispositivo IS NULL')
                    ->execute([$disp, $ancho, $pid]);
            }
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
    <div class="progress-bar" style="width:<?= $pct ?>%"></div></div>

  <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>

  <?php if ($item['tipo'] === 'imagen'): ?>
    <h1 class="h4">Observa la imagen</h1>
    <div class="item-media mb-4"><img class="img-fluid" style="max-height:480px" src="<?= $ruta ?>" alt="Imagen del ítem <?= $n ?>. Decide si es real o fue generada con inteligencia artificial."></div>
  <?php else: ?>
    <h1 class="h4">Escucha el audio</h1>
    <div class="item-media mb-4"><audio class="w-100" controls preload="auto" src="<?= $ruta ?>" aria-label="Audio del ítem <?= $n ?>"></audio></div>
  <?php endif; ?>

  <form method="post" id="form-item">
    <input type="hidden" name="item_id" value="<?= (int) $item['id'] ?>">
    <input type="hidden" name="tiempo_ms" id="tiempo_ms" value="">
    <input type="hidden" name="reproducciones" id="reproducciones" value="0">
    <input type="hidden" name="cambios" id="cambios" value="0">
    <input type="hidden" name="tiempo_conf_ms" id="tiempo_conf_ms" value="">
    <input type="hidden" name="dispositivo" id="dispositivo" value="">
    <input type="hidden" name="ancho" id="ancho" value="">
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
    var reproducciones = 0, cambios = 0, eleccion = '';

    // Reproducciones del audio (cada evento play).
    var audio = document.querySelector('audio');
    if (audio) { audio.addEventListener('play', function () { reproducciones++; }); }

    // Cambios de respuesta: la primera elección no cuenta, solo cambiarla después.
    document.querySelectorAll('input[name=respuesta]').forEach(function (r) {
      r.addEventListener('change', function () {
        if (eleccion !== '' && eleccion !== r.value) { cambios++; }
        eleccion = r.value;
      });
    });

    // Tiempo hasta elegir la confianza (se actualiza si la cambia; queda la última elección).
    var tConf = null;
    document.querySelectorAll('input[name=confianza]').forEach(function (c) {
      c.addEventListener('change', function () { tConf = Math.round(performance.now() - t0); });
    });

    // Dispositivo (solo categoría, sin guardar el user agent) y ancho de pantalla.
    function tipoDispositivo() {
      var ua = navigator.userAgent, w = Math.min(screen.width, screen.height);
      if (/iPad|Tablet/i.test(ua) || (/Android/i.test(ua) && !/Mobile/i.test(ua))) { return 'tablet'; }
      if (/Mobi|iPhone|Android/i.test(ua) || w < 600) { return 'movil'; }
      return 'computadora';
    }

    document.getElementById('form-item').addEventListener('submit', function (ev) {
      var f = ev.target, b = f.querySelector('button[type=submit]');
      if (b.disabled) { ev.preventDefault(); return; }
      document.getElementById('tiempo_ms').value = Math.round(performance.now() - t0);
      document.getElementById('reproducciones').value = Math.min(reproducciones, 255);
      document.getElementById('cambios').value = Math.min(cambios, 255);
      document.getElementById('tiempo_conf_ms').value = tConf === null ? '' : tConf;
      document.getElementById('dispositivo').value = tipoDispositivo();
      document.getElementById('ancho').value = window.innerWidth;
      b.disabled = true;   // evita doble envío
    });
  </script>
<?php endif;
pie();
