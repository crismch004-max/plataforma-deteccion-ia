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

function ruta_item(string $archivo): string {
    return 'items/' . implode('/', array_map('rawurlencode', explode('/', $archivo)));
}

function miniatura(string $archivo): string {
    $rel = 'items/thumbs/' . pathinfo($archivo, PATHINFO_FILENAME) . '.jpg';
    return is_file(__DIR__ . '/../' . $rel) ? $rel : ruta_item($archivo);
}
