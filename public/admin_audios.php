<?php
// Análisis técnico EXPLORATORIO de los audios del banco (solo administrador).
// Los datos los genera herramientas/analizar_audios.py y se cargan con sql/migracion_p2.sql + cargar_analisis_audios.sql.
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/admin.php';

if (!admin_ok()) {
    http_response_code(403);
    cabecera('Acceso restringido'); ?>
    <h1 class="h3">Acceso restringido</h1>
    <p>Esta página es solo para el equipo investigador. <a href="admin.php">Entrar al panel</a></p>
    <?php pie(); exit;
}

$FORMATO = [
    'duracion_s' => ['Duración (s)', 1], 'bitrate_kbps' => ['Bitrate del archivo (kbps)', 0], 'canales' => ['Canales', 0],
    'frecuencia_muestreo_hz' => ['Frecuencia de muestreo (Hz)', 0], 'lufs_original' => ['Volumen original (LUFS)', 1], 'pico_original_db' => ['Pico original (dB)', 1],
];
$SENAL = [
    'f0_mediana_hz' => ['F0 mediana (Hz)', 0], 'f0_sd_hz' => ['F0 desviación (Hz)', 0], 'hnr_db' => ['Relación armónico-ruido (dB)', 1],
    'jitter_local' => ['Jitter local', 3], 'shimmer_local' => ['Shimmer local', 3], 'centroide_hz' => ['Centroide espectral (Hz)', 0],
    'rolloff99_hz' => ['Ancho de banda, rolloff 99 % (Hz)', 0], 'planitud_espectral_db' => ['Planitud espectral (dB)', 1],
    'proporcion_habla' => ['Proporción de habla', 2], 'pausas_n' => ['Pausas ≥ 0,2 s (n)', 0], 'nucleos_por_s_habla' => ['Núcleos silábicos / s de habla (aprox.)', 1],
];

function aa_vals(array $filas, string $col, string $et): array {
    $v = [];
    foreach ($filas as $f) { if ($f['etiqueta'] === $et && $f[$col] !== null) { $v[] = (float) $f[$col]; } }
    return $v;
}
function aa_med(array $v): ?float {
    if (!$v) return null; sort($v); $n = count($v);
    return $n % 2 ? $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
}
function aa_n(?float $x, int $dec): string { return $x === null ? '—' : number_format($x, $dec, ',', '.'); }
function aa_rango(array $v, int $dec): string {
    return $v ? aa_n(aa_med($v), $dec) . ' (' . aa_n(min($v), $dec) . ' – ' . aa_n(max($v), $dec) . ')' : '—';
}
/** Con un solo corte en el rasgo, cuántos audios quedarían bien clasificados (se elige con los mismos datos: exagera). */
function aa_mejor_corte(array $filas, string $col): ?array {
    $v = []; foreach ($filas as $f) { if ($f[$col] !== null) { $v[] = [(float) $f[$col], $f['etiqueta'] === 'real']; } }
    $u = array_values(array_unique(array_column($v, 0))); sort($u);
    $mejor = null;
    for ($i = 0; $i < count($u) - 1; $i++) {
        $t = ($u[$i] + $u[$i + 1]) / 2;
        foreach ([true, false] as $mayor_real) {
            $ok = 0; foreach ($v as [$x, $real]) { if ((($x > $t) === $mayor_real) === $real) { $ok++; } }
            if ($mejor === null || $ok > $mejor['ok']) { $mejor = ['ok' => $ok, 'n' => count($v), 'corte' => $t, 'mayor_real' => $mayor_real]; }
        }
    }
    return $mejor;
}
/** Tira de puntos: un punto por audio, círculo azul = IA, cuadrado naranja = real, línea negra = mediana. */
function aa_tira(array $filas, string $col, string $titulo, int $dec): string {
    $ia = aa_vals($filas, $col, 'ia'); $re = aa_vals($filas, $col, 'real');
    $todos = array_merge($ia, $re);
    if (!$todos) return '';
    $mn = min($todos); $mx = max($todos); if ($mx - $mn < 1e-9) { $mx = $mn + 1; }
    $y = fn(float $x): float => 118 - ($x - $mn) / ($mx - $mn) * 96;
    $s = '<svg viewBox="0 0 240 150" class="w-100" role="img" aria-label="' . e($titulo . ': mediana IA ' . aa_n(aa_med($ia), $dec) . ', mediana real ' . aa_n(aa_med($re), $dec)) . '">';
    $s .= '<line x1="10" y1="118" x2="230" y2="118" stroke="#999"/><line x1="10" y1="22" x2="230" y2="22" stroke="#ddd" stroke-dasharray="3 3"/>';
    $s .= '<text x="12" y="16" font-size="9" fill="#444">' . e(aa_n($mx, $dec)) . '</text><text x="12" y="130" font-size="9" fill="#444">' . e(aa_n($mn, $dec)) . '</text>';
    foreach ([['ia', $ia, 80, 'IA'], ['real', $re, 175, 'Real']] as [$et, $v, $cx, $nombre]) {
        $s .= '<text x="' . $cx . '" y="145" font-size="10" text-anchor="middle" fill="#222">' . $nombre . ' (n=' . count($v) . ')</text>';
        foreach ($v as $i => $x) {
            $px = $cx + (($i * 37) % 31) - 15; $py = $y($x);
            $s .= $et === 'ia' ? '<circle cx="' . $px . '" cy="' . round($py, 1) . '" r="4" fill="#1f6fb4" fill-opacity=".85"/>'
                               : '<rect x="' . ($px - 4) . '" y="' . round($py - 4, 1) . '" width="8" height="8" fill="#d9701b" fill-opacity=".85"/>';
        }
        if ($v) { $m = round($y(aa_med($v)), 1); $s .= '<line x1="' . ($cx - 26) . '" y1="' . $m . '" x2="' . ($cx + 26) . '" y2="' . $m . '" stroke="#000" stroke-width="1.6"/>'; }
    }
    return $s . '</svg>';
}

