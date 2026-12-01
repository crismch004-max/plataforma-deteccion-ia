<?php
// Lógica compartida del test.

// Orden aleatorio y estable por participante (mismo orden si recarga la página).
function orden_items(PDO $pdo, int $participante_id): array {
    $ids = $pdo->query('SELECT id FROM items ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    mt_srand($participante_id * 7919 + 13);
    for ($i = count($ids) - 1; $i > 0; $i--) {
        $j = mt_rand(0, $i);
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
    }
    return array_map('intval', $ids);
}

function etiqueta_texto(string $e): string { return $e === 'ia' ? 'Generado por IA' : 'Real'; }
