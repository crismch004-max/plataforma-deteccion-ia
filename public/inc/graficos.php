<?php
function grafico_evolucion(array $evals, int $max = 12): string {
    $evals = array_slice($evals, -$max);
    $n = count($evals);
    if ($n === 0) return '';
    $W = 640; $H = 280; $izq = 52; $der = 24; $sup = 22; $inf = 40;
    $ancho = $W - $izq - $der; $alto = $H - $sup - $inf;
    $x = fn(int $i) => $n === 1 ? $izq + $ancho / 2 : $izq + $ancho * $i / ($n - 1);
    $y = fn(float $p) => $sup + $alto * (1 - $p / 100);
    $series = [
        'pct' => ['clase' => 'serie-total', 'nombre' => 'Total'],
        'pct_imagen' => ['clase' => 'serie-imagen', 'nombre' => 'Imágenes'],
        'pct_audio' => ['clase' => 'serie-audio', 'nombre' => 'Audios'],
    ];
    $s = '<svg class="evo" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-labelledby="evo-titulo">';
    $s .= '<title id="evo-titulo">Evolución del porcentaje de aciertos en tus evaluaciones</title>';
    foreach ([0, 25, 50, 75, 100] as $g) {
        $s .= '<line class="evo-grilla" x1="' . $izq . '" x2="' . ($W - $der) . '" y1="' . $y($g) . '" y2="' . $y($g) . '"/>';
        $s .= '<text class="evo-eje" x="' . ($izq - 8) . '" y="' . ($y($g) + 4) . '" text-anchor="end">' . $g . ' %</text>';
    }
    foreach ($evals as $i => $ev) {
        $s .= '<text class="evo-eje" x="' . round($x($i), 1) . '" y="' . ($H - 16) . '" text-anchor="middle">Eval. ' . (int) $ev['num'] . '</text>';
    }
    foreach (array_reverse($series, true) as $campo => $def) {
        $pts = [];
        foreach ($evals as $i => $ev) { $pts[] = round($x($i), 1) . ',' . round($y((float) $ev[$campo]), 1); }
        if ($n > 1) { $s .= '<polyline class="evo-linea ' . $def['clase'] . '" points="' . implode(' ', $pts) . '"/>'; }
        foreach ($evals as $i => $ev) {
            $s .= '<circle class="evo-punto ' . $def['clase'] . '" cx="' . round($x($i), 1) . '" cy="' . round($y((float) $ev[$campo]), 1) . '" r="' . ($campo === 'pct' ? 5 : 3.5) . '"><title>' . htmlspecialchars($def['nombre'] . ', evaluación ' . $ev['num'] . ': ' . $ev[$campo] . ' %', ENT_QUOTES, 'UTF-8') . '</title></circle>';
        }
    }
    foreach ($evals as $i => $ev) {
        $s .= '<text class="evo-valor" x="' . round($x($i), 1) . '" y="' . round($y((float) $ev['pct']) - 11, 1) . '" text-anchor="middle">' . $ev['pct'] . ' %</text>';
    }
    return $s . '</svg>';
}
