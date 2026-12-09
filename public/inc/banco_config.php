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
