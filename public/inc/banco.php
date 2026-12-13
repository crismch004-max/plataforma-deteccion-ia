<?php
function banco_config(): array {
    static $cfg = null;
    return $cfg ??= require __DIR__ . '/banco_config.php';
}

function etiqueta_por_numero(int $numero): ?string {
    foreach (banco_config()['rangos'] as $r) {
        if ($numero >= $r['desde'] && $numero <= $r['hasta']) return $r['etiqueta'];
    }
    return null;
}

function items_por_test(): int {
    return array_sum(array_column(banco_config()['tipos'], 'por_test'));
}

function archivos_del_banco(): array {
    $encontrados = [];
    $avisos = [];
    foreach (banco_config()['tipos'] as $tipo => $t) {
        $dir = __DIR__ . '/../items/' . $t['carpeta'];
        foreach (is_dir($dir) ? scandir($dir) : [] as $nombre) {
            if (!preg_match('/^(\d{1,4})\.([A-Za-z0-9]+)$/', $nombre, $m)) continue;
            $numero = (int) $m[1];
            if (!in_array(strtolower($m[2]), $t['extensiones'], true)) {
                $avisos[] = $t['carpeta'] . '/' . $nombre . ': extensión no permitida.';
                continue;
            }
            $etiqueta = etiqueta_por_numero($numero);
            if ($etiqueta === null) {
                $avisos[] = $t['carpeta'] . '/' . $nombre . ': el número ' . $numero . ' no está en ningún rango.';
                continue;
            }
            $codigo = $t['prefijo'] . '-' . sprintf('%03d', $numero);
            if (isset($encontrados[$codigo])) {
                $avisos[] = $t['carpeta'] . '/' . $nombre . ': número repetido, se ignora.';
                continue;
            }
            $encontrados[$codigo] = [
                'codigo' => $codigo, 'tipo' => $tipo, 'etiqueta' => $etiqueta,
                'categoria' => $t['categoria'], 'herramienta' => $t['herramienta'][$etiqueta] ?? null,
                'archivo' => $t['carpeta'] . '/' . $nombre,
            ];
        }
    }
    return [$encontrados, $avisos];
}

