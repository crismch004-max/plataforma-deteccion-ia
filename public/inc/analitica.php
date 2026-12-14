<?php
// Conjunto de datos de una fila por respuesta y métricas descriptivas para el panel del investigador.
// Los cálculos se hacen en PHP sobre el conjunto de datos (unas 600 filas), así el SQL es simple y portable.

require_once __DIR__ . '/estadistica.php';

const COLUMNAS_DATASET = ['participante', 'grupo_edad', 'edad', 'nivel_educativo', 'familiaridad_ia', 'dispositivo', 'ancho_pantalla',
    'evaluacion', 'item', 'tipo', 'categoria', 'subtipo', 'etiqueta', 'herramienta', 'es_ia', 'orden', 'respuesta', 'eligio_ia', 'acierto',
    'confianza', 'tiempo_ms', 'tiempo_confianza_ms', 'reproducciones', 'cambios', 'terminada', 'utilidad', 'creado_en'];

/** Grupo de edad para comparar (18-29, 30-59, 60 o más). */
function grupo_edad(int $edad): string { return $edad < 30 ? '18-29' : ($edad < 60 ? '30-59' : '60+'); }

/** Una fila por respuesta. "evaluacion" es el número de intento de esa persona (1, 2, 3...). No incluye el alias de usuario.
 *  Los participantes marcados como de prueba quedan fuera, salvo que se pida incluirlos. */
function dataset(PDO $pdo, bool $con_prueba = false): array {
    $filtro = (!$con_prueba && hay_es_prueba($pdo)) ? 'WHERE NOT p.es_prueba' : '';
    $utilidad = hay_utilidad($pdo) ? 'ev.utilidad' : 'NULL';
    $sql = 'SELECT p.codigo AS participante, p.edad, p.nivel_educativo, p.familiaridad_ia, p.dispositivo, p.ancho_pantalla,
                   ev.intento AS evaluacion, r.evaluacion_id, i.codigo AS item, i.tipo, i.categoria, i.subtipo, i.etiqueta, i.herramienta,
                   r.orden, r.respuesta, r.acierto, r.confianza, r.tiempo_ms, r.tiempo_confianza_ms,
                   r.reproducciones, r.cambios, r.creado_en,
                   CASE WHEN ev.finalizada_en IS NULL THEN 0 ELSE 1 END AS terminada, ' . $utilidad . ' AS utilidad
            FROM respuestas r
            JOIN participantes p ON p.id = r.participante_id
            JOIN items i ON i.id = r.item_id
            LEFT JOIN (SELECT *, ROW_NUMBER() OVER (PARTITION BY usuario_id ORDER BY iniciada_en, id) AS intento FROM evaluaciones) ev
                   ON ev.id = r.evaluacion_id
            ' . $filtro . '
            ORDER BY p.id, ev.intento, r.orden, r.id';
    $filas = [];
    foreach ($pdo->query($sql) as $f) {
        $f['grupo_edad'] = grupo_edad((int) $f['edad']);
        $f['es_ia']     = $f['etiqueta'] === 'ia' ? 1 : 0;
        $f['eligio_ia'] = $f['respuesta'] === 'ia' ? 1 : 0;
        $f['acierto']   = $f['acierto'] ? 1 : 0;       // PostgreSQL devuelve booleano; en CSV va 1 o 0
        $filas[] = $f;
    }
    return $filas;
}

/** Solo el primer intento de cada persona: desde el segundo ya vio las respuestas correctas en su reporte. */
function primer_intento(array $filas): array {
    $min = [];
    foreach ($filas as $f) { $p = $f['participante']; $e = (int) ($f['evaluacion'] ?? 0); $min[$p] = isset($min[$p]) ? min($min[$p], $e) : $e; }
    return array_values(array_filter($filas, fn($f) => (int) ($f['evaluacion'] ?? 0) === $min[$f['participante']]));
}

function pct_a(int $ok, int $n): ?int { return $n > 0 ? (int) round($ok / $n * 100) : null; }

function mediana(array $v): ?float {
    if (!$v) { return null; }
    sort($v); $n = count($v); $m = intdiv($n, 2);
    return $n % 2 ? (float) $v[$m] : ($v[$m - 1] + $v[$m]) / 2;
}

/** Acumula [aciertos, respuestas] bajo una clave. */
function sumar(array &$acc, string $clave, int $acierto): void {
    if (!isset($acc[$clave])) { $acc[$clave] = [0, 0]; }
    $acc[$clave][0] += $acierto; $acc[$clave][1]++;
}

