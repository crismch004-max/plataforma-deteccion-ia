<?php
// Pistas (solo administrador): el texto que explica qué delata cada imagen generada con IA y, si se quiere, el círculo
// que marca la zona. Se muestran en el reporte del participante, al terminar la prueba.
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/admin.php';
require __DIR__ . '/inc/test.php';
require __DIR__ . '/inc/estadistica.php';   // columna_disponible()

const PISTA_MAX = 200;

admin_requerir();
$pdo = db();
$disponible = true;
foreach (['pista' => 'TEXT', 'marca_x' => 'SMALLINT', 'marca_y' => 'SMALLINT', 'marca_r' => 'SMALLINT'] as $col => $def) {
    $disponible = columna_disponible($pdo, 'items', $col, $def) && $disponible;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $msg = ['danger', 'La sesión expiró. Intenta de nuevo.'];
    if ($disponible && csrf_valido()) {
        $entero = fn($v, int $min, int $max): ?int => is_numeric($v) ? min($max, max($min, (int) $v)) : null;
        try {
            $st = $pdo->prepare("UPDATE items SET pista = ?, marca_x = ?, marca_y = ?, marca_r = ? WHERE id = ? AND tipo = 'imagen' AND etiqueta = 'ia'");
            foreach ((array) ($_POST['pista'] ?? []) as $id => $texto) {
                if (!preg_match('//u', (string) $texto)) continue;   // texto mal codificado: no se toca lo guardado
                $texto = trim((string) preg_replace('/\s+/u', ' ', (string) $texto));
                preg_match('/^.{0,' . PISTA_MAX . '}/su', $texto, $m);
                $texto = $m[0] ?? '';
                $x = $entero($_POST['x'][$id] ?? null, 0, 100); $y = $entero($_POST['y'][$id] ?? null, 0, 100); $r = $entero($_POST['r'][$id] ?? null, 3, 40);
                if ($texto === '' || $x === null || $y === null) { $x = $y = $r = null; }   // el círculo necesita texto y posición
                elseif ($r === null) { $r = 10; }
                $st->execute([$texto === '' ? null : $texto, $x, $y, $r, (int) $id]);
            }
            $msg = ['success', 'Pistas guardadas.'];
        } catch (Throwable $ex) {
            error_log('admin_pistas: ' . $ex->getMessage());
            $msg = ['danger', 'No se pudieron guardar las pistas.'];
        }
    }
    $_SESSION['pistas_flash'] = $msg;
    header('Location: admin_pistas.php'); exit;
}
$aviso = $_SESSION['pistas_flash'] ?? null; unset($_SESSION['pistas_flash']);
$items = $disponible ? $pdo->query("SELECT id, codigo, archivo, pista, marca_x, marca_y, marca_r FROM items
                                    WHERE tipo = 'imagen' AND etiqueta = 'ia' AND activo ORDER BY codigo")->fetchAll() : [];
$con_pista = count(array_filter($items, fn($i) => trim((string) $i['pista']) !== ''));

cabecera('Pistas de las imágenes'); ?>
<h1 class="h3">Pistas de las imágenes generadas con IA</h1>
<p><a href="admin.php">← Volver al panel</a></p>
<p>Escribe solo señales que de verdad se vean en la imagen. Si no hay ninguna, déjala vacía: el reporte ya lo explica. Para marcar la zona, haz clic sobre la imagen.</p>
<?php if ($aviso): ?><div class="alert alert-<?= e($aviso[0]) ?>" role="status"><?= e($aviso[1]) ?></div><?php endif; ?>
<?php if (!$disponible): ?><div class="alert alert-warning" role="alert">Faltan columnas en la base (ver sql/cargar_pistas.sql).</div>
<?php elseif (!$items): ?><p class="text-muted">No hay imágenes de IA activas.</p>
<?php else: ?>
<p><strong><?= $con_pista ?> de <?= count($items) ?></strong> imágenes tienen pista.</p>
<form method="post">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <div class="revision-grid">
  <?php foreach ($items as $i): $id = (int) $i['id']; $marcada = $i['marca_x'] !== null && $i['marca_y'] !== null; ?>
    <article class="revision pista-editor">
      <h2 class="h6"><?= e($i['codigo']) ?></h2>
      <div class="img-marcada" style="cursor:crosshair">
        <img src="<?= e(ruta_item($i['archivo'])) ?>" alt="Imagen <?= e($i['codigo']) ?>" loading="lazy">
        <span class="marca" aria-hidden="true"<?= $marcada ? '' : ' hidden' ?> style="left:<?= (int) $i['marca_x'] ?>%;top:<?= (int) $i['marca_y'] ?>%;width:<?= 2 * (int) ($i['marca_r'] ?: 10) ?>%"></span>
      </div>
      <label class="form-label mt-2" for="p<?= $id ?>">Pista</label>
      <textarea class="form-control" id="p<?= $id ?>" name="pista[<?= $id ?>]" rows="3" maxlength="<?= PISTA_MAX ?>"><?= e((string) $i['pista']) ?></textarea>
      <div class="row g-2 mt-1">
        <?php foreach (['x' => ['Horizontal %', 'marca_x', 0, 100], 'y' => ['Vertical %', 'marca_y', 0, 100], 'r' => ['Radio %', 'marca_r', 3, 40]] as $k => [$nom, $col, $min, $max]): ?>
          <div class="col-4"><label class="form-label small mb-0" for="<?= $k . $id ?>"><?= $nom ?></label>
            <input class="form-control form-control-sm" type="number" id="<?= $k . $id ?>" name="<?= $k ?>[<?= $id ?>]" data-campo="<?= $k ?>" min="<?= $min ?>" max="<?= $max ?>" value="<?= $i[$col] === null ? '' : (int) $i[$col] ?>"></div>
        <?php endforeach; ?>
      </div>
      <button class="btn btn-sm btn-outline-dark mt-2" type="button" data-quitar>Quitar el círculo</button>
    </article>
  <?php endforeach; ?>
  </div>
  <button class="btn btn-primary mt-3" type="submit">Guardar pistas</button>
</form>
<script>
document.querySelectorAll('.pista-editor').forEach(function (a) {
  var img = a.querySelector('img'), marca = a.querySelector('.marca');
  var c = function (k) { return a.querySelector('[data-campo=' + k + ']'); };
  function pintar() {
    var x = c('x').value, y = c('y').value;
    marca.hidden = x === '' || y === '';
    marca.style.left = x + '%'; marca.style.top = y + '%'; marca.style.width = 2 * (c('r').value || 10) + '%';
  }
  img.addEventListener('click', function (ev) {
    var b = img.getBoundingClientRect();
    c('x').value = Math.round((ev.clientX - b.left) / b.width * 100);
    c('y').value = Math.round((ev.clientY - b.top) / b.height * 100);
    if (!c('r').value) { c('r').value = 10; }
    pintar();
  });
  a.querySelectorAll('input').forEach(function (i) { i.addEventListener('input', pintar); });
  a.querySelector('[data-quitar]').addEventListener('click', function () { c('x').value = c('y').value = c('r').value = ''; pintar(); });
});
</script>
<?php endif;
pie();
