<?php
// Lógica compartida del test.

function orden_items(PDO $pdo, int $evaluacion_id): array {
    $st = $pdo->prepare('SELECT item_id FROM evaluacion_items WHERE evaluacion_id = ? ORDER BY orden');
    $st->execute([$evaluacion_id]);
    $plan = $st->fetchAll(PDO::FETCH_COLUMN);
    if ($plan) return array_map('intval', $plan);
    $ids = $pdo->query('SELECT id FROM items ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    mt_srand($evaluacion_id * 7919 + 13);
    for ($i = count($ids) - 1; $i > 0; $i--) {
        $j = mt_rand(0, $i);
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
    }
    return array_map('intval', $ids);
}

function etiqueta_texto(string $e): string { return $e === 'ia' ? 'Generado por IA' : 'Real'; }

/** Token de cada archivo del banco (archivo => token): el navegador pide media.php?t=<token>, nunca el nombre del archivo. */
function tokens_items(): array {
    static $mapa = null;
    if ($mapa === null) {
        $mapa = [];
        try {
            foreach (db()->query('SELECT archivo, token FROM items')->fetchAll() as $f) { $mapa[$f['archivo']] = $f['token']; }
        } catch (Throwable $ex) {
            error_log('tokens_items: ' . $ex->getMessage());   // sin token se usa la ruta directa de siempre
        }
    }
    return $mapa;
}

function ruta_item(string $archivo): string {
    $token = tokens_items()[$archivo] ?? null;
    if ($token) return 'media.php?t=' . $token;
    return 'items/' . implode('/', array_map('rawurlencode', explode('/', $archivo)));
}

function miniatura(string $archivo): string {
    $rel = 'items/thumbs/' . pathinfo($archivo, PATHINFO_FILENAME) . '.jpg';
    if (!is_file(__DIR__ . '/../' . $rel)) return ruta_item($archivo);
    $token = tokens_items()[$archivo] ?? null;
    return $token ? 'media.php?t=' . $token . '&m=1' : $rel;
}