function resumen(array $filas, int $total_items): array {
    $r = ['respuestas' => count($filas), 'participantes' => 0, 'completos' => 0, 'ok' => 0,
          'tipo' => [], 'categoria' => [], 'etiqueta' => [], 'items' => [], 'confianza' => [1 => [0, 0], 2 => [0, 0], 3 => [0, 0], 4 => [0, 0], 5 => [0, 0]],
          'seguro_n' => 0, 'seguro_mal' => 0, 'tiempos' => [], 'atipicos' => 0, 'mediana_s' => null,
          'dispositivos' => [], 'familiaridad' => [], 'reprod' => [], 'cambios' => [], 'edad' => [], 'cambio_eval' => null];
    $por_part = []; $fin_eval = []; $disp = []; $segs = []; $por_eval = []; $acc_eval = [];
    $cortes = ['Menos de 2 s' => 2000, '2 a 5 s' => 5000, '5 a 10 s' => 10000, '10 a 20 s' => 20000, '20 a 60 s' => 60000, 'Más de 60 s' => PHP_INT_MAX];
    foreach (array_keys($cortes) as $k) { $r['tiempos'][$k] = 0; }

    foreach ($filas as $f) {
        $a = (int) $f['acierto']; $r['ok'] += $a;
        $por_part[$f['participante']] = ($por_part[$f['participante']] ?? 0) + 1;
        $ke = $f['participante'] . '|' . ($f['evaluacion'] ?? 0);               // evaluación (0 = respuestas anteriores al sistema de cuentas)
        $por_eval[$ke] = ($por_eval[$ke] ?? 0) + 1;
        $fin_eval[$ke] = ($f['evaluacion'] ?? null) === null ? null : !empty($f['terminada']);
        if (!isset($acc_eval[$f['participante']][(int) ($f['evaluacion'] ?? 0)])) { $acc_eval[$f['participante']][(int) ($f['evaluacion'] ?? 0)] = [0, 0]; }
        $acc_eval[$f['participante']][(int) ($f['evaluacion'] ?? 0)][0] += $a;
        $acc_eval[$f['participante']][(int) ($f['evaluacion'] ?? 0)][1]++;
        sumar($r['edad'], $f['grupo_edad'], $a);
        $disp[$f['participante']] = $f['dispositivo'] ?: 'Sin dato';
        sumar($r['tipo'], $f['tipo'], $a);
        sumar($r['categoria'], $f['tipo'] . ' · ' . $f['categoria'], $a);
        sumar($r['etiqueta'], $f['etiqueta'], $a);
        if (!isset($r['items'][$f['item']])) { $r['items'][$f['item']] = ['tipo' => $f['tipo'], 'etiqueta' => $f['etiqueta'], 'categoria' => $f['categoria'], 'ok' => 0, 'n' => 0]; }
        $r['items'][$f['item']]['ok'] += $a; $r['items'][$f['item']]['n']++;
        $c = (int) $f['confianza'];
        if ($c >= 1 && $c <= 5) {
            $r['confianza'][$c][0] += $a; $r['confianza'][$c][1]++;
            if ($c >= 4) { $r['seguro_n']++; if (!$a) { $r['seguro_mal']++; } }
        }
        sumar($r['familiaridad'], (string) $f['familiaridad_ia'], $a);
        if ($f['tiempo_ms'] !== null) {
            $t = (int) $f['tiempo_ms'];
            if ($t < 500 || $t > 300000) { $r['atipicos']++; }            // tiempos absurdos: menos de 0,5 s o más de 5 min
            else {
                $segs[] = $t / 1000;
                foreach ($cortes as $k => $max) { if ($t < $max) { $r['tiempos'][$k]++; break; } }
            }
        }
        if ($f['tipo'] === 'audio' && $f['reproducciones'] !== null) {
            sumar($r['reprod'], ((int) $f['reproducciones']) >= 2 ? '2 o más reproducciones' : '0 o 1 reproducción', $a);
        }
        if ($f['cambios'] !== null) {
            sumar($r['cambios'], ((int) $f['cambios']) >= 1 ? 'Cambió de respuesta' : 'No cambió de respuesta', $a);
        }
    }
    $r['participantes'] = count($por_part);
    foreach ($por_eval as $ke => $n) { if ($fin_eval[$ke] ?? ($total_items > 0 && $n >= $total_items)) { $r['completos']++; } }   // evaluaciones terminadas
    $r['evaluaciones'] = count($por_eval);
    // Cambio entre la primera y la última evaluación terminada, solo de quienes terminaron al menos dos.
    $pares = [];
    foreach ($acc_eval as $evals) {
        $ok = array_filter($evals, fn($v) => $total_items > 0 && $v[1] >= $total_items);
        if (count($ok) >= 2) { ksort($ok); $a1 = reset($ok); $a2 = end($ok); $pares[] = [$a1[0] / $a1[1] * 100, $a2[0] / $a2[1] * 100]; }
    }
    if ($pares) {
        $r['cambio_eval'] = ['n' => count($pares),
            'primera' => array_sum(array_column($pares, 0)) / count($pares),
            'ultima'  => array_sum(array_column($pares, 1)) / count($pares)];
    }
    ksort($r['edad']);
    foreach ($disp as $d) { $r['dispositivos'][$d] = ($r['dispositivos'][$d] ?? 0) + 1; }
    $r['mediana_s'] = mediana($segs);
    uasort($r['items'], fn($x, $y) => ($x['ok'] / max(1, $x['n'])) <=> ($y['ok'] / max(1, $y['n'])));   // más difíciles primero
    ksort($r['familiaridad']);
    return $r;
}
