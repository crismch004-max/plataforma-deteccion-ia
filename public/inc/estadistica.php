<?php
// Cálculos de la fase 4: teoría de detección de señales (d′), umbral de cambio según el error estándar, puntaje esperado
// por la dificultad de los ítems, consistencia entre mitades y nivel de riesgo con el modelo exportado desde Python.

/** ¿Existe la columna? Si no, se intenta crear (también está en sql/migracion_fase4.sql). No usar dentro de una transacción. */
function columna_disponible(PDO $pdo, string $tabla, string $columna, string $definicion): bool {
    static $hay = [];
    $clave = "$tabla.$columna";
    if (isset($hay[$clave])) return $hay[$clave];
    $probar = function () use ($pdo, $tabla, $columna): bool {
        try { return $pdo->query("SELECT $columna FROM $tabla LIMIT 1") !== false; } catch (PDOException $ex) { return false; }
    };
    if ($probar()) return $hay[$clave] = true;
    try { $pdo->exec("ALTER TABLE $tabla ADD COLUMN $columna $definicion"); }
    catch (PDOException $ex) { error_log('columna_disponible: ' . $ex->getMessage()); }
    return $hay[$clave] = $probar();
}
function hay_es_prueba(PDO $pdo): bool { return columna_disponible($pdo, 'participantes', 'es_prueba', 'BOOLEAN NOT NULL DEFAULT FALSE'); }
function hay_utilidad(PDO $pdo): bool { return columna_disponible($pdo, 'evaluaciones', 'utilidad', 'SMALLINT'); }

/** Inversa de la normal estándar (aproximación de Acklam), para 0 < p < 1. */
function z_inversa(float $p): float {
    $a = [-3.969683028665376e+01, 2.209460984245205e+02, -2.759285104469687e+02, 1.383577518672690e+02, -3.066479806614716e+01, 2.506628277459239e+00];
    $b = [-5.447609879822406e+01, 1.615858368580409e+02, -1.556989798598866e+02, 6.680131188771972e+01, -1.328068155288572e+01];
    $c = [-7.784894002430293e-03, -3.223964580411365e-01, -2.400758277161838e+00, -2.549732539343734e+00, 4.374664141464968e+00, 2.938163982698783e+00];
    $d = [7.784695709041462e-03, 3.224671290700398e-01, 2.445134137142996e+00, 3.754408661907416e+00];
    $cola = fn(float $q): float => ((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5]) / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1);
    if ($p < 0.02425) return $cola(sqrt(-2 * log($p)));
    if ($p > 0.97575) return -$cola(sqrt(-2 * log(1 - $p)));
    $q = $p - 0.5; $r = $q * $q;
    return ((((($a[0] * $r + $a[1]) * $r + $a[2]) * $r + $a[3]) * $r + $a[4]) * $r + $a[5]) * $q / ((((($b[0] * $r + $b[1]) * $r + $b[2]) * $r + $b[3]) * $r + $b[4]) * $r + 1);
}

/**
 * d′ (capacidad para distinguir) y c (tendencia a responder), con la corrección (x + 0,5) / (n + 1) para evitar 0 y 1.
 * $okIa de $nIa: contenidos de IA detectados. $okReal de $nReal: contenidos reales reconocidos.
 * d′ = 0 es adivinar. c < 0: tiende a decir «IA»; c > 0: tiende a decir «real».
 */
function d_prima(int $okIa, int $nIa, int $okReal, int $nReal): ?array {
    if ($nIa < 1 || $nReal < 1) return null;
    $h = ($okIa + 0.5) / ($nIa + 1);
    $f = ($nReal - $okReal + 0.5) / ($nReal + 1);
    return ['d' => z_inversa($h) - z_inversa($f), 'c' => -(z_inversa($h) + z_inversa($f)) / 2];
}

function texto_tendencia(float $c): string {
    if ($c <= -0.25) return 'Tendiste a responder «generado con IA».';
    if ($c >= 0.25) return 'Tendiste a responder «real».';
    return 'No mostraste una preferencia clara por «real» o «IA».';
}

/** Diferencia mínima (en puntos) entre dos porcentajes para no atribuirla al azar: 1,96 × error estándar con p = 0,5. */
function umbral_cambio(int $n1 = 20, int $n2 = 20): float {
    if ($n1 < 1 || $n2 < 1) return 100.0;
    return 196 * sqrt(0.25 * (1 / $n1 + 1 / $n2));
}

function correlacion(array $x, array $y): ?float {
    $n = count($x);
    if ($n < 2) return null;
    $mx = array_sum($x) / $n; $my = array_sum($y) / $n; $sxy = $sxx = $syy = 0.0;
    foreach ($x as $i => $v) { $sxy += ($v - $mx) * ($y[$i] - $my); $sxx += ($v - $mx) ** 2; $syy += ($y[$i] - $my) ** 2; }
    return ($sxx > 0 && $syy > 0) ? $sxy / sqrt($sxx * $syy) : null;
}

