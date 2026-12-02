<?php
function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function cabecera(string $titulo): void { ?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($titulo) ?> · Detección de contenido generado con IA</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="assets/estilo.css" rel="stylesheet">
</head>
<body>
  <a class="salto" href="#contenido">Saltar al contenido</a>
  <header class="barra"><div class="container">
    <a href="index.php">
      <svg width="30" height="30" viewBox="0 0 32 32" fill="none" aria-hidden="true" focusable="false">
        <circle cx="14" cy="14" r="9" stroke="#fff" stroke-width="3"/>
        <path d="M21 21l7 7" stroke="#fff" stroke-width="3" stroke-linecap="round"/>
        <path d="M10 14.5l3 3 5-6" stroke="#fff" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
      </svg>
      <span>Real o generado con IA</span>
    </a>
  </div></header>
  <main id="contenido" class="container py-4" tabindex="-1" style="max-width:960px">
  <div class="panel">
<?php }
function pie(): void { ?>
  </div>
  </main>
  <footer class="container py-3 pie" style="max-width:960px">Grupo 6 · Universidad de las Fuerzas Armadas ESPE · Lectura y Escritura de Textos Académicos</footer>
</body>
</html>
<?php }
