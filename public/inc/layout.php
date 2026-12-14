<?php
require_once __DIR__ . '/auth.php';
function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

/** Icono SVG sencillo (trazo). Decorativo: el texto que lo acompaña es el que se lee. */
function icono(string $nombre, int $tam = 20): string {
    $p = [
        'camara' => '<path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/>',
        'mic'    => '<path d="M12 1a3 3 0 0 0-3 3v8a3 3 0 0 0 6 0V4a3 3 0 0 0-3-3z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2"/><line x1="12" y1="19" x2="12" y2="23"/>',
        'ia'     => '<rect x="5" y="5" width="14" height="14" rx="1"/><rect x="9.5" y="9.5" width="5" height="5"/><path d="M9 2v3M15 2v3M9 19v3M15 19v3M2 9h3M2 15h3M19 9h3M19 15h3"/>',
        'lista'  => '<line x1="17" y1="10" x2="3" y2="10"/><line x1="21" y1="6" x2="3" y2="6"/><line x1="21" y1="14" x2="3" y2="14"/><line x1="17" y1="18" x2="3" y2="18"/>',
        'ojo'    => '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>',
        'no'     => '<circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/>',
        'ok'     => '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/>',
        'flecha' => '<line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>',
        'reloj'  => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
        'alerta' => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
        'grafico' => '<line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/>',
        'subir'  => '<line x1="12" y1="19" x2="12" y2="5"/><polyline points="5 12 12 5 19 12"/>',
        'bajar'  => '<line x1="12" y1="5" x2="12" y2="19"/><polyline points="19 12 12 19 5 12"/>',
        'igual'  => '<line x1="5" y1="9" x2="19" y2="9"/><line x1="5" y1="15" x2="19" y2="15"/>',
        'usuario' => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
        'imagen' => '<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/>',
    ][$nombre] ?? '';
    return '<svg class="ico" width="' . $tam . '" height="' . $tam . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $p . '</svg>';
}

/** Indicador de pasos (1 Consentimiento · 2 Registro · 3 Test · 4 Reporte). */
function pasos_barra(int $activo): void {
    $n = ['Consentimiento', 'Registro', 'Test', 'Reporte']; ?>
  <ol class="stepper" aria-label="Pasos del estudio">
  <?php foreach ($n as $i => $t): $k = $i + 1; ?>
    <li class="<?= $k < $activo ? 'hecho' : ($k === $activo ? 'activo' : '') ?>"<?= $k === $activo ? ' aria-current="step"' : '' ?>><span class="num"><?= $k ?></span><span class="txt"><?= e($t) ?></span></li>
  <?php endforeach; ?>
  </ol>
<?php }

function enlace_menu(string $destino, string $texto): string {
    $actual = basename($_SERVER['SCRIPT_NAME'] ?? '') === $destino ? ' aria-current="page"' : '';
    return '<a href="' . e($destino) . '"' . $actual . '>' . e($texto) . '</a>';
}

/** $envolver = true: el contenido va dentro de una tarjeta blanca (páginas del equipo). false: cada página arma sus tarjetas. */
function cabecera(string $titulo, bool $envolver = true, bool $menu = true): void {
    $GLOBALS['_envuelto'] = $envolver;
    $usuario = usuario_actual();
    $pagina = basename($_SERVER['SCRIPT_NAME'] ?? '');
    // El reporte y la guía solo aparecen después de terminar un test: verlos antes podría cambiar las respuestas.
    $con_reporte = false;
    if ($usuario && $menu) {
        try {
            $st = db()->prepare('SELECT 1 FROM evaluaciones WHERE usuario_id = ? AND finalizada_en IS NOT NULL LIMIT 1');
            $st->execute([$usuario['id']]);
            $con_reporte = (bool) $st->fetchColumn();
        } catch (Throwable $ex) { error_log('menú: ' . $ex->getMessage()); }
    } ?>
<!DOCTYPE html>
<html lang="es" data-bs-theme="light">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#3B5B8C">
  <title><?= e($titulo) ?> · Detecta la IA</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Archivo:wght@400..700&family=Bodoni+Moda:ital,opsz,wght@0,6..96,400..700;1,6..96,400..700&family=IBM+Plex+Mono:wght@500&display=swap" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="assets/estilo.css?v=<?= (int) @filemtime(__DIR__ . '/../assets/estilo.css') ?>" rel="stylesheet">
</head>
<body>
  <a class="salto" href="#contenido">Saltar al contenido</a>
  <header class="barra"><div class="container" style="max-width:1140px">
    <a href="index.php">
      <span class="logo" aria-hidden="true">
        <svg width="30" height="30" viewBox="0 0 30 30" focusable="false">
          <path d="M15 2a13 13 0 0 0 0 26z" fill="#2E9E94"/>
          <path d="M15 2a13 13 0 0 1 0 26z" fill="#7C6BC4"/>
          <circle cx="15" cy="15" r="5" fill="#FAFBFD"/>
        </svg>
      </span>
      <span class="marca-nombre">Detecta <em>la IA</em></span>
    </a>
    <div class="barra-der">
      <?php if ($usuario): ?>
      <nav class="barra-nav" aria-label="Menú principal">
        <?= enlace_menu('index.php', 'Inicio') ?>
        <?php if ($menu): ?>
          <?php if ($con_reporte): ?><?= enlace_menu('resultado.php', 'Mi reporte') ?><?php endif; ?>
          <?= enlace_menu('historial.php', 'Mi progreso') ?>
          <?php if ($con_reporte): ?><?= enlace_menu('resultado.php#guia', 'Guía de verificación') ?><?php endif; ?>
        <?php endif; ?>
        <span class="chip-usuario" title="Tu usuario"><?= e($usuario['usuario']) ?></span>
        <form method="post" action="salir.php"><?= csrf_campo() ?><button class="btn-salir" type="submit">Salir</button></form>
      </nav>
      <?php elseif (in_array($pagina, ['index.php', 'login.php', 'crear-cuenta.php'], true)): ?>
      <nav class="barra-nav" aria-label="Cuenta">
        <?= enlace_menu('login.php', 'Iniciar sesión') ?>
        <a class="btn-salir" href="crear-cuenta.php">Registrarse</a>
      </nav>
      <?php endif; ?>
    </div>
  </div></header>
  <main id="contenido" class="container" tabindex="-1" style="max-width:1140px">
  <?php if ($envolver): ?><div class="panel"><?php endif; ?>
<?php }
function pie(): void { ?>
  <?php if (!empty($GLOBALS['_envuelto'])): ?></div><?php endif; ?>
  </main>
  <footer class="container pie" style="max-width:1140px"><span>Detecta la IA</span><span>Imágenes y audios · ¿reales o generados?</span></footer>
</body>
</html>
<?php }
