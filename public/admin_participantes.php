<?php
// Participantes (solo administrador): marcar los de prueba para excluirlos de estadísticas, CSV y modelo. No borra nada.
require __DIR__ . '/inc/layout.php';
require __DIR__ . '/inc/db.php';
require __DIR__ . '/inc/admin.php';
require __DIR__ . '/inc/estadistica.php';

admin_requerir();
$pdo = db();
$disponible = hay_es_prueba($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($disponible && csrf_valido()) {
        $valor = ($_POST['accion'] ?? '') === 'marcar' ? 'TRUE' : 'FALSE';
        $st = $pdo->prepare("UPDATE participantes SET es_prueba = $valor WHERE id = ?");
        $n = 0;
        foreach ((array) ($_POST['ids'] ?? []) as $id) { $st->execute([(int) $id]); $n += $st->rowCount(); }
        $_SESSION['part_flash'] = $n ? "$n participante(s) actualizado(s)." : 'No seleccionaste ningún participante.';
    }
    header('Location: admin_participantes.php'); exit;
}
$aviso = $_SESSION['part_flash'] ?? ''; unset($_SESSION['part_flash']);
$filas = $disponible ? $pdo->query('SELECT p.id, p.codigo, p.edad, p.es_prueba, COUNT(r.id) AS respuestas, MIN(r.creado_en) AS primera
                                    FROM participantes p LEFT JOIN respuestas r ON r.participante_id = p.id
                                    GROUP BY p.id, p.codigo, p.edad, p.es_prueba ORDER BY p.id DESC')->fetchAll() : [];

cabecera('Participantes'); ?>
<h1 class="h3">Participantes</h1>
<p><a href="admin.php">← Volver al panel</a></p>
<p>Marca como <strong>de prueba</strong> las cuentas del equipo: quedan fuera de las estadísticas, del CSV y del modelo. No se borra nada y se puede deshacer. El código de cada cuenta aparece en su reporte de resultados.</p>
<?php if ($aviso): ?><div class="alert alert-success" role="status"><?= e($aviso) ?></div><?php endif; ?>
<?php if (!$disponible): ?><div class="alert alert-warning" role="alert">Falta una columna en la base. Ejecuta sql/migracion_fase4.sql en Neon.</div>
<?php elseif (!$filas): ?><p class="text-muted">Todavía no hay participantes.</p>
<?php else: ?>
<form method="post">
  <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
  <p class="d-flex flex-wrap gap-2">
    <button class="btn btn-primary" type="submit" name="accion" value="marcar">Marcar como prueba</button>
    <button class="btn btn-outline-dark" type="submit" name="accion" value="quitar">Quitar la marca</button>
  </p>
  <div class="table-responsive"><table class="table table-sm table-striped align-middle">
    <caption><?= count($filas) ?> participantes, del más reciente al más antiguo</caption>
    <thead><tr><th scope="col"><span class="visually-hidden">Seleccionar</span></th><th scope="col">Código</th><th scope="col">Edad</th><th scope="col">Respuestas</th><th scope="col">Primera respuesta</th><th scope="col">Marca</th></tr></thead>
    <tbody>
    <?php foreach ($filas as $f): ?>
      <tr><td><input class="form-check-input" type="checkbox" name="ids[]" value="<?= (int) $f['id'] ?>" aria-label="Seleccionar <?= e($f['codigo']) ?>"></td>
        <th scope="row"><?= e($f['codigo']) ?></th><td><?= (int) $f['edad'] ?></td><td><?= (int) $f['respuestas'] ?></td>
        <td><?= $f['primera'] ? e(substr((string) $f['primera'], 0, 10)) : '—' ?></td><td><?= $f['es_prueba'] ? 'De prueba' : '' ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
</form>
<?php endif;
pie();
