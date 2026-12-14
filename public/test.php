<?php
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/test.php';
require __DIR__ . '/inc/evaluaciones.php';

$u = requerir_login();
if (!$u['participante_id']) { header('Location: crear-cuenta.php'); exit; }
$pid = $u['participante_id'];
$error = '';

try {
    $pdo = db();
    if ((int) $pdo->query('SELECT COUNT(*) FROM items WHERE activo')->fetchColumn() === 0) {
        throw new RuntimeException('Aún no hay ítems cargados.');
    }
    // Antes del primer ítem se muestran las instrucciones; la evaluación se crea al pulsar «Empezar».
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && !isset($_GET['empezar'])) {
        $respondidos = 0;
        if ($activa = evaluacion_activa($pdo, $u['id'])) {
            $st = $pdo->prepare('SELECT COUNT(*) FROM respuestas WHERE evaluacion_id = ?');
            $st->execute([$activa]);
            $respondidos = (int) $st->fetchColumn();
        }
        if ($respondidos === 0) {
            instrucciones_test();
            exit;
        }
    }
    $eid = obtener_o_crear_evaluacion($pdo, $u['id'], $pid);
    $orden = orden_items($pdo, $eid);
    $total = count($orden);
    $st = $pdo->prepare('SELECT COUNT(*) FROM respuestas WHERE evaluacion_id = ?');
    $st->execute([$eid]);
    $hechos = (int) $st->fetchColumn();

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $hechos < $total && !csrf_valido()) {
        header('Location: test.php'); exit;
    }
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
            $st = $pdo->prepare('INSERT INTO respuestas (participante_id, evaluacion_id, item_id, respuesta, acierto, confianza, tiempo_ms,
                                                         orden, reproducciones, cambios, tiempo_confianza_ms)
                                 SELECT ?, ?, i.id, ?, (i.etiqueta = ?), ?, ?, ?, ?, ?, ? FROM items i WHERE i.id = ?
                                 ON CONFLICT (evaluacion_id, item_id) DO NOTHING');
            $st->execute([$pid, $eid, $resp, $resp, $conf, $tiempo, $hechos + 1,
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

    if ($hechos >= $total) {
        finalizar_evaluacion($pdo, $eid);
        header('Location: resultado.php?id=' . $eid); exit;
    }
    else {
        $siguiente = $orden[$hechos + 1] ?? null;
        $st = $pdo->prepare('SELECT id, tipo, archivo FROM items WHERE id = ?');
        $st->execute([$orden[$hechos]]);
        $item = $st->fetch();
        if ($siguiente) {
            $st = $pdo->prepare('SELECT archivo FROM items WHERE id = ?');
            $st->execute([$siguiente]);
            $archivo_sig = $st->fetchColumn();
        }
    }
} catch (RuntimeException $ex) {
    $error = $ex->getMessage();
} catch (Throwable $ex) {
    error_log($ex->getMessage());
    $error = 'No se pudo cargar el test en este momento. Intenta de nuevo en unos minutos.';
}

cabecera('Test', false, false);
if (empty($item)): ?>
  <div class="tarjeta-centro"><div class="alert alert-danger mb-0" role="alert"><?= e($error ?: 'No hay ítems disponibles.') ?></div></div>
<?php else:
  $n = $hechos + 1; $pct = (int) round($hechos / $total * 100); $ruta = ruta_item($item['archivo']);
  $es_img = $item['tipo'] === 'imagen'; ?>
  <div class="d-flex justify-content-between align-items-center mb-2">
    <h1 class="h4 mb-0" id="progreso">Ítem <?= $n ?> de <?= $total ?></h1>
    <span class="pildora"><?= icono($es_img ? 'imagen' : 'mic', 14) ?> <?= $es_img ? 'Imagen' : 'Audio' ?></span>
  </div>
  <div class="progress mb-4" role="progressbar" aria-labelledby="progreso" aria-valuenow="<?= $pct ?>" aria-valuemin="0" aria-valuemax="100">
    <div class="progress-bar" style="width:<?= $pct ?>%"></div></div>

  <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>

  <?php if (!empty($archivo_sig)): ?><link rel="prefetch" href="<?= ruta_item($archivo_sig) ?>"><?php endif; ?>
  <form method="post" id="form-item">
  <?= csrf_campo() ?>
  <div class="row g-4">
    <div class="col-lg-7">
      <?php if ($es_img): ?>
        <div class="item-media"><img class="img-fluid" style="max-height:520px" src="<?= $ruta ?>" decoding="async" fetchpriority="high" alt="Imagen del ítem <?= $n ?>. Decide si es real o fue generada con inteligencia artificial."></div>
      <?php else: ?>
        <div class="item-media item-audio">
          <div class="onda" aria-hidden="true"><?= str_repeat('<i></i>', 48) ?></div>
          <audio class="w-100" controls preload="auto" src="<?= $ruta ?>" aria-label="Audio del ítem <?= $n ?>"></audio>
          <p class="nota-ejemplo mt-3 mb-0">Puedes escuchar el audio las veces que quieras.</p>
        </div>
      <?php endif; ?>
    </div>
    <div class="col-lg-5">
      <div class="tarjeta-preguntas">
        <input type="hidden" name="item_id" value="<?= (int) $item['id'] ?>">
        <input type="hidden" name="tiempo_ms" id="tiempo_ms" value="">
        <input type="hidden" name="reproducciones" id="reproducciones" value="0">
        <input type="hidden" name="cambios" id="cambios" value="0">
        <input type="hidden" name="tiempo_conf_ms" id="tiempo_conf_ms" value="">
        <input type="hidden" name="dispositivo" id="dispositivo" value="">
        <input type="hidden" name="ancho" id="ancho" value="">
        <fieldset class="mb-4"><legend class="pregunta">1. ¿<?= $es_img ? 'Esta imagen es real o generada' : 'Este audio es real o generado' ?> con IA?</legend>
          <div class="opcion"><input class="visually-hidden" type="radio" name="respuesta" id="r-real" value="real" required>
            <label for="r-real"><span class="op-ico"><?= icono($es_img ? 'camara' : 'mic', 18) ?></span><span class="op-txt"><strong>Real</strong><small><?= $es_img ? 'Fotografía tomada con una cámara' : 'Voz grabada de una persona' ?></small></span><span class="op-radio" aria-hidden="true"></span></label></div>
          <div class="opcion"><input class="visually-hidden" type="radio" name="respuesta" id="r-ia" value="ia">
            <label for="r-ia"><span class="op-ico"><?= icono('ia', 18) ?></span><span class="op-txt"><strong>Generada con IA</strong><small><?= $es_img ? 'Creada por un modelo de inteligencia artificial' : 'Voz sintetizada o clonada con IA' ?></small></span><span class="op-radio" aria-hidden="true"></span></label></div>
        </fieldset>
        <fieldset class="mb-4"><legend class="pregunta">2. ¿Qué tan seguro estás de tu respuesta?</legend>
          <div class="num-opciones">
          <?php foreach (['1 · Nada seguro', '2 · Poco seguro', '3 · Medianamente seguro', '4 · Bastante seguro', '5 · Totalmente seguro'] as $k => $t): $v = $k + 1; ?>
            <input class="visually-hidden" type="radio" name="confianza" id="c<?= $v ?>" value="<?= $v ?>" <?= $v === 1 ? 'required' : '' ?>>
            <label for="c<?= $v ?>"><span aria-hidden="true"><?= $v ?></span><span class="visually-hidden"><?= e($t) ?></span></label>
          <?php endforeach; ?>
          </div>
          <div class="extremos" aria-hidden="true"><span>Nada seguro</span><span>Muy seguro</span></div>
        </fieldset>
        <button class="btn btn-primary w-100" type="submit"><?= $n < $total ? 'Confirmar y continuar' : 'Finalizar' ?> <?= icono('flecha', 18) ?></button>
      </div>
    </div>
  </div>
  </form>
  <script>
    var t0 = performance.now();
    var reproducciones = 0, cambios = 0, eleccion = '';

    // El cronómetro empieza cuando la imagen se ve o el audio puede sonar, para no contar la descarga.
    var medio = document.querySelector('.item-media img, .item-media audio'), tConf = null;
    function empezarReloj() { if (eleccion === '' && tConf === null) { t0 = performance.now(); } }
    if (medio && !(medio.tagName === 'IMG' ? medio.complete : medio.readyState >= 3)) {
      medio.addEventListener(medio.tagName === 'IMG' ? 'load' : 'canplay', empezarReloj, { once: true });
    }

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
