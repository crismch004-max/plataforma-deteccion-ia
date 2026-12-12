<?php
return [
    'rangos' => [
        ['desde' => 1,  'hasta' => 50,  'etiqueta' => 'ia'],
        ['desde' => 51, 'hasta' => 100, 'etiqueta' => 'real'],
    ],
    'tipos' => [
        'imagen' => [
            'carpeta' => 'imagenes',
            'prefijo' => 'IMG',
            'extensiones' => ['jpg', 'jpeg', 'png', 'webp'],
            'categoria' => 'Otro',
            'herramienta' => ['ia' => 'ChatGPT', 'real' => 'Fuente: (indicar)'],
            'por_test' => 10,
            // Cupos por etiqueta (IA y real) dentro de cada test, según items.subtipo. Si faltan ítems de un subtipo,
            // el test se completa con otros ítems del mismo tipo y etiqueta. Quitar esta línea desactiva los cupos.
            'subtipos' => ['rostro' => 2, 'otro' => 3],
        ],
        'audio' => [
            'carpeta' => 'audios',
            'prefijo' => 'AUD',
            'extensiones' => ['mp3', 'wav', 'ogg', 'm4a'],
            'categoria' => 'Audio',
            'herramienta' => ['ia' => 'ElevenLabs', 'real' => 'Grabación propia'],
            'por_test' => 10,
        ],
    ],
];
