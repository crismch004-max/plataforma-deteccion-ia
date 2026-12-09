<?php
require __DIR__ . '/inc/auth.php';
iniciar_sesion();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_valido()) { cerrar_sesion(); }
header('Location: login.php');
exit;
