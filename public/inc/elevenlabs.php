<?php
// Proveedor ElevenLabs para el módulo de audios IA (inc/audios_ia.php). Las voces se identifican como "el_<voice_id>".
//
// Variables de entorno (Render):
//   ELEVENLABS_API_KEY   clave de API de ElevenLabs (nunca va en el repositorio)
//   ELEVENLABS_MODEL     opcional; modelo preseleccionado (por defecto eleven_v4)
//   ELEVENLABS_URL       solo para pruebas con un servidor simulado

const EL_PREFIJO = 'el_';
const EL_IDIOMA = 'es-EL';   // grupo propio en la lista de acentos: muestra las voces de la cuenta de ElevenLabs

// Modelos: solo v4 y v3 entienden etiquetas de emoción escritas en el texto.
const EL_MODELOS = [
    'eleven_v4'              => 'Eleven v4: con emociones (sin control de velocidad)',
    'eleven_v3'              => 'Eleven v3: con emociones y velocidad',
    'eleven_multilingual_v2' => 'Multilingual v2: estable, sin etiquetas de emoción',
];
/** clave => [botón, etiqueta que se antepone al texto, estabilidad sugerida, velocidad sugerida] */
const EL_EMOCIONES = [
    'neutral'     => ['Neutral',     '',            0.5,  1.0],
    'alegre'      => ['Alegre',      '[happy]',     0.35, 1.05],
    'triste'      => ['Triste',      '[sad]',       0.4,  0.9],
    'serio'       => ['Serio',       '[serious]',   0.75, 0.95],
    'enojado'     => ['Enojado',     '[angry]',     0.25, 1.08],
    'sorprendido' => ['Sorprendido', '[surprised]', 0.3,  1.05],
    'tranquilo'   => ['Tranquilo',   '[calm]',      0.7,  0.92],
];
/** Forma de hablar, se puede combinar con la emoción. */
const EL_FORMAS = [
    ''           => ['Normal', ''],
    'emocionado' => ['Con entusiasmo', '[excited]'],
    'susurro'    => ['Susurrando', '[whispers]'],
    'suspiro'    => ['Con un suspiro', '[sighs]'],
    'risa'       => ['Riendo', '[laughs]'],
    'curioso'    => ['Con curiosidad', '[curious]'],
    'ironia'     => ['Con ironía', '[sarcastic]'],
];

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

function el_get(string $ruta): array { return aia_http('GET', el_url($ruta), ['xi-api-key: ' . aia_env('ELEVENLABS_API_KEY')]); }

/** Plan de la cuenta ("free", "starter"...). Devuelve '' si la clave no tiene permiso para consultarlo. */
function el_plan(): string {
    try { [$c, $r] = el_get('/v1/user/subscription'); } catch (Throwable $ex) { return ''; }
    return ($c >= 200 && $c < 300) ? strtolower((string) (json_decode($r, true)['tier'] ?? '')) : '';
}

/** 0 = español latinoamericano, 1 = otro español, 2 = sin español declarado. */
function el_orden_idioma(array $v): int {
    $acento = strtolower((string) ($v['labels']['accent'] ?? ''));
    if (preg_match('/latin|mexic|colombi|argentin|chile|peru|venezu|ecuad/', $acento)) return 0;
    $es = str_starts_with(strtolower((string) ($v['labels']['language'] ?? '')), 'es');
    foreach ($v['verified_languages'] ?? [] as $l) {
        if (!str_starts_with(strtolower((string) ($l['language'] ?? '')), 'es')) continue;
        if (preg_match('/^es[-_](MX|US|AR|CO|CL|PE|VE|EC|419)$/i', (string) ($l['locale'] ?? ''))
            || preg_match('/latin|mexic|colombi|argentin|chile|peru|venezu|ecuad/i', (string) ($l['accent'] ?? ''))) return 0;
        $es = true;
    }
    return $es ? 1 : 2;
}

/** Todas las voces de la cuenta (lista paginada /v2/voices), con las latinoamericanas primero. */
function el_voces(): array {
    $lista = []; $pagina = '';
    for ($i = 0; $i < 10; $i++) {
        [$c, $r] = el_get('/v2/voices?page_size=100' . ($pagina !== '' ? '&next_page_token=' . rawurlencode($pagina) : ''));
        if ($c < 200 || $c >= 300) { throw new RuntimeException(el_error($c, $r)); }
        $j = json_decode($r, true);
        $lista = array_merge($lista, $j['voices'] ?? []);
        $pagina = (string) ($j['next_page_token'] ?? '');
        if (empty($j['has_more']) || $pagina === '') break;
    }
    $gratis = el_plan() === 'free';
    $voces = [];
    foreach ($lista as $v) {
        if (empty($v['voice_id']) || !preg_match('/^[A-Za-z0-9]{8,60}$/', $v['voice_id'])) continue;
        $et = is_array($v['labels'] ?? null) ? $v['labels'] : [];
        $orden = el_orden_idioma($v);
        // Las voces de la biblioteca (de otras personas) no se pueden usar por API con el plan gratuito.
        $biblioteca = in_array($v['category'] ?? '', ['professional', 'famous', 'high_quality'], true) && empty($v['is_owner']);
        $muestra = (string) ($v['preview_url'] ?? '');
        foreach ($v['verified_languages'] ?? [] as $l) {
            if (str_starts_with(strtolower((string) ($l['language'] ?? '')), 'es') && !empty($l['preview_url'])) { $muestra = $l['preview_url']; break; }
        }
        $detalle = array_filter([
            'Acento' => $et['accent'] ?? '', 'Edad' => $et['age'] ?? '', 'Uso' => $et['use_case'] ?? '',
            'Estilo' => $et['descriptive'] ?? ($et['description'] ?? ''), 'Categoría' => $v['category'] ?? '',
        ]);
        $texto = implode(' · ', array_map(fn($k, $x) => "$k: $x", array_keys($detalle), $detalle));
        if (!empty($v['description'])) $texto .= '. ' . $v['description'];
        $voces[] = ['nombre' => EL_PREFIJO . $v['voice_id'], 'idioma' => EL_IDIOMA,
                    'genero' => strtolower((string) ($et['gender'] ?? '')), 'tipo' => 'ElevenLabs',
                    'titulo' => ($orden === 0 ? '★ ' : '') . (string) ($v['name'] ?? $v['voice_id']) . (!empty($et['accent']) ? ' (' . $et['accent'] . ')' : ''),
                    'orden' => $orden, 'info' => $texto, 'muestra' => str_starts_with($muestra, 'https://') ? $muestra : '',
                    'disponible' => !$biblioteca ? 'si' : ($gratis ? 'no' : 'pago'), 'plan_gratis' => $gratis];
    }
    usort($voces, fn($a, $b) => [$a['disponible'] === 'no', $a['orden']] <=> [$b['disponible'] === 'no', $b['orden']] ?: strcasecmp($a['titulo'], $b['titulo']));
    return $voces;
}

