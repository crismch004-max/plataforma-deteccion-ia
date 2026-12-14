<?php
require_once __DIR__ . '/banco.php';
require_once __DIR__ . '/estadistica.php';

const ZONA_HORARIA = 'America/Guayaquil';

function fecha_local(string $ts): DateTimeImmutable {
    return (new DateTimeImmutable($ts))->setTimezone(new DateTimeZone(ZONA_HORARIA));
}

function fecha_larga(DateTimeImmutable $d): string {
    $meses = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    return (int) $d->format('j') . ' de ' . $meses[(int) $d->format('n') - 1] . ' de ' . $d->format('Y');
}

function fecha_corta(DateTimeImmutable $d): string {
    $meses = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
    return (int) $d->format('j') . ' ' . $meses[(int) $d->format('n') - 1];
}

function porcentaje(int $ok, int $n): int {
    return $n ? (int) round($ok / $n * 100) : 0;
}

function evaluacion_activa(PDO $pdo, int $usuario_id): ?int {
    $st = $pdo->prepare('SELECT id FROM evaluaciones WHERE usuario_id = ? AND finalizada_en IS NULL');
    $st->execute([$usuario_id]);
    $id = $st->fetchColumn();
    return $id === false ? null : (int) $id;
}

function obtener_o_crear_evaluacion(PDO $pdo, int $usuario_id, int $participante_id): int {
    if ($id = evaluacion_activa($pdo, $usuario_id)) return $id;
    sincronizar_banco_auto($pdo);   // incorpora los archivos nuevos de public/items/ antes de armar el test
    $st = $pdo->prepare('INSERT INTO evaluaciones (usuario_id, participante_id) VALUES (?, ?)
                         ON CONFLICT (usuario_id) WHERE finalizada_en IS NULL DO NOTHING RETURNING id');
    $st->execute([$usuario_id, $participante_id]);
    $id = $st->fetchColumn();
    if ($id === false) return (int) evaluacion_activa($pdo, $usuario_id);
    crear_plan_evaluacion($pdo, (int) $id);
    return (int) $id;
}

function finalizar_evaluacion(PDO $pdo, int $evaluacion_id): void {
    $pdo->prepare('UPDATE evaluaciones e SET
            finalizada_en = now(), total = s.total, aciertos = s.ok,
            total_imagen = s.ti, aciertos_imagen = s.oi, total_audio = s.ta, aciertos_audio = s.oa, sobreconfianza = s.sobre
        FROM (SELECT COUNT(*) AS total,
                     COUNT(*) FILTER (WHERE r.acierto) AS ok,
                     COUNT(*) FILTER (WHERE i.tipo = \'imagen\') AS ti,
                     COUNT(*) FILTER (WHERE i.tipo = \'imagen\' AND r.acierto) AS oi,
                     COUNT(*) FILTER (WHERE i.tipo = \'audio\') AS ta,
                     COUNT(*) FILTER (WHERE i.tipo = \'audio\' AND r.acierto) AS oa,
                     COUNT(*) FILTER (WHERE r.confianza >= 4 AND NOT r.acierto) AS sobre
              FROM respuestas r JOIN items i ON i.id = r.item_id WHERE r.evaluacion_id = ?) s
        WHERE e.id = ? AND e.finalizada_en IS NULL')
        ->execute([$evaluacion_id, $evaluacion_id]);
}

function evaluaciones_finalizadas(PDO $pdo, int $usuario_id): array {
    $st = $pdo->prepare('SELECT * FROM evaluaciones WHERE usuario_id = ? AND finalizada_en IS NOT NULL ORDER BY finalizada_en, id');
    $st->execute([$usuario_id]);
    $lista = $st->fetchAll();
    foreach ($lista as $i => &$ev) {
        $ev['num'] = $i + 1;
        $ev['fecha'] = fecha_local($ev['finalizada_en']);
        $ev['pct'] = porcentaje((int) $ev['aciertos'], (int) $ev['total']);
        $ev['pct_imagen'] = porcentaje((int) $ev['aciertos_imagen'], (int) $ev['total_imagen']);
        $ev['pct_audio'] = porcentaje((int) $ev['aciertos_audio'], (int) $ev['total_audio']);
    }
    return $lista;
}

function evaluacion_de_usuario(PDO $pdo, int $id, int $usuario_id): ?array {
    foreach (evaluaciones_finalizadas($pdo, $usuario_id) as $ev) {
        if ((int) $ev['id'] === $id) return $ev;
    }
    return null;
}

function respuestas_evaluacion(PDO $pdo, int $evaluacion_id): array {
    $st = $pdo->prepare('SELECT r.item_id, r.respuesta, r.acierto, r.confianza, r.tiempo_ms, i.tipo, i.categoria, i.etiqueta,
                                i.codigo, i.archivo, i.herramienta, i.pista, i.subtipo
                         FROM respuestas r JOIN items i ON i.id = r.item_id
                         WHERE r.evaluacion_id = ? ORDER BY r.id');
    $st->execute([$evaluacion_id]);
    return $st->fetchAll();
}

function metricas(array $filas): array {
    $c = ['total' => [0, 0], 'imagen' => [0, 0], 'audio' => [0, 0], 'ia' => [0, 0], 'real' => [0, 0], 'rostro' => [0, 0], 'otro' => [0, 0], 'alta' => [0, 0]];
    foreach ($filas as $f) {
        $ok = $f['acierto'] ? 1 : 0;
        foreach (['total', $f['tipo'], $f['etiqueta']] as $k) { $c[$k][0] += $ok; $c[$k][1]++; }
        $sub = $f['tipo'] === 'imagen' ? ($f['subtipo'] ?? '') : '';
        if ($sub === 'rostro' || $sub === 'otro') { $c[$sub][0] += $ok; $c[$sub][1]++; }
        if ((int) $f['confianza'] >= 4) { $c['alta'][0] += $ok; $c['alta'][1]++; }
    }
    $m = [];
    foreach ($c as $k => [$ok, $n]) { $m[$k] = ['ok' => $ok, 'n' => $n, 'pct' => porcentaje($ok, $n)]; }
    $m['sobreconfianza'] = $c['alta'][1] - $c['alta'][0];
    return $m;
}

/** Sin umbral explícito se usa el de dos pruebas de 20 ítems (unos 31 puntos). */
function estado_cambio(float $delta, ?float $umbral = null): string {
    $umbral ??= umbral_cambio();
    if ($delta >= $umbral) return 'mejoro';
    if ($delta <= -$umbral) return 'empeoro';
    return 'igual';
}

function etiqueta_cambio(string $estado): string {
    return ['mejoro' => 'Mejoró', 'empeoro' => 'Empeoró', 'igual' => 'Sin cambio claro'][$estado];
}

function icono_cambio(string $estado): string {
    return ['mejoro' => 'subir', 'empeoro' => 'bajar', 'igual' => 'igual'][$estado];
}

function texto_delta(float $delta): string {
    $d = (int) round($delta);
    return ($d > 0 ? '+' : ($d < 0 ? '−' : '')) . abs($d) . ' pts';
}

function comparar_metricas(array $a, array $b): array {
    $def = [
        'total' => 'Aciertos totales',
        'imagen' => 'Imágenes',
        'audio' => 'Audios',
        'rostro' => 'Imágenes de rostros',
        'otro' => 'Otras imágenes',
        'ia' => 'Reconocer contenido generado con IA',
        'real' => 'Reconocer contenido real',
    ];
    $filas = [];
    foreach ($def as $k => $nombre) {
        if (!$a[$k]['n'] || !$b[$k]['n']) continue;
        $delta = $b[$k]['pct'] - $a[$k]['pct'];
        $filas[] = ['clave' => $k, 'nombre' => $nombre, 'antes' => $a[$k]['pct'], 'despues' => $b[$k]['pct'],
                    'delta' => $delta, 'estado' => estado_cambio($delta, umbral_cambio($a[$k]['n'], $b[$k]['n'])), 'texto' => texto_delta($delta)];
    }
    $d = $a['sobreconfianza'] - $b['sobreconfianza'];
    $filas[] = ['clave' => 'sobre', 'nombre' => 'Muy seguro y equivocado (veces)', 'antes' => $a['sobreconfianza'],
                'despues' => $b['sobreconfianza'], 'delta' => $d, 'estado' => estado_cambio($d, umbral_cambio($a['total']['n'], $b['total']['n']) * $b['total']['n'] / 100),
                'texto' => ($b['sobreconfianza'] - $a['sobreconfianza'] > 0 ? '+' : ($b['sobreconfianza'] - $a['sobreconfianza'] < 0 ? '−' : '')) . abs($b['sobreconfianza'] - $a['sobreconfianza']),
                'cuenta' => true];
    return $filas;
}

function comparar_items(array $filasA, array $filasB): array {
    $a = []; foreach ($filasA as $f) { $a[(int) $f['item_id']] = $f; }
    $res = ['corregidos' => [], 'nuevos' => [], 'persistentes' => [], 'mantenidos' => []];
    foreach ($filasB as $fb) {
        $fa = $a[(int) $fb['item_id']] ?? null;
        if (!$fa) continue;
        $item = ['antes' => $fa, 'ahora' => $fb];
        if (!$fa['acierto'] && $fb['acierto'])      $res['corregidos'][] = $item;
        elseif ($fa['acierto'] && !$fb['acierto'])  $res['nuevos'][] = $item;
        elseif (!$fa['acierto'] && !$fb['acierto']) $res['persistentes'][] = $item;
        else                                        $res['mantenidos'][] = $item;
    }
    return $res;
}

function puntos_a_trabajar(array $m): array {
    $areas = ['imagen' => 'las imágenes', 'audio' => 'los audios', 'ia' => 'reconocer el contenido generado con IA', 'real' => 'reconocer el contenido real'];
    $out = [];
    foreach ($areas as $k => $nombre) {
        if ($m[$k]['n'] && $m[$k]['pct'] < 60) $out[$k] = [$m[$k]['pct'], 'Reforzar ' . $nombre . ' (' . $m[$k]['pct'] . ' % de aciertos).'];
    }
    uasort($out, fn($x, $y) => $x[0] <=> $y[0]);
    $lista = array_column($out, 1);
    // Recomendación según el tipo de imagen en que más falló.
    $consejos = ['rostro' => 'En rostros, revisa dientes, orejas, pelo, reflejos de los ojos y el borde con el fondo.',
                 'otro' => 'En escenas y objetos, revisa textos, manos, sombras, reflejos y detalles que se repiten o se funden.'];
    foreach ($consejos as $k => $c) { if (($m[$k]['n'] ?? 0) && $m[$k]['pct'] < 60) $lista[] = $c; }
    if ($m['sobreconfianza'] > 0) {
        $lista[] = 'Desconfiar de la primera impresión: estuviste muy seguro y te equivocaste ' . $m['sobreconfianza'] . ($m['sobreconfianza'] === 1 ? ' vez.' : ' veces.');
    }
    return $lista;
}