$filas = []; $error = '';
try {
    $filas = db()->query('SELECT i.codigo, i.etiqueta, a.* FROM item_audio_analisis a JOIN items i ON i.id = a.item_id ORDER BY i.codigo')->fetchAll();
} catch (Throwable $ex) {
    error_log('admin_audios: ' . $ex->getMessage());
    $error = 'Aún no existe la tabla del análisis. Ejecuta sql/migracion_p2.sql en la base de datos.';
}
$n_ia = count(array_filter($filas, fn($f) => $f['etiqueta'] === 'ia'));
$n_real = count($filas) - $n_ia;

cabecera('Análisis técnico de audios'); ?>
<h1 class="h3">Análisis técnico de audios</h1>
<p><a href="admin.php">← Volver al panel</a></p>

<?php if ($error): ?><div class="alert alert-warning" role="alert"><?= e($error) ?></div>
<?php elseif (!$filas): ?><div class="alert alert-info" role="status">Aún no hay análisis cargado. Ejecuta <code>python herramientas/analizar_audios.py</code> y carga <code>cargar_analisis_audios.sql</code> en la base de datos.</div>
<?php else: ?>
<div class="alert alert-secondary" role="note">
  <strong>Lectura exploratoria y descriptiva.</strong> Hay <?= $n_ia ?> audios generados con IA y <?= $n_real ?> reales, pocos para sacar conclusiones: las
  diferencias que se ven pueden deberse a quién habla, al micrófono o al formato del archivo, y no a que la voz sea real o sintética.
  Los archivos originales no se modificaron: el <em>formato</em> describe el original y los rasgos de la <em>señal</em> se midieron en una copia
  normalizada (mono, 44,1 kHz, volumen homogéneo).
</div>

<h2 class="h5 mt-4">Formato del archivo original</h2>
<div class="table-responsive"><table class="table table-sm align-middle">
  <caption>Mediana (mínimo – máximo) por grupo. "Corte simple": con un solo corte en ese rasgo, cuántos audios quedarían bien clasificados (el corte se elige con estos mismos audios, por lo que exagera)</caption>
  <thead><tr><th scope="col">Rasgo</th><th scope="col">IA</th><th scope="col">Real</th><th scope="col">Corte simple</th></tr></thead><tbody>
  <?php foreach ($FORMATO as $col => [$tit, $dec]): $c = aa_mejor_corte($filas, $col); ?>
    <tr><th scope="row" class="fw-normal"><?= e($tit) ?></th>
      <td><?= e(aa_rango(aa_vals($filas, $col, 'ia'), $dec)) ?></td><td><?= e(aa_rango(aa_vals($filas, $col, 'real'), $dec)) ?></td>
      <td><?= $c ? e($c['ok'] . ' de ' . $c['n'] . ' (' . round($c['ok'] / $c['n'] * 100) . ' %), corte en ' . aa_n($c['corte'], $dec) . ', mayor = ' . ($c['mayor_real'] ? 'real' : 'IA')) : '—' ?></td></tr>
  <?php endforeach; ?></tbody></table></div>