function el_modelo_defecto(): string {
    $m = aia_env('ELEVENLABS_MODEL');
    return isset(EL_MODELOS[$m]) ? $m : 'eleven_v4';
}

/** Valida las opciones de interpretación que llegan del formulario. */
function el_opciones(array $in): array {
    $n = fn(string $k, float $d): float => isset($in[$k]) && is_numeric($in[$k]) ? min(1.0, max(0.0, (float) $in[$k])) : $d;
    $lista = fn(string $k, array $ok, string $d): string => is_string($in[$k] ?? null) && array_key_exists($in[$k], $ok) ? $in[$k] : $d;
    return ['modelo' => $lista('modelo', EL_MODELOS, el_modelo_defecto()), 'emocion' => $lista('emocion', EL_EMOCIONES, 'neutral'),
            'forma' => $lista('forma', EL_FORMAS, ''), 'estabilidad' => $n('estabilidad', 0.5), 'similitud' => $n('similitud', 0.75), 'estilo' => $n('estilo', 0.0)];
}

/** Etiquetas que se anteponen al texto (solo en los modelos que las entienden). */
function el_etiquetas(array $op): string {
    if ($op['modelo'] === 'eleven_multilingual_v2') return '';
    $t = trim(EL_EMOCIONES[$op['emocion']][1] . ' ' . EL_FORMAS[$op['forma']][1]);
    return $t === '' ? '' : $t . ' ';
}

/** Solo los parámetros que admite cada modelo. */
function el_ajustes(array $op, float $velocidad): array {
    $s = ['stability' => $op['estabilidad'], 'similarity_boost' => $op['similitud']];
    if ($op['modelo'] === 'eleven_v3') { $s['stability'] = round($s['stability'] * 2) / 2; }   // v3: 0, 0.5 o 1
    if ($op['modelo'] !== 'eleven_v4') { $s['speed'] = min(1.2, max(0.7, $velocidad)); }
    if ($op['modelo'] === 'eleven_multilingual_v2') { $s['style'] = $op['estilo']; }
    return $s;
}

function el_resumen(array $op, float $velocidad): string {
    $s = el_ajustes($op, $velocidad);
    $t = [$op['modelo'], 'emoción ' . $op['emocion']];
    if ($op['forma'] !== '') $t[] = 'forma ' . $op['forma'];
    $t[] = 'estabilidad ' . $s['stability'];
    $t[] = 'similitud ' . $s['similarity_boost'];
    if (isset($s['style'])) $t[] = 'estilo ' . $s['style'];
    if (isset($s['speed'])) $t[] = 'velocidad ' . $s['speed'];
    return implode(', ', $t);
}

/** Devuelve el MP3 (44,1 kHz, 128 kbps, como los demás audios IA del banco). ElevenLabs no admite cambiar el tono. */
function el_sintetizar(string $texto, string $voz, float $velocidad, ?array $op = null): string {
    $op = $op ?? el_opciones([]);
    $id = substr($voz, strlen(EL_PREFIJO));
    if (!preg_match('/^[A-Za-z0-9]{8,60}$/', $id)) { throw new RuntimeException('Voz de ElevenLabs no válida.'); }
    $cuerpo = ['text' => $texto, 'model_id' => $op['modelo'], 'voice_settings' => el_ajustes($op, $velocidad)];
    [$c, $r] = aia_http('POST', el_url('/v1/text-to-speech/' . $id . '?output_format=mp3_44100_128'),
                        ['xi-api-key: ' . aia_env('ELEVENLABS_API_KEY'), 'Content-Type: application/json', 'Accept: audio/mpeg'],
                        json_encode($cuerpo, JSON_UNESCAPED_UNICODE), 90);
    if ($c < 200 || $c >= 300) { throw new RuntimeException(el_error($c, $r)); }
    if ($r === '') { throw new RuntimeException('ElevenLabs no devolvió audio.'); }
    return $r;
}