/** Archivos de audio eliminados desde el panel (tabla audio_borrados): ['audios/054.mp3' => [huella git => true]]. */
function banco_borrados(PDO $pdo): array {
    if (!$pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = 'audio_borrados'")->fetchColumn()) return [];
    $r = [];
    foreach ($pdo->query('SELECT archivo, sha_git FROM audio_borrados')->fetchAll() as $f) { $r[$f['archivo']][trim($f['sha_git'])] = true; }
    return $r;
}

/** Quita de la lista los archivos que se eliminaron y todavía siguen en la carpeta, para que no vuelvan al banco. */
function banco_sin_borrados(PDO $pdo, array $archivos): array {
    $borrados = banco_borrados($pdo);
    if (!$borrados) return $archivos;
    return array_filter($archivos, function ($a) use ($borrados) {
        if (!isset($borrados[$a['archivo']])) return true;
        $datos = (string) @file_get_contents(__DIR__ . '/../items/' . $a['archivo']);
        return !isset($borrados[$a['archivo']][sha1('blob ' . strlen($datos) . "\0" . $datos)]);
    });
}

function sincronizar_banco(PDO $pdo): array {
    [$archivos, $avisos] = archivos_del_banco();
    $archivos = banco_sin_borrados($pdo, $archivos);
    $res = ['nuevos' => 0, 'actualizados' => 0, 'desactivados' => 0, 'avisos' => $avisos];
    if (!$archivos) {
        $res['avisos'][] = 'No se encontró ningún archivo en las carpetas del banco; no se modificó nada.';
        return $res;
    }
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('INSERT INTO items (codigo, tipo, categoria, etiqueta, herramienta, archivo, activo)
                             VALUES (?, ?, ?, ?, ?, ?, TRUE)
                             ON CONFLICT (codigo) DO UPDATE SET tipo = EXCLUDED.tipo,
                                                                etiqueta = CASE WHEN items.verificado THEN items.etiqueta ELSE EXCLUDED.etiqueta END,
                                                                archivo = EXCLUDED.archivo, activo = NOT items.retirado
                             RETURNING (xmax = 0) AS nuevo');
        foreach ($archivos as $a) {
            $st->execute([$a['codigo'], $a['tipo'], $a['categoria'], $a['etiqueta'], $a['herramienta'], $a['archivo']]);
            $st->fetchColumn() ? $res['nuevos']++ : $res['actualizados']++;
        }
        // Los ítems cuyo audio está guardado en Neon (módulo de audios IA) no dependen de las carpetas y no se desactivan.
        $des = $pdo->prepare('UPDATE items SET activo = FALSE WHERE activo AND codigo <> ALL (?::text[])
                              AND NOT EXISTS (SELECT 1 FROM item_audio_datos d WHERE d.item_id = items.id)');
        $des->execute(['{' . implode(',', array_keys($archivos)) . '}']);
        $res['desactivados'] = $des->rowCount();
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    return $res;
}

/** ¿Las carpetas y la tabla items difieren? (archivo nuevo, borrado, renombrado o con otra etiqueta) */
function banco_necesita_sincronizar(PDO $pdo, array $archivos): bool {
    $bd = [];
    foreach ($pdo->query('SELECT codigo, tipo, etiqueta, archivo, activo, verificado, retirado,
                                 EXISTS (SELECT 1 FROM item_audio_datos d WHERE d.item_id = items.id) AS en_bd FROM items')->fetchAll() as $f) { $bd[$f['codigo']] = $f; }
    foreach ($archivos as $codigo => $a) {
        $f = $bd[$codigo] ?? null;
        if (!$f || (!$f['activo'] && !$f['retirado']) || $f['archivo'] !== $a['archivo'] || $f['tipo'] !== $a['tipo'] || (!$f['verificado'] && $f['etiqueta'] !== $a['etiqueta'])) return true;
    }
    foreach ($bd as $codigo => $f) {
        if ($f['activo'] && !$f['en_bd'] && !isset($archivos[$codigo])) return true;
    }
    return false;
}

/** Sincroniza el banco con las carpetas solo si cambió algo. Nunca interrumpe al participante: si falla, lo registra y sigue. */
function sincronizar_banco_auto(PDO $pdo): void {
    try {
        [$archivos] = archivos_del_banco();
        $archivos = banco_sin_borrados($pdo, $archivos);
        if ($archivos && banco_necesita_sincronizar($pdo, $archivos)) { sincronizar_banco($pdo); }
    } catch (Throwable $ex) {
        error_log('Sincronización automática del banco: ' . $ex->getMessage());
    }
}

function resumen_banco(PDO $pdo): array {
    $filas = $pdo->query('SELECT tipo, etiqueta, COUNT(*) AS n FROM items WHERE activo GROUP BY tipo, etiqueta')->fetchAll();
    $r = [];
    foreach ($filas as $f) { $r[$f['tipo']][$f['etiqueta']] = (int) $f['n']; }
    return $r;
}

function mezclar(array $lista): array {
    for ($i = count($lista) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$lista[$i], $lista[$j]] = [$lista[$j], $lista[$i]];
    }
    return $lista;
}

function crear_plan_evaluacion(PDO $pdo, int $evaluacion_id): int {
    $st = $pdo->prepare('SELECT usuario_id FROM evaluaciones WHERE id = ?');
    $st->execute([$evaluacion_id]);
    $usuario_id = (int) $st->fetchColumn();

    // Dentro de cada tipo y etiqueta se prefieren, por orden:
    //   1) los ítems que esta persona aún no ha visto en otras evaluaciones (los archivos nuevos incluidos),
    //   2) los menos respondidos por todos los participantes (reparte la exposición del banco),
    //   3) el azar entre los que empatan.
    // Si la configuración define cupos por subtipo (p. ej. 2 rostros + 3 otras imágenes), se respetan mientras no obliguen
    // a repetir un ítem: primero manda la novedad y después la composición.
    $ids = [];
    $subtipo_de = [];
    $elegir = function (string $tipo, string $etiqueta, int $cantidad, ?string $subtipo, bool $solo_nuevos) use ($pdo, $usuario_id, &$ids, &$subtipo_de): void {
        if ($cantidad < 1) return;
        $vistos = 'SELECT COUNT(*) FROM evaluacion_items ei JOIN evaluaciones ev ON ev.id = ei.evaluacion_id
                   WHERE ei.item_id = i.id AND ev.usuario_id = :usuario';
        $ya = $ids ? ' AND i.id NOT IN (' . implode(',', array_map('intval', $ids)) . ')' : '';
        $st = $pdo->prepare('SELECT i.id, i.subtipo FROM items i
                             WHERE i.activo AND i.tipo = :tipo AND i.etiqueta = :etiqueta' . ($subtipo !== null ? ' AND i.subtipo = :subtipo' : '') . $ya
                             . ($solo_nuevos ? ' AND (' . $vistos . ') = 0' : '') . '
                             ORDER BY (' . $vistos . '), (SELECT COUNT(*) FROM respuestas r WHERE r.item_id = i.id), random()
                             LIMIT :cantidad');
        $st->bindValue(':tipo', $tipo);
        $st->bindValue(':etiqueta', $etiqueta);
        if ($subtipo !== null) { $st->bindValue(':subtipo', $subtipo); }
        $st->bindValue(':usuario', $usuario_id, PDO::PARAM_INT);
        $st->bindValue(':cantidad', $cantidad, PDO::PARAM_INT);
        $st->execute();
        foreach ($st->fetchAll() as $f) { $ids[] = (int) $f['id']; $subtipo_de[(int) $f['id']] = (string) $f['subtipo']; }
    };
    foreach (banco_config()['tipos'] as $tipo => $t) {
        $mitad = intdiv($t['por_test'], 2);
        $cupos = $t['subtipos'] ?? [];
        foreach (['ia' => $mitad, 'real' => $t['por_test'] - $mitad] as $etiqueta => $cantidad) {
            $antes = count($ids);
            $faltan = function () use (&$ids, $antes, $cantidad): int { return $cantidad - (count($ids) - $antes); };
            $en_subtipo = function (string $sub) use (&$ids, &$subtipo_de, $antes): int {
                return count(array_filter(array_slice($ids, $antes), fn($id) => $subtipo_de[$id] === $sub));
            };
            foreach ($cupos as $sub => $cupo) { $elegir($tipo, $etiqueta, min($cupo, $faltan()), $sub, true); }   // cupos con ítems nuevos
            $elegir($tipo, $etiqueta, $faltan(), null, true);                                                      // completar con nuevos de cualquier subtipo
            foreach ($cupos as $sub => $cupo) { $elegir($tipo, $etiqueta, min($cupo - $en_subtipo($sub), $faltan()), $sub, false); }   // si ya no quedan nuevos, cupos con los menos vistos
            $elegir($tipo, $etiqueta, $faltan(), null, false);                                                     // último recurso: los menos vistos
        }
    }
    $filas = [];
    foreach (mezclar($ids) as $i => $id) { $filas[] = '(' . $evaluacion_id . ',' . ($i + 1) . ',' . $id . ')'; }
    if ($filas) {
        $pdo->exec('INSERT INTO evaluacion_items (evaluacion_id, orden, item_id) VALUES ' . implode(',', $filas));
    }
    return count($filas);
}
