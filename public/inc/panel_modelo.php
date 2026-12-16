<?php
// Apartado «Modelo de riesgo» del panel. Todo sale de la base de datos (vistas de sql/modelo_riesgo.sql);
// las métricas las carga herramientas/modelo/modelo_a_neon.py a partir de las respuestas reales.

function modelo_leer(PDO $pdo): ?array {
    try {
        $estado = $pdo->query('SELECT * FROM v_modelo_estado')->fetch(PDO::FETCH_ASSOC);
        $datos = [
            'estado'      => $estado,
            'suficiencia' => $pdo->query('SELECT * FROM v_modelo_suficiencia')->fetch(PDO::FETCH_ASSOC),
            'criterios'   => $pdo->query('SELECT * FROM v_modelo_criterios ORDER BY orden')->fetchAll(PDO::FETCH_ASSOC),
            'metricas'    => [], 'calibracion' => [], 'factores' => [], 'personas' => null,
        ];
        // Las métricas solo se muestran si el modelo cumple todos los criterios obligatorios.
        if (in_array($estado['estado'], ['PRELIMINAR', 'VÁLIDO (EXPLORATORIO)'], true)) {
            $datos['metricas'] = $pdo->query('SELECT * FROM v_modelo_metricas')->fetchAll(PDO::FETCH_ASSOC);
            $datos['calibracion'] = $pdo->query('SELECT * FROM v_modelo_calibracion ORDER BY tramo')->fetchAll(PDO::FETCH_ASSOC);
            $datos['factores'] = $pdo->query('SELECT c.variable, c.coeficiente, c.ic_inf, c.ic_sup
                FROM modelo_coeficientes c JOIN v_modelo_ultima u ON u.id = c.evaluacion_modelo_id
                ORDER BY abs(c.coeficiente) DESC')->fetchAll(PDO::FETCH_ASSOC);
            $datos['personas'] = $pdo->query('SELECT count(*) AS n, corr(riesgo_previsto, error_real) AS correlacion
                FROM v_modelo_personas')->fetch(PDO::FETCH_ASSOC);
        }
        return $datos;
    } catch (PDOException $ex) {
        error_log('panel modelo: ' . $ex->getMessage());
        return null;
    }
}

/** 'contenido=voz' -> 'Contenido: voz' */
function modelo_nombre_variable(string $v): string {
    $nombres = ['edad' => 'Edad', 'familiaridad_ia' => 'Familiaridad con la IA', 'es_ia' => 'El contenido era de IA',
                'confianza' => 'Seguridad declarada', 'log_tiempo' => 'Tiempo de respuesta', 'reproducciones' => 'Reproducciones del audio',
                'cambios' => 'Cambios de opción', 'contenido' => 'Contenido', 'dispositivo' => 'Dispositivo', 'nivel_educativo' => 'Nivel educativo'];
    [$base, $valor] = array_pad(explode('=', $v, 2), 2, null);
    return ($nombres[$base] ?? $base) . ($valor !== null ? ': ' . $valor : '');
}

function panel_modelo_riesgo(): void {
    $num = fn($x, int $dec = 2): string => $x === null ? '—' : number_format((float) $x, $dec, ',', '.');
    $pct = fn($x): string => $x === null ? '—' : number_format(100 * (float) $x, 0, ',', '.') . ' %';
    echo '<h2 class="h4 mt-4">Modelo de riesgo</h2>';
    try { $d = modelo_leer(db()); } catch (Throwable $ex) { error_log($ex->getMessage()); $d = null; }
    if (!$d) {
        echo '<p class="nota-ejemplo">Falta preparar la base de datos: ejecuta <code>sql/modelo_riesgo.sql</code> en el SQL Editor de Neon.</p>';
        return;
    }
    $e = $d['estado']; $s = $d['suficiencia'];
    $mensajes = [
        'SIN DATOS SUFICIENTES' => ['secondary', 'Todavía no hay personas suficientes para evaluar el modelo. No se muestran resultados.'],
        'PENDIENTE DE EVALUAR'  => ['info', 'Ya hay 20 personas o más. Falta ejecutar herramientas/modelo/modelo_a_neon.py y cargar el resultado en Neon.'],
        'NO CONFIABLE'          => ['warning', 'El modelo no cumple los criterios obligatorios. Sus resultados no se muestran porque no son confiables.'],
        'PRELIMINAR'            => ['info', 'Cumple los criterios obligatorios, pero no todos los recomendados. Interpretar con cautela y declarar sus límites.'],
        'VÁLIDO (EXPLORATORIO)' => ['success', 'Cumple todos los criterios. Sigue siendo exploratorio: no permite generalizar a toda la población.'],
    ];
    [$clase, $texto] = $mensajes[$e['estado']] ?? ['secondary', ''];
    ?>
<div class="alert alert-<?= $clase ?>" role="status"><strong><?= e($e['estado']) ?>.</strong> <?= e($texto) ?></div>

<div class="table-responsive"><table class="table calib align-middle">
  <caption>Datos reales disponibles hoy (primer intento, sin cuentas de prueba)</caption>
  <thead><tr><th scope="col">Participantes</th><th scope="col">Respuestas</th><th scope="col">Aciertos</th><th scope="col">Errores</th><th scope="col">Faltan para 20</th><th scope="col">Faltan para 50</th></tr></thead>
  <tbody><tr><td><?= (int) $s['participantes'] ?></td><td><?= (int) $s['respuestas'] ?></td><td><?= (int) $s['aciertos'] ?></td><td><?= (int) $s['errores'] ?></td><td><?= (int) $s['faltan_para_minimo'] ?></td><td><?= (int) $s['faltan_para_recomendado'] ?></td></tr></tbody>
</table></div>
<?php if ($e['ultima_evaluacion'] !== null): ?>
<p class="nota-ejemplo">Última evaluación del modelo: <?= e(substr((string) $e['ultima_evaluacion'], 0, 10)) ?>. Participantes nuevos desde entonces: <?= (int) $e['participantes_nuevos'] ?>.</p>
<?php endif; ?>

<?php if ($d['criterios']): ?>
<h3 class="h5 mt-4">Criterios de validez</h3>
<div class="table-responsive"><table class="table calib align-middle">
  <caption>Criterios obligatorios y recomendados</caption>
  <thead><tr><th scope="col">Nivel</th><th scope="col">Criterio</th><th scope="col">Valor</th><th scope="col">Mínimo</th><th scope="col">¿Cumple?</th></tr></thead>
  <tbody>
  <?php foreach ($d['criterios'] as $c): $ok = filter_var($c['cumple'], FILTER_VALIDATE_BOOLEAN); ?>
    <tr><td><?= e($c['nivel']) ?></td><th scope="row" class="fw-normal"><?= e($c['criterio']) ?></th><td><?= e(str_replace('.', ',', (string) $c['valor'])) ?></td><td><?= e(str_replace('.', ',', (string) $c['minimo'])) ?></td><td><span class="badge text-bg-<?= $ok ? 'success' : 'danger' ?>"><?= $ok ? 'Sí' : 'No' ?></span></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
<?php endif; ?>

<?php if ($d['metricas']): ?>
<h3 class="h5 mt-4">Rendimiento (predicciones sobre personas que el modelo no vio)</h3>
<div class="table-responsive"><table class="table calib align-middle">
  <caption>Modelo completo frente a predecir solo con la seguridad declarada</caption>
  <thead><tr><th scope="col">Modelo</th><th scope="col">AUC</th><th scope="col">Brier</th><th scope="col">Brier sin modelo</th><th scope="col">Exactitud</th><th scope="col">Exactitud sin modelo</th><th scope="col">Errores detectados</th><th scope="col">Falsas alarmas</th></tr></thead>
  <tbody>
  <?php foreach ($d['metricas'] as $m): $errores = $m['error_detectado'] + $m['error_no_detectado']; ?>
    <tr><th scope="row"><?= e($m['modelo']) ?></th><td><?= $num($m['auc']) ?></td><td><?= $num($m['brier'], 3) ?></td><td><?= $num($m['brier_sin_modelo'], 3) ?></td><td><?= $pct($m['exactitud']) ?></td><td><?= $pct($m['exactitud_sin_modelo']) ?></td><td><?= (int) $m['error_detectado'] ?> de <?= (int) $errores ?></td><td><?= (int) $m['falsa_alarma'] ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>

<h3 class="h5 mt-4">Calibración</h3>
<div class="table-responsive"><table class="table calib align-middle">
  <caption>Cuando el modelo prevé cierta probabilidad de acierto, ¿cuánto se acierta en realidad?</caption>
  <thead><tr><th scope="col">Tramo previsto</th><th scope="col">Respuestas</th><th scope="col">Previsto</th><th scope="col">Real</th></tr></thead>
  <tbody>
  <?php foreach ($d['calibracion'] as $c): ?>
    <tr><th scope="row"><?= ($c['tramo'] - 1) * 20 ?> a <?= $c['tramo'] * 20 ?> %</th><td><?= (int) $c['respuestas'] ?></td><td><?= $pct($c['previsto']) ?></td><td><?= $pct($c['observado']) ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>

<h3 class="h5 mt-4">Factores asociados con acertar</h3>
<p>Peso positivo: más probable acertar. Es «claro» cuando el intervalo del 95 % no cruza el cero. Indica asociación, no causa.</p>
<div class="table-responsive"><table class="table calib align-middle">
  <caption>Coeficientes de la regresión logística</caption>
  <thead><tr><th scope="col">Variable</th><th scope="col">Peso</th><th scope="col">Intervalo 95 %</th><th scope="col">¿Claro?</th></tr></thead>
  <tbody>
  <?php foreach ($d['factores'] as $f): $claro = $f['ic_inf'] > 0 || $f['ic_sup'] < 0; ?>
    <tr><th scope="row" class="fw-normal"><?= e(modelo_nombre_variable($f['variable'])) ?></th><td><?= $num($f['coeficiente']) ?></td><td><?= $num($f['ic_inf']) ?> a <?= $num($f['ic_sup']) ?></td><td><?= $claro ? '<strong>Sí</strong>' : 'No' ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>

<p>Por persona, la correlación entre el riesgo previsto y su proporción real de errores es <strong><?= $num($d['personas']['correlacion']) ?></strong> (<?= (int) $d['personas']['n'] ?> personas). Mientras sea baja, no conviene mostrar un nivel de riesgo individual.</p>
<?php endif; ?>

<?php $json = modelo_riesgo(); ?>
<p class="nota-ejemplo">Nivel de riesgo en el reporte de cada participante: <strong><?= $json ? 'activado' : 'desactivado' ?></strong><?= $json ? ' (archivo modelo_riesgo.json del ' . e((string) $json['fecha']) . ')' : '' ?>.</p>
<?php
}
