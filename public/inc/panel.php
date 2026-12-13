<?php
// Tarjetas con botones del panel del investigador (las usan admin.php e items.php).

/** Tarjeta de una herramienta del panel. $botones = [[texto, enlace, es_principal]]. */
function tarjeta_panel(string $icono, string $titulo, string $texto, array $botones, string $dato = ''): void { ?>
  <div class="col-md-6"><div class="accion">
    <div class="accion-cab"><span class="info-ico"><?= icono($icono) ?></span><h3><?= e($titulo) ?></h3></div>
    <p><?= e($texto) ?></p>
    <?php if ($dato !== ''): ?><p class="accion-dato"><?= e($dato) ?></p><?php endif; ?>
    <div class="accion-botones">
    <?php foreach ($botones as [$t, $url, $principal]): ?>
      <a class="btn <?= $principal ? 'btn-primary' : 'btn-outline-dark' ?>" href="<?= e($url) ?>"><?= e($t) ?></a>
    <?php endforeach; ?>
    </div>
  </div></div>
<?php }

/** "22 activos: 12 de IA y 10 reales". */
function activos(array $banco, string $tipo): string {
    $ia = $banco[$tipo]['ia'] ?? 0; $real = $banco[$tipo]['real'] ?? 0;
    return 'En la prueba: ' . ($ia + $real) . " ($ia de IA y $real reales)";
}
