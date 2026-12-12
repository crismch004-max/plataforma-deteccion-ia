<?php
// Proveedor ElevenLabs para el módulo de audios IA (inc/audios_ia.php). Las voces se identifican como "el_<voice_id>".
//
// Variables de entorno (Render):
//   ELEVENLABS_API_KEY   clave de API de ElevenLabs (nunca va en el repositorio)
//   ELEVENLABS_MODEL     opcional; por defecto eleven_multilingual_v2 (sirve para español)
//   ELEVENLABS_URL       solo para pruebas con un servidor simulado

const EL_PREFIJO = 'el_';
const EL_IDIOMA = 'es-EL';   // grupo propio en la lista de acentos: muestra las voces de la cuenta de ElevenLabs

function el_ok(): bool { return aia_env('ELEVENLABS_API_KEY') !== ''; }
function el_es_voz(string $voz): bool { return strncmp($voz, EL_PREFIJO, strlen(EL_PREFIJO)) === 0; }
function el_url(string $ruta): string { return rtrim(aia_env('ELEVENLABS_URL', 'https://api.elevenlabs.io'), '/') . $ruta; }

/** Mensaje legible de un error de la API (el formato de "detail" varía). */
function el_error(int $codigo, string $respuesta): string {
    $j = json_decode($respuesta, true);
    $d = $j['detail'] ?? null;
    $m = is_array($d) ? ($d['message'] ?? ($d[0]['msg'] ?? '')) : (is_string($d) ? $d : '');
    return 'ElevenLabs: ' . ($m !== '' ? $m : 'error HTTP ' . $codigo);
}

/** Voces disponibles en la cuenta, con el mismo formato que las de Google más un "titulo" legible. */
function el_voces(): array {
    [$c, $r] = aia_http('GET', el_url('/v1/voices'), ['xi-api-key: ' . aia_env('ELEVENLABS_API_KEY')]);
    if ($c < 200 || $c >= 300) { throw new RuntimeException(el_error($c, $r)); }
    $voces = [];
    foreach (json_decode($r, true)['voices'] ?? [] as $v) {
        if (empty($v['voice_id']) || !preg_match('/^[A-Za-z0-9]{8,60}$/', $v['voice_id'])) continue;
        $acento = (string) ($v['labels']['accent'] ?? '');
        $voces[] = ['nombre' => EL_PREFIJO . $v['voice_id'], 'idioma' => EL_IDIOMA,
                    'genero' => strtolower((string) ($v['labels']['gender'] ?? '')), 'tipo' => 'ElevenLabs',
                    'titulo' => (string) ($v['name'] ?? $v['voice_id']) . ($acento !== '' ? ' (' . $acento . ')' : '')];
    }
    usort($voces, fn($a, $b) => strcasecmp($a['titulo'], $b['titulo']));
    return $voces;
}

/** Devuelve el MP3 (44,1 kHz, 128 kbps, como los demás audios IA del banco). ElevenLabs no admite cambiar el tono. */
function el_sintetizar(string $texto, string $voz, float $velocidad): string {
    $id = substr($voz, strlen(EL_PREFIJO));
    if (!preg_match('/^[A-Za-z0-9]{8,60}$/', $id)) { throw new RuntimeException('Voz de ElevenLabs no válida.'); }
    $cuerpo = ['text' => $texto, 'model_id' => aia_env('ELEVENLABS_MODEL', 'eleven_multilingual_v2'),
               'voice_settings' => ['stability' => 0.5, 'similarity_boost' => 0.75, 'speed' => min(1.2, max(0.7, $velocidad))]];
    [$c, $r] = aia_http('POST', el_url('/v1/text-to-speech/' . $id . '?output_format=mp3_44100_128'),
                        ['xi-api-key: ' . aia_env('ELEVENLABS_API_KEY'), 'Content-Type: application/json', 'Accept: audio/mpeg'],
                        json_encode($cuerpo, JSON_UNESCAPED_UNICODE), 90);
    if ($c < 200 || $c >= 300) { throw new RuntimeException(el_error($c, $r)); }
    if ($r === '') { throw new RuntimeException('ElevenLabs no devolvió audio.'); }
    return $r;
}
