<?php
// Lógica compartida del test.

/** Pantalla previa al primer ítem. */
function instrucciones_test(): void {
    cabecera('Instrucciones', false, false); ?>
<div class="tarjeta-centro">
  <h1 class="h2">Antes de empezar</h1>
  <ul class="lista-ok my-4">
    <li><?= icono('lista', 18) ?> <span>Son <strong>20 ítems seguidos</strong>: 10 imágenes y 10 audios, mezclados. Toma de 10 a 15 minutos.</span></li>
    <li><?= icono('mic', 18) ?> <span>Usa <strong>audífonos o parlantes</strong> y busca un lugar sin ruido.</span></li>
    <li><?= icono('ojo', 18) ?> <span>La mitad de la prueba son audios. <strong>Si no puedes escucharlos</strong>, avisa al equipo investigador antes de empezar.</span></li>
    <li><?= icono('ok', 18) ?> <span>En cada uno decide si es <strong>real o generado con IA</strong> e indica qué tan seguro estás, del 1 al 5.</span></li>
    <li><?= icono('ojo', 18) ?> <span>Responde con tu propio criterio, sin buscar en otras páginas. No se puede volver atrás.</span></li>
    <li><?= icono('reloj', 18) ?> <span>Las respuestas correctas se muestran al final. Si sales, tu avance queda guardado.</span></li>
  </ul>
  <a class="btn btn-primary w-100 btn-comenzar" href="test.php?empezar=1">Empezar <?= icono('flecha', 20) ?></a>
  <p class="text-center mt-3 mb-0"><a href="index.php">Volver al inicio</a></p>
</div>
<?php pie();
}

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

const MARCAS_MAX = 6;   // círculos por imagen

/** Círculos de una imagen como [[x, y, radio], ...]. Las pistas antiguas tienen uno solo, en marca_x, marca_y y marca_r. */
function marcas_item(array $fila): array {
    $lista = json_decode((string) ($fila['marcas'] ?? ''), true);
    if (!is_array($lista) || !$lista) {
        $lista = isset($fila['marca_x'], $fila['marca_y']) ? [[$fila['marca_x'], $fila['marca_y'], $fila['marca_r'] ?? 10]] : [];
    }
    $ok = [];
    foreach ($lista as $m) {
        if (is_array($m) && isset($m[0], $m[1], $m[2])) $ok[] = [(int) $m[0], (int) $m[1], (int) $m[2]];
    }
    return $ok;
}

function etiqueta_texto(string $e): string { return $e === 'ia' ? 'Generado por IA' : 'Real'; }

/** Token de cada archivo del banco (archivo => token): el navegador pide media.php?t=<token>, nunca el nombre del archivo. */
function tokens_items(): array {
    static $mapa = null;
    if ($mapa === null) {
        $mapa = [];
        try {
            $pdo = db();
            foreach ($pdo->query('SELECT archivo, token FROM items')->fetchAll() as $f) {
                if (!$f['token']) {   // un ítem sin token se pediría por su ruta directa, que el servidor bloquea
                    $pdo->prepare("UPDATE items SET token = ? WHERE archivo = ? AND (token IS NULL OR token = '')")->execute([bin2hex(random_bytes(16)), $f['archivo']]);
                    $st = $pdo->prepare('SELECT token FROM items WHERE archivo = ?'); $st->execute([$f['archivo']]);
                    $f['token'] = $st->fetchColumn();
                }
                $mapa[$f['archivo']] = $f['token'];
            }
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
