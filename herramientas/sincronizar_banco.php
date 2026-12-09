<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__ . '/../public/inc/db.php';
require __DIR__ . '/../public/inc/banco.php';
$r = sincronizar_banco(db());
echo "Nuevos: {$r['nuevos']}, actualizados: {$r['actualizados']}, desactivados: {$r['desactivados']}\n";
foreach ($r['avisos'] as $a) { echo "Aviso: $a\n"; }
