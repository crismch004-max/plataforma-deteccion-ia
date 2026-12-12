<?php
return [
    'rangos' => [
        ['desde' => 1,  'hasta' => 50,  'etiqueta' => 'ia'],
        ['desde' => 51, 'hasta' => 100, 'etiqueta' => 'real'],
        // Continuación cuando se agoten los anteriores (el módulo de audios IA pasa de 050 a 101, y de 150 a 201...).
        ['desde' => 101, 'hasta' => 150, 'etiqueta' => 'ia'],
        ['desde' => 151, 'hasta' => 200, 'etiqueta' => 'real'],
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
