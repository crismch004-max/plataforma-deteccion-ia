<?php
// Secciones del panel del investigador que usan barra() y tabla_aciertos() de admin.php.

/** Utilidad percibida (la primera respuesta de cada persona) y estado del modelo de riesgo. $todas: todos los intentos. */
function panel_utilidad_modelo(array $todas): void {
    $num = fn(?float $x, int $dec = 2): string => $x === null ? '—' : number_format($x, $dec, ',', '.'); ?>

<h2 class="h4 mt-4">Utilidad percibida de la retroalimentación</h2>
<?php
    $util = [];   // la primera respuesta de cada persona
    $ordenadas = $todas; usort($ordenadas, fn($a, $b) => (int) $a['evaluacion'] <=> (int) $b['evaluacion']);
    foreach ($ordenadas as $f) if (($f['utilidad'] ?? null) !== null) $util[$f['participante']] ??= (int) $f['utilidad'];
    if ($util): $conteo = array_count_values($util); $max = max($conteo); ?>
<p>Media: <strong><?= $num(array_sum($util) / count($util), 1) ?> de 5</strong>, con <?= count($util) ?> persona<?= count($util) === 1 ? '' : 's' ?>.</p>
<div class="table-responsive"><table class="table calib align-middle">
  <caption>«¿La retroalimentación te ayudó a reconocer señales de contenido manipulado?»</caption>
  <thead><tr><th scope="col">Respuesta</th><th scope="col">Personas</th></tr></thead>
  <tbody>
  <?php for ($v = 1; $v <= 5; $v++): $n = $conteo[$v] ?? 0; ?>
    <tr><th scope="row"><?= $v ?></th><td><div class="d-flex align-items-center gap-2"><div class="calib-barra flex-grow-1" aria-hidden="true"><span style="width:<?= (int) round($n / $max * 100) ?>%"></span></div><strong><?= $n ?></strong></div></td></tr>
  <?php endfor; ?>
  </tbody></table></div>
<?php else: ?><p class="nota-ejemplo">Todavía nadie ha respondido esta pregunta.</p><?php endif; ?>

<h2 class="h4 mt-4">Modelo de riesgo</h2>
<?php $m = modelo_riesgo(); if ($m): ?>
<p>Activo en los reportes. Entrenado el <?= e($m['fecha']) ?> con <?= (int) $m['n_respuestas'] ?> respuestas de <?= (int) $m['n_participantes'] ?> personas. AUC <?= $num($m['auc']) ?>, F1 <?= $num($m['f1']) ?>, exactitud <?= $num($m['exactitud']) ?> (validación por persona). Es exploratorio.</p>
<?php else: ?>
<p class="nota-ejemplo">Sin modelo activo: el reporte no muestra nivel de riesgo. Se activa al entrenarlo con datos reales (al menos 20 personas y AUC de 0,60 o más); ver herramientas/modelo/LEEME.md.</p>
<?php endif;
}

/** Capacidad de distinción (d′) y aciertos por subtipo: datos de apoyo para la discusión. */
function panel_distincion(array $filas): void {
    $sub = []; $etq = ['ia' => [0, 0], 'real' => [0, 0]];
    foreach ($filas as $f) {
        $a = (int) $f['acierto'];
        sumar($sub, $f['tipo'] === 'audio' ? 'Voces' : (['rostro' => 'Rostros', 'otro' => 'Otras imágenes'][$f['subtipo'] ?? ''] ?? 'Imágenes sin subtipo'), $a);
        $etq[$f['etiqueta']][0] += $a; $etq[$f['etiqueta']][1]++;
    }
    ksort($sub);
    $d = d_prima($etq['ia'][0], $etq['ia'][1], $etq['real'][0], $etq['real'][1]);
    $num = fn(?float $x, int $dec = 2): string => $x === null ? '—' : number_format($x, $dec, ',', '.'); ?>

<h2 class="h4 mt-4">Capacidad de distinción (d′)</h2>
<p>Separa la capacidad de la tendencia a responder siempre lo mismo. d′ = 0 equivale a adivinar. Criterio c negativo: se tiende a decir «IA»; positivo: a decir «real».</p>
<?php if ($d): ?><p>d′ del grupo: <strong><?= $num($d['d']) ?></strong> · criterio c: <strong><?= $num($d['c']) ?></strong>. <?= e(str_replace(['Tendiste', 'mostraste'], ['El grupo tendió', 'mostró'], texto_tendencia($d['c']))) ?></p><?php endif; ?>

<h2 class="h4 mt-4">Aciertos por subtipo</h2>
<?php tabla_aciertos('Porcentaje de aciertos según el subtipo de contenido', 'Subtipo', $sub);
}
