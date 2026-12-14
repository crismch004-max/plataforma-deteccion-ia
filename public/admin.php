<?php
// Panel del investigador: acceso con ADMIN_KEY, métricas descriptivas y exportación a .csv.
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/admin.php';
require __DIR__ . '/inc/analitica.php';
require __DIR__ . '/inc/panel.php';
require __DIR__ . '/inc/panel_fase4.php';

admin_sesion();
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = $_POST['accion'] ?? '';
    if (!csrf_valido()) {
        $error = 'La sesión expiró. Intenta de nuevo.';
    } elseif ($accion === 'entrar') {
        $clave = getenv('ADMIN_KEY');
        $pdo_acceso = null; $espera = 0;
        try { $pdo_acceso = db(); $espera = admin_bloqueo_restante($pdo_acceso); }
        catch (Throwable $ex) { $pdo_acceso = null; error_log('bloqueo admin: ' . $ex->getMessage()); }   // sin base queda la pausa
        if (!$clave) { $error = 'El acceso de administrador no está configurado en el servidor.'; }
        elseif ($espera > 0) { $error = 'Demasiados intentos fallidos. Intenta de nuevo en ' . (int) ceil($espera / 60) . ' min.'; }
        elseif (hash_equals($clave, (string) ($_POST['clave'] ?? ''))) {
            if ($pdo_acceso) { admin_intento_correcto($pdo_acceso); }
            session_regenerate_id(true); $_SESSION['admin'] = true; header('Location: admin.php'); exit;
        } else {
            if ($pdo_acceso) { admin_intento_fallido($pdo_acceso); }
            usleep(800000); $error = 'Clave incorrecta.';             // pausa para frenar intentos repetidos
        }
    } elseif ($accion === 'salir') {
        $_SESSION = []; session_destroy(); header('Location: admin.php'); exit;
    }
}