<?php
$opus = count(array_filter($filas, fn($f) => $f['codec'] === 'opus'));
$opus_ia = count(array_filter($filas, fn($f) => $f['codec'] === 'opus' && $f['etiqueta'] === 'ia'));
$max_ia = max([0] + aa_vals($filas, 'duracion_s', 'ia'));
$largos = count(array_filter($filas, fn($f) => (float) $f['duracion_s'] > $max_ia && $f['etiqueta'] === 'real'));
?>
<p class="small">Códec Opus: <?= $opus ?> audios, <?= $opus_ia ?> de ellos generados con IA. Audios más largos que el más largo de los generados (<?= e(aa_n($max_ia, 1)) ?> s): <?= $largos ?>, todos reales.
   Cuando una diferencia de formato separa bien los grupos, conviene igualarla al agregar audios nuevos antes de interpretar la voz.</p>

<h2 class="h5 mt-4">Rasgos de la señal (copias normalizadas)</h2>
<div class="table-responsive"><table class="table table-sm align-middle">
  <caption>Mediana (mínimo – máximo) por grupo</caption>
  <thead><tr><th scope="col">Rasgo</th><th scope="col">IA</th><th scope="col">Real</th></tr></thead><tbody>
  <?php foreach ($SENAL as $col => [$tit, $dec]): ?>
    <tr><th scope="row" class="fw-normal"><?= e($tit) ?></th><td><?= e(aa_rango(aa_vals($filas, $col, 'ia'), $dec)) ?></td><td><?= e(aa_rango(aa_vals($filas, $col, 'real'), $dec)) ?></td></tr>
  <?php endforeach; ?></tbody></table></div>
<p class="small">F0, relación armónico-ruido, jitter y shimmer dependen sobre todo de quién habla y de cómo se grabó. El ritmo se estima con picos de intensidad con voz y es aproximado.</p>

<h2 class="h5 mt-4">Cada punto es un audio</h2>
<p class="small mb-2"><span aria-hidden="true" style="color:#1f6fb4">●</span> círculo azul = IA &nbsp; <span aria-hidden="true" style="color:#d9701b">■</span> cuadrado naranja = real &nbsp; línea negra = mediana del grupo. Si un grupo tiene dos conjuntos, la mediana puede quedar entre ambos. Los mismos datos están en las tablas.</p>
<div class="row g-3">
  <?php foreach ($FORMATO + $SENAL as $col => [$tit, $dec]): if ($col === 'canales' || $col === 'frecuencia_muestreo_hz') continue; ?>
    <div class="col-sm-6 col-lg-4"><div class="border rounded p-2 h-100"><div class="small fw-semibold"><?= e($tit) ?></div><?= aa_tira($filas, $col, $tit, $dec) ?></div></div>
  <?php endforeach; ?>
</div>

<h2 class="h5 mt-4">Detalle por audio</h2>
<div class="table-responsive"><table class="table table-sm table-striped align-middle">
  <caption>Un audio por fila</caption>
  <thead><tr><th scope="col">Código</th><th scope="col">Etiqueta</th><th scope="col">Códec</th><th scope="col">Canales</th><th scope="col">Hz</th><th scope="col">kbps</th><th scope="col">Duración (s)</th><th scope="col">LUFS</th><th scope="col">F0 mediana</th><th scope="col">HNR (dB)</th><th scope="col">Centroide (Hz)</th><th scope="col">Pausas</th><th scope="col">Ritmo</th></tr></thead><tbody>
  <?php foreach ($filas as $f): ?>
    <tr><th scope="row"><?= e($f['codigo']) ?></th><td><?= $f['etiqueta'] === 'ia' ? 'IA' : 'Real' ?></td><td><?= e((string) $f['codec']) ?></td><td><?= (int) $f['canales'] ?></td>
      <td><?= (int) $f['frecuencia_muestreo_hz'] ?></td><td><?= e(aa_n($f['bitrate_kbps'] === null ? null : (float) $f['bitrate_kbps'], 0)) ?></td>
      <td><?= e(aa_n((float) $f['duracion_s'], 1)) ?></td><td><?= e(aa_n($f['lufs_original'] === null ? null : (float) $f['lufs_original'], 1)) ?></td>
      <td><?= e(aa_n($f['f0_mediana_hz'] === null ? null : (float) $f['f0_mediana_hz'], 0)) ?></td><td><?= e(aa_n($f['hnr_db'] === null ? null : (float) $f['hnr_db'], 1)) ?></td>
      <td><?= e(aa_n($f['centroide_hz'] === null ? null : (float) $f['centroide_hz'], 0)) ?></td><td><?= (int) $f['pausas_n'] ?></td>
      <td><?= e(aa_n($f['nucleos_por_s_habla'] === null ? null : (float) $f['nucleos_por_s_habla'], 1)) ?></td></tr>
  <?php endforeach; ?></tbody></table></div>
<?php endif; ?>
<?php pie();
