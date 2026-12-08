<?php
require __DIR__ . '/inc/sesion.php';
sesion_participante();
if ($_SERVER['REQUEST_METHOD'] === 'POST' && token_valido((string) ($_POST['token'] ?? ''))) {
    $_SESSION = [];
    session_destroy();
}
header('Location: index.php');
