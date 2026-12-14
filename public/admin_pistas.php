<?php
// Pistas (solo administrador): el texto que explica qué delata cada imagen generada con IA y, si se quiere, los círculos
// que marcan las zonas. Se muestran en el reporte del participante, al terminar la prueba.
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/admin.php';
require __DIR__ . '/inc/test.php';
require __DIR__ . '/inc/estadistica.php';   // columna_disponible()

const PISTA_MAX = 200;

admin_requerir();
$pdo = db();
$disponible = true;
foreach (['pista' => 'TEXT', 'marca_x' => 'SMALLINT', 'marca_y' => 'SMALLINT', 'marca_r' => 'SMALLINT', 'marcas' => 'TEXT'] as $col => $def) {
    $disponible = columna_disponible($pdo, 'items', $col, $def) && $disponible;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $msg = ['danger', 'La sesión expiró. Intenta de nuevo.'];
    if ($disponible && csrf_valido()) {
        $entero = fn($v, int $min, int $max): ?int => is_numeric($v) ? min($max, max($min, (int) $v)) : null;
        try {
            $st = $pdo->prepare("UPDATE items SET pista = ?, marca_x = ?, marca_y = ?, marca_r = ?, marcas = ? WHERE id = ? AND tipo = 'imagen' AND etiqueta = 'ia'");
            foreach ((array) ($_POST['pista'] ?? []) as $id => $texto) {
                if (!preg_match('//u', (string) $texto)) continue;   // texto mal codificado: no se toca lo guardado
                $texto = trim((string) preg_replace('/\s+/u', ' ', (string) $texto));
                preg_match('/^.{0,' . PISTA_MAX . '}/su', $texto, $m);
                $texto = $m[0] ?? '';
                $marcas = [];
                if ($texto !== '') {                                   // los círculos necesitan texto
                    foreach ((array) ($_POST['c'][$id] ?? []) as $c) {
                        $x = $entero($c['x'] ?? null, 0, 100); $y = $entero($c['y'] ?? null, 0, 100);
                        if ($x === null || $y === null) continue;
                        $marcas[] = [$x, $y, $entero($c['r'] ?? null, 3, 40) ?? 10];
                        if (count($marcas) === MARCAS_MAX) break;
                    }
                }
                [$x, $y, $r] = $marcas[0] ?? [null, null, null];      // el primero se guarda también en las columnas antiguas
                $st->execute([$texto === '' ? null : $texto, $x, $y, $r, $marcas ? json_encode($marcas) : null, (int) $id]);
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
$items = $disponible ? $pdo->query("SELECT id, codigo, archivo, pista, marca_x, marca_y, marca_r, marcas FROM items
                                    WHERE tipo = 'imagen' AND etiqueta = 'ia' AND activo ORDER BY codigo")->fetchAll() : [];
$con_pista = count(array_filter($items, fn($i) => trim((string) $i['pista']) !== ''));

cabecera('Pistas de las imágenes'); ?>
<h1 class="h3">Pistas de las imágenes generadas con IA</h1>
<p><a href="admin.php">← Volver al panel</a></p>
<p>Escribe solo señales que de verdad se vean en la imagen. Si no hay ninguna, déjala vacía: el reporte ya lo explica. Para marcar zonas, haz clic sobre la imagen: cada clic añade un círculo (hasta <?= MARCAS_MAX ?> por imagen).</p>
<?php if ($aviso): ?><div class="alert alert-<?= e($aviso[0]) ?>" role="status"><?= e($aviso[1]) ?></div><?php endif; ?>
<?php if (!$disponible): ?><div class="alert alert-warning" role="alert">Faltan columnas en la base (ver sql/cargar_pistas.sql).</div>
<?php elseif (!$items): ?><p class="text-muted">No hay imágenes de IA activas.</p>
<?php else: ?>
<p><strong><?= $con_pista ?> de <?= count($items) ?></strong> imágenes tienen pista.</p>
<form method="post">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <div class="revision-grid">
  <?php foreach ($items as $i): $id = (int) $i['id']; ?>
    <article class="revision pista-editor">
      <h2 class="h6"><?= e($i['codigo']) ?></h2>
      <div class="img-marcada" style="cursor:crosshair">
        <img src="<?= e(ruta_item($i['archivo'])) ?>" alt="Imagen <?= e($i['codigo']) ?>" loading="lazy">
        <?php foreach (marcas_item($i) as [$mx, $my, $mr]): ?><span class="marca" aria-hidden="true" style="left:<?= $mx ?>%;top:<?= $my ?>%;width:<?= 2 * $mr ?>%"></span><?php endforeach; ?>
      </div>
      <label class="form-label mt-2" for="p<?= $id ?>">Pista</label>
      <textarea class="form-control" id="p<?= $id ?>" name="pista[<?= $id ?>]" rows="3" maxlength="<?= PISTA_MAX ?>"><?= e((string) $i['pista']) ?></textarea>
      <div class="lista-circulos" data-id="<?= $id ?>">
      <?php foreach (marcas_item($i) as $n => $m): ?>
        <div class="row g-2 mt-1 align-items-end circulo">
          <?php foreach (['x' => ['Horizontal %', 0, 100], 'y' => ['Vertical %', 0, 100], 'r' => ['Radio %', 3, 40]] as $k => [$nom, $min, $max]): $pos = ['x' => 0, 'y' => 1, 'r' => 2][$k]; ?>
            <label class="col-3 form-label small mb-0"><?= $nom ?><input class="form-control form-control-sm" type="number" name="c[<?= $id ?>][<?= $n ?>][<?= $k ?>]" data-campo="<?= $k ?>" min="<?= $min ?>" max="<?= $max ?>" value="<?= $m[$pos] ?>"></label>
          <?php endforeach; ?>
          <div class="col-3"><button class="btn btn-sm btn-outline-dark w-100" type="button" data-quitar>Quitar</button></div>
        </div>
      <?php endforeach; ?>
      </div>
      <button class="btn btn-sm btn-outline-dark mt-2" type="button" data-agregar>Añadir círculo</button>
    </article>
  <?php endforeach; ?>
  </div>
  <button class="btn btn-primary mt-3" type="submit">Guardar pistas</button>
</form>
<script>
document.querySelectorAll('.pista-editor').forEach(function (a) {
  var caja = a.querySelector('.img-marcada'), img = caja.querySelector('img');
  var lista = a.querySelector('.lista-circulos'), agregar = a.querySelector('[data-agregar]');
  var id = lista.dataset.id, maximo = <?= MARCAS_MAX ?>, serie = lista.children.length;

  // La imagen se redibuja a partir de las filas: así círculos y números nunca se desajustan.
  function pintar() {
    caja.querySelectorAll('.marca').forEach(function (m) { m.remove(); });
    lista.querySelectorAll('.circulo').forEach(function (f) {
      var v = function (k) { return f.querySelector('[data-campo=' + k + ']').value; };
      if (v('x') === '' || v('y') === '') { return; }
      var m = document.createElement('span');
      m.className = 'marca'; m.setAttribute('aria-hidden', 'true');
      m.style.left = v('x') + '%'; m.style.top = v('y') + '%'; m.style.width = 2 * (v('r') || 10) + '%';
      caja.appendChild(m);
    });
    agregar.disabled = lista.children.length >= maximo;
  }

  function nuevo(x, y) {
    if (lista.children.length >= maximo) { return; }
    var n = serie++, f = document.createElement('div');
    f.className = 'row g-2 mt-1 align-items-end circulo';
    [['x', 'Horizontal %', 0, 100, x], ['y', 'Vertical %', 0, 100, y], ['r', 'Radio %', 3, 40, 10]].forEach(function (d) {
      var l = document.createElement('label'), i = document.createElement('input');
      l.className = 'col-3 form-label small mb-0'; l.textContent = d[1];
      i.className = 'form-control form-control-sm'; i.type = 'number';
      i.name = 'c[' + id + '][' + n + '][' + d[0] + ']'; i.dataset.campo = d[0];
      i.min = d[2]; i.max = d[3]; i.value = d[4];
      l.appendChild(i); f.appendChild(l);
    });
    var col = document.createElement('div'), b = document.createElement('button');
    col.className = 'col-3'; b.type = 'button'; b.className = 'btn btn-sm btn-outline-dark w-100';
    b.textContent = 'Quitar'; b.setAttribute('data-quitar', '');
    col.appendChild(b); f.appendChild(col); lista.appendChild(f);
    pintar();
  }

  img.addEventListener('click', function (ev) {
    var b = img.getBoundingClientRect();
    nuevo(Math.round((ev.clientX - b.left) / b.width * 100), Math.round((ev.clientY - b.top) / b.height * 100));
  });
  agregar.addEventListener('click', function () { nuevo(50, 50); });
  lista.addEventListener('input', pintar);
  lista.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-quitar]');
    if (b) { b.closest('.circulo').remove(); pintar(); }
  });
  pintar();
});
</script>
<?php endif;
pie();
