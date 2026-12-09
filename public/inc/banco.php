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

function sincronizar_banco(PDO $pdo): array {
    [$archivos, $avisos] = archivos_del_banco();
    $res = ['nuevos' => 0, 'actualizados' => 0, 'desactivados' => 0, 'avisos' => $avisos];
    if (!$archivos) {
        $res['avisos'][] = 'No se encontró ningún archivo en las carpetas del banco; no se modificó nada.';
        return $res;
    }
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('INSERT INTO items (codigo, tipo, categoria, etiqueta, herramienta, archivo, activo)
                             VALUES (?, ?, ?, ?, ?, ?, TRUE)
                             ON CONFLICT (codigo) DO UPDATE SET tipo = EXCLUDED.tipo, etiqueta = EXCLUDED.etiqueta,
                                                                archivo = EXCLUDED.archivo, activo = TRUE
                             RETURNING (xmax = 0) AS nuevo');
        foreach ($archivos as $a) {
            $st->execute([$a['codigo'], $a['tipo'], $a['categoria'], $a['etiqueta'], $a['herramienta'], $a['archivo']]);
            $st->fetchColumn() ? $res['nuevos']++ : $res['actualizados']++;
        }
        $des = $pdo->prepare('UPDATE items SET activo = FALSE WHERE activo AND codigo <> ALL (?::text[])');
        $des->execute(['{' . implode(',', array_keys($archivos)) . '}']);
        $res['desactivados'] = $des->rowCount();
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    return $res;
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
    $ids = [];
    $st = $pdo->prepare('SELECT id FROM items WHERE activo AND tipo = ? AND etiqueta = ? ORDER BY random() LIMIT ?');
    foreach (banco_config()['tipos'] as $tipo => $t) {
        $mitad = intdiv($t['por_test'], 2);
        foreach (['ia' => $mitad, 'real' => $t['por_test'] - $mitad] as $etiqueta => $cantidad) {
            if ($cantidad < 1) continue;
            $st->bindValue(1, $tipo);
            $st->bindValue(2, $etiqueta);
            $st->bindValue(3, $cantidad, PDO::PARAM_INT);
            $st->execute();
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) { $ids[] = (int) $id; }
        }
    }
    $filas = [];
    foreach (mezclar($ids) as $i => $id) { $filas[] = '(' . $evaluacion_id . ',' . ($i + 1) . ',' . $id . ')'; }
    if ($filas) {
        $pdo->exec('INSERT INTO evaluacion_items (evaluacion_id, orden, item_id) VALUES ' . implode(',', $filas));
    }
    return count($filas);
}