/**
 * Consistencia entre mitades: en cada evaluación completa se comparan los ítems impares con los pares y se aplica
 * Spearman-Brown. $filas: conjunto de datos (una fila por respuesta, un solo intento por persona).
 */
function consistencia_mitades(array $filas, int $total_items): array {
    $ev = [];
    foreach ($filas as $f) {
        if ($f['orden'] === null) continue;
        $m = (int) $f['orden'] % 2;
        $ev[$f['participante']][$m][] = (int) $f['acierto'];
    }
    $x = $y = [];
    foreach ($ev as $mitades) {
        if (count($mitades[0] ?? []) + count($mitades[1] ?? []) < $total_items || empty($mitades[0]) || empty($mitades[1])) continue;
        $x[] = array_sum($mitades[1]) / count($mitades[1]);
        $y[] = array_sum($mitades[0]) / count($mitades[0]);
    }
    $r = correlacion($x, $y);
    return ['n' => count($x), 'r' => $r, 'sb' => ($r === null || $r <= -1) ? null : 2 * $r / (1 + $r)];
}

/**
 * Aciertos que cabría esperar en esos mismos ítems según lo que acertaron OTRAS personas.
 * Solo se usan ítems con al menos $min respuestas, y solo se informa si cubren 3 de cada 4.
 */
function puntaje_esperado(array $filas, array $propias, string $codigo, int $min = 10): ?array {
    $items = [];
    foreach ($filas as $f) {
        if ($f['participante'] === $codigo) continue;
        $items[$f['item']] ??= [0, 0];
        $items[$f['item']][0] += (int) $f['acierto']; $items[$f['item']][1]++;
    }
    $esperado = 0.0; $n = 0; $ok = 0;
    foreach ($propias as $p) {
        [$a, $t] = $items[$p['item']] ?? [0, 0];
        if ($t < $min) continue;
        $esperado += $a / $t; $n++; $ok += (int) $p['acierto'];
    }
    return ($n > 0 && $n >= 0.75 * count($propias)) ? ['esperado' => $esperado, 'aciertos' => $ok, 'items' => $n] : null;
}

// ---------------------------------------------------------------- nivel de riesgo (modelo de herramientas/modelo/)

/** El modelo exportado, solo si es utilizable: entrenado con datos reales, suficientes personas y mejor que el azar. */
function modelo_riesgo(?string $ruta = null): ?array {
    $ruta ??= __DIR__ . '/modelo_riesgo.json';
    if (!is_file($ruta)) return null;
    $m = json_decode((string) file_get_contents($ruta), true);
    if (!is_array($m) || ($m['datos'] ?? '') !== 'reales' || ($m['auc'] ?? 0) < 0.60 || ($m['n_participantes'] ?? 0) < 20
        || !isset($m['intercepto'], $m['numericas'], $m['categoricas'], $m['cortes'])) return null;
    return $m;
}

/** Los mismos valores que calcula herramientas/modelo/modelo.py a partir de una fila del conjunto de datos. */
function variables_modelo(array $f): array {
    $t = $f['tiempo_ms'] === null ? null : log(min(max((int) $f['tiempo_ms'], 500), 300000) / 1000);
    $num = fn($v): ?float => ($v === null || $v === '') ? null : (float) $v;
    return [
        'numericas' => ['edad' => $num($f['edad']), 'familiaridad_ia' => $num($f['familiaridad_ia']), 'es_ia' => $num($f['es_ia']),
                        'confianza' => $num($f['confianza']), 'log_tiempo' => $t, 'reproducciones' => $num($f['reproducciones']), 'cambios' => $num($f['cambios'])],
        'categoricas' => ['contenido' => $f['tipo'] === 'audio' ? 'voz' : (($f['subtipo'] ?? '') === 'rostro' ? 'rostro' : 'otro'),
                          'dispositivo' => (string) ($f['dispositivo'] ?: 'sin dato'), 'nivel_educativo' => (string) $f['nivel_educativo']],
    ];
}

/** Probabilidad de acertar una respuesta según la regresión logística exportada. */
function probabilidad_acierto(array $m, array $f): float {
    $v = variables_modelo($f); $z = (float) $m['intercepto'];
    foreach ($m['numericas'] as $k => $p) {
        $x = $v['numericas'][$k] ?? $p['mediana'];
        $z += $p['coef'] * ($x - $p['media']) / ($p['desv'] ?: 1);
    }
    foreach ($m['categoricas'] as $k => $coefs) $z += $coefs[$v['categoricas'][$k] ?? ''] ?? 0;
    return 1 / (1 + exp(-$z));
}

/** ['error' => probabilidad media de equivocarse, 'nivel' => bajo|medio|alto] para las respuestas de una evaluación. */
function nivel_riesgo(array $m, array $filas): ?array {
    if (!$filas) return null;
    $e = 0.0;
    foreach ($filas as $f) $e += 1 - probabilidad_acierto($m, $f);
    $e /= count($filas);
    return ['error' => $e, 'nivel' => $e <= $m['cortes'][0] ? 'bajo' : ($e <= $m['cortes'][1] ? 'medio' : 'alto')];
}