if (!admin_ok()) {
    cabecera('Acceso del investigador'); ?>
    <h1 class="h3">Acceso del investigador</h1>
    <p>Esta página es solo para el equipo investigador.</p>
    <?php if ($error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
    <form method="post" style="max-width:420px">
      <input type="hidden" name="accion" value="entrar">
      <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
      <div class="mb-3">
        <label class="form-label" for="clave">Clave de administrador</label>
        <input class="form-control" type="password" id="clave" name="clave" autocomplete="current-password" required>
      </div>
      <button class="btn btn-primary" type="submit">Entrar</button>
      <a class="btn btn-outline-dark" href="index.php">Volver al inicio</a>
    </form>
    <?php pie(); exit;
}

function barra(?int $pct): string {
    if ($pct === null) { return 'Sin respuestas'; }
    return '<div class="d-flex align-items-center gap-2"><div class="calib-barra flex-grow-1" aria-hidden="true"><span style="width:' . $pct . '%"></span></div><strong>' . $pct . ' %</strong></div>';
}

/** Tabla de aciertos por grupo: $datos = [etiqueta => [aciertos, respuestas]]. */
function tabla_aciertos(string $caption, string $columna, array $datos): void { ?>
  <div class="table-responsive"><table class="table calib align-middle">
    <caption><?= e($caption) ?></caption>
    <thead><tr><th scope="col"><?= e($columna) ?></th><th scope="col">Respuestas</th><th scope="col">Aciertos</th><th scope="col">Porcentaje</th></tr></thead>
    <tbody>
    <?php foreach ($datos as $nombre => [$ok, $n]): ?>
      <tr><th scope="row"><?= e((string) $nombre) ?></th><td><?= $n ?></td><td><?= $n ? "$ok de $n" : '—' ?></td><td><?= barra(pct_a($ok, $n)) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
<?php }

$error_db = ''; $r = null; $banco = []; $todas = []; $filas = [];
$intentos_todos = ($_GET['intentos'] ?? '') === 'todos';   // por defecto, solo el primer intento de cada persona
try {
    $pdo = db();
    require_once __DIR__ . '/inc/banco.php';
    $total_items = items_por_test();
    $todas = dataset($pdo);
    $filas = $intentos_todos ? $todas : primer_intento($todas);
    $r = resumen($filas, $total_items);
    // Las evaluaciones terminadas y el cambio entre evaluaciones necesitan todos los intentos.
    $completo = resumen($todas, $total_items);
    foreach (['completos', 'evaluaciones'] as $k) { $r[$k] = $completo[$k]; }
    $banco = resumen_banco($pdo);
} catch (Throwable $ex) {
    error_log($ex->getMessage());
    $error_db = 'No se pudo leer la base de datos.';
}
$nombres_etq = ['ia' => 'Generado por IA', 'real' => 'Real'];

// El panel se muestra por secciones, una a la vez.
$secciones = ['resumen' => 'Resumen', 'confianza' => 'Confianza', 'items' => 'Dificultad por ítem',
              'utilidad' => 'Utilidad y modelo', 'apoyo' => 'Datos de apoyo', 'herramientas' => 'Herramientas'];
$s = (string) (is_string($_GET['s'] ?? null) ? $_GET['s'] : '');
if (!isset($secciones[$s])) { $s = 'resumen'; }
$enlace = fn(string $sec, bool $todos): string => 'admin.php?s=' . $sec . ($todos ? '&intentos=todos' : '');

cabecera('Panel del investigador'); ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
  <h1 class="h3 mb-0">Panel del investigador</h1>
  <form method="post" class="m-0">
    <input type="hidden" name="accion" value="salir"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <button class="btn btn-outline-dark" type="submit">Cerrar sesión</button>
  </form>
</div>

<nav class="menu-panel" aria-label="Secciones del panel">
<?php foreach ($secciones as $clave => $nombre): ?>
  <a href="<?= e($enlace($clave, $intentos_todos)) ?>"<?= $clave === $s ? ' aria-current="page"' : '' ?>><?= e($nombre) ?></a>
<?php endforeach; ?>
</nav>

<?php if ($s === 'herramientas'): /* se muestran aunque todavía no haya respuestas */ ?>
<section aria-labelledby="sec-revisar">
  <h2 class="seccion" id="sec-revisar">Revisión antes de publicar</h2>
  <p class="nota-ejemplo">Para comprobar que el contenido esté bien y no delate la respuesta.</p>
  <div class="row g-3">
  <?php tarjeta_panel('ojo', 'Ítems', 'Ver la lista completa del banco con sus archivos.',
      [['Ver ítems', 'items.php', false]]);
  tarjeta_panel('grafico', 'Análisis técnico', 'Comparar audios e imágenes para detectar pistas involuntarias.',
      [['Abrir análisis', 'admin_analisis.php', false]]);
  tarjeta_panel('lista', 'Participantes', 'Marcar las cuentas de prueba para que no cuenten en los resultados.',
      [['Ver participantes', 'admin_participantes.php', false]]);
  tarjeta_panel('ia', 'Pistas', 'Explicar qué delata cada imagen generada con IA.',
      [['Editar pistas', 'admin_pistas.php', false]]); ?>
  </div>
</section>

<section aria-labelledby="sec-datos">
  <h2 class="seccion" id="sec-datos">Descargar datos</h2>
  <p class="nota-ejemplo">Archivos .csv con datos anónimos.</p>
  <div class="row g-3">
  <?php tarjeta_panel('bajar', 'Respuestas', 'Una fila por respuesta. La versión para Excel usa el formato en español.',
      [['Descargar .csv', 'admin_csv.php?t=respuestas', false], ['Para Excel', 'admin_csv.php?t=respuestas&sep=pc', false]]);
  tarjeta_panel('lista', 'Ítems', 'La lista de ítems con su tipo y si son reales o de IA.',
      [['Descargar .csv', 'admin_csv.php?t=items', false]]); ?>
  </div>
</section>
<?php endif; ?>

<?php if ($error_db): ?><div class="alert alert-danger" role="alert"><?= e($error_db) ?></div>
<?php elseif ($s === 'herramientas'): ?>
<?php elseif ($r['respuestas'] === 0): ?><div class="alert alert-info" role="status">Aún no hay respuestas registradas.</div>
<?php else: ?>

<?php if ($s === 'resumen'): ?>
<div class="row g-3 mb-4">
  <div class="col-sm-6 col-lg-3"><div class="tarjeta-dato"><div class="valor"><?= $r['completos'] ?> / <?= $r['evaluaciones'] ?></div>Evaluaciones terminadas (<?= $r['participantes'] ?> participantes)</div></div>
  <div class="col-sm-6 col-lg-3"><div class="tarjeta-dato"><div class="valor"><?= $r['respuestas'] ?></div>Respuestas</div></div>
  <div class="col-sm-6 col-lg-3"><div class="tarjeta-dato"><div class="valor"><?= pct_a($r['ok'], $r['respuestas']) ?> %</div>Acierto global</div></div>
  <div class="col-sm-6 col-lg-3"><div class="tarjeta-dato"><div class="valor"><?= $r['seguro_n'] ? pct_a($r['seguro_mal'], $r['seguro_n']) . ' %' : '—' ?></div>Errores con confianza 4 o 5</div></div>
</div>
<?php endif; ?>
<?php if ($s !== 'utilidad'): ?>
<p class="nota-ejemplo">No se cuentan los <a href="admin_participantes.php">participantes de prueba</a>. <?php if ($intentos_todos): ?>Aciertos y tablas con <strong>todos los intentos</strong>. <a href="<?= e($enlace($s, false)) ?>">Ver solo el primero</a>.<?php else: ?>Aciertos y tablas solo con el <strong>primer intento</strong> de cada persona, porque después ya conoce respuestas. <a href="<?= e($enlace($s, true)) ?>">Ver todos los intentos</a>.<?php endif; ?></p>
<?php endif; ?>

<?php if ($s === 'resumen'): ?>
<h2 class="h4 mt-4">Aciertos por tipo de contenido</h2>
<?php tabla_aciertos('Porcentaje de aciertos según el tipo de contenido', 'Tipo', array_combine(array_map(fn($t) => $t === 'imagen' ? 'Imágenes' : 'Audios', array_keys($r['tipo'])), array_values($r['tipo']))); ?>
<h2 class="h4 mt-4">Sensibilidad y especificidad</h2>
<p>Sensibilidad: aciertos al detectar contenido generado por IA. Especificidad: aciertos al reconocer contenido real.</p>
<?php tabla_aciertos('Aciertos según lo que el contenido realmente era', 'Contenido real', array_combine(
    array_map(fn($k) => ($k === 'ia' ? 'Generado por IA (sensibilidad)' : 'Real (especificidad)'), array_keys($r['etiqueta'])), array_values($r['etiqueta']))); ?>

<?php elseif ($s === 'confianza'): ?>
<h2 class="h4 mt-4">Calibración de la confianza del grupo</h2>
<?php tabla_aciertos('Porcentaje de aciertos según el nivel de confianza', 'Confianza', array_combine(
    ['1 · Nada seguro', '2 · Poco seguro', '3 · Medianamente seguro', '4 · Bastante seguro', '5 · Totalmente seguro'], array_values($r['confianza']))); ?>

<?php elseif ($s === 'items'): ?>
<h2 class="h4 mt-4">Dificultad de cada ítem</h2>
<p>El índice de dificultad es la proporción de aciertos: cuanto más bajo, más difícil fue el ítem. Ordenados del más difícil al más fácil.</p>
<div class="table-responsive"><table class="table calib align-middle">
  <caption>Índice de dificultad por ítem</caption>
  <thead><tr><th scope="col">Ítem</th><th scope="col">Tipo</th><th scope="col">Real o IA</th><th scope="col">Respuestas</th><th scope="col">Aciertos</th></tr></thead>
  <tbody>
  <?php foreach ($r['items'] as $cod => $it): ?>
    <tr><th scope="row"><?= e($cod) ?></th><td><?= $it['tipo'] === 'imagen' ? 'Imagen' : 'Audio' ?> · <?= e($it['categoria']) ?></td><td><?= e($nombres_etq[$it['etiqueta']] ?? $it['etiqueta']) ?></td><td><?= $it['n'] ?></td><td><?= barra(pct_a($it['ok'], $it['n'])) ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>

<?php elseif ($s === 'utilidad'): ?>
<?php panel_utilidad_modelo($todas); ?>

<?php else: /* apoyo */ ?>
<?php panel_distincion($filas); ?>

<h2 class="h4 mt-4">Tiempos de respuesta</h2>
<p>
  Mediana: <strong><?= $r['mediana_s'] === null ? '—' : number_format($r['mediana_s'], 1, ',', '') . ' s' ?></strong>.
  Tiempos atípicos (menos de 0,5 s o más de 5 min, excluidos del gráfico): <strong><?= $r['atipicos'] ?></strong>.
</p>
<?php $max_t = max(1, ...array_values($r['tiempos'])); ?>
<div class="table-responsive"><table class="table calib align-middle">
  <caption>Cantidad de respuestas según el tiempo que tardaron</caption>
  <thead><tr><th scope="col">Tiempo</th><th scope="col">Respuestas</th></tr></thead>
  <tbody>
  <?php foreach ($r['tiempos'] as $rango => $n): ?>
    <tr><th scope="row"><?= e($rango) ?></th><td><div class="d-flex align-items-center gap-2"><div class="calib-barra flex-grow-1" aria-hidden="true"><span style="width:<?= (int) round($n / $max_t * 100) ?>%"></span></div><strong><?= $n ?></strong></div></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>

<h2 class="h4 mt-4">Aciertos por grupo de edad</h2>
<?php tabla_aciertos('Porcentaje de aciertos según el grupo de edad', 'Grupo de edad', $r['edad']); ?>

<h2 class="h4 mt-4">Comportamiento y perfil</h2>
<?php if ($r['reprod']) { tabla_aciertos('Aciertos en audios según las veces que se reprodujo', 'Reproducciones', $r['reprod']); } ?>
<?php if ($r['cambios']) { tabla_aciertos('Aciertos según si cambió de respuesta antes de confirmar', 'Cambios', $r['cambios']); } ?>
<?php tabla_aciertos('Aciertos según la familiaridad con la IA (1 = nada, 5 = mucho)', 'Familiaridad', $r['familiaridad']); ?>

<h2 class="h4 mt-4">Dispositivos</h2>
<div class="table-responsive"><table class="table calib align-middle">
  <caption>Participantes según el dispositivo que usaron</caption>
  <thead><tr><th scope="col">Dispositivo</th><th scope="col">Participantes</th></tr></thead>
  <tbody>
  <?php foreach ($r['dispositivos'] as $d => $n): ?>
    <tr><th scope="row"><?= e(['movil' => 'Celular', 'tablet' => 'Tableta', 'computadora' => 'Computadora'][$d] ?? $d) ?></th><td><?= $n ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>

<p class="nota-ejemplo">Con una muestra pequeña, estos porcentajes son descriptivos y no permiten generalizar.</p>
<?php endif;
pie();
