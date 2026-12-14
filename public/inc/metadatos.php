<?php
// Quita los metadatos (credenciales C2PA, EXIF, XMP, ID3 y comentarios) de la copia que se ENTREGA al navegador, para que
// descargar el archivo no revele si es real o generado con IA. No recomprime: la imagen y el sonido quedan idénticos.
// Los originales (carpeta, Neon y GitHub) no se tocan. Ante un archivo con una estructura inesperada se devuelve tal cual.

function quitar_metadatos(string $d): string {
    if (strncmp($d, "\xFF\xD8", 2) === 0) return md_jpeg($d);
    if (strncmp($d, "\x89PNG\r\n\x1A\n", 8) === 0) return md_png($d);
    if (strncmp($d, 'RIFF', 4) === 0 && substr($d, 8, 4) === 'WEBP') return md_webp($d);
    return md_mp3($d);   // sin etiquetas ID3 (u otro formato) queda igual
}

/** Fuera APP1 (EXIF/XMP), APP11 (C2PA), APP13 (IPTC) y comentarios. El giro de la cámara se conserva. */
function md_jpeg(string $d): string {
    $n = strlen($d); $p = 2; $partes = ''; $giro = 1;
    while ($p + 4 <= $n) {
        if ($d[$p] !== "\xFF") return $d;
        $m = ord($d[$p + 1]);
        if ($m === 0xFF) { $p++; continue; }              // relleno
        if ($m === 0xDA) {                                // empiezan los datos de la imagen
            $exif = $giro > 1 ? "\xFF\xE1\x00\x22Exif\x00\x00MM\x00\x2A\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01" . pack('n', $giro) . "\x00\x00\x00\x00\x00\x00" : '';
            return "\xFF\xD8" . $exif . $partes . substr($d, $p);
        }
        $largo = unpack('n', substr($d, $p + 2, 2))[1];
        if ($largo < 2 || $p + 2 + $largo > $n) return $d;
        $seg = substr($d, $p, 2 + $largo);
        if ($m === 0xE1) $giro = md_giro(substr($seg, 4)) ?? $giro;
        if (!in_array($m, [0xE1, 0xEB, 0xED, 0xFE], true)) $partes .= $seg;
        $p += 2 + $largo;
    }
    return $d;
}

/** Orientación (1-8) de un bloque EXIF, o null si no la trae. */
function md_giro(string $x): ?int {
    if (strncmp($x, "Exif\0\0", 6) !== 0) return null;
    $t = substr($x, 6);
    if (strlen($t) < 8) return null;
    $be = substr($t, 0, 2) === 'MM';
    $u16 = fn(int $i): int => $i + 2 <= strlen($t) ? unpack($be ? 'n' : 'v', substr($t, $i, 2))[1] : 0;
    $ifd = unpack($be ? 'N' : 'V', substr($t, 4, 4))[1];
    for ($i = 0, $c = $u16($ifd); $i < $c && $i < 100; $i++) {
        $e = $ifd + 2 + 12 * $i;
        if ($u16($e) === 0x0112) { $o = $u16($e + 8); return $o >= 1 && $o <= 8 ? $o : null; }
    }
    return null;
}

/** Fuera los bloques de texto, EXIF, fecha y C2PA (caBX). */
function md_png(string $d): string {
    $n = strlen($d); $p = 8; $r = substr($d, 0, 8);
    while ($p + 12 <= $n) {
        $largo = unpack('N', substr($d, $p, 4))[1];
        $tipo = substr($d, $p + 4, 4);
        if ($p + 12 + $largo > $n) return $d;
        if (!in_array($tipo, ['tEXt', 'zTXt', 'iTXt', 'eXIf', 'tIME', 'caBX'], true)) $r .= substr($d, $p, 12 + $largo);
        if ($tipo === 'IEND') return $r;
        $p += 12 + $largo;
    }
    return $d;
}

/** Fuera los bloques EXIF, XMP y C2PA; se ajustan las banderas y el tamaño de la cabecera. */
function md_webp(string $d): string {
    $n = strlen($d); $p = 12; $cuerpo = 'WEBP';
    while ($p + 8 <= $n) {
        $tipo = substr($d, $p, 4);
        $largo = unpack('V', substr($d, $p + 4, 4))[1];
        $total = 8 + $largo + ($largo & 1);
        if ($p + 8 + $largo > $n) return $d;
        $bloque = substr($d, $p, $total);
        if ($tipo === 'VP8X' && $largo >= 1) $bloque[8] = chr(ord($bloque[8]) & ~0x0C);
        if (!in_array($tipo, ['EXIF', 'XMP ', 'C2PA'], true)) $cuerpo .= $bloque;
        $p += $total;
    }
    return 'RIFF' . pack('V', strlen($cuerpo)) . $cuerpo;
}

/** Fuera las etiquetas ID3 del principio (ahí van las credenciales C2PA) y la del final. */
function md_mp3(string $d): string {
    $r = $d;
    while (strlen($r) > 10 && strncmp($r, 'ID3', 3) === 0) {
        $t = 10 + ((ord($r[6]) & 127) << 21 | (ord($r[7]) & 127) << 14 | (ord($r[8]) & 127) << 7 | (ord($r[9]) & 127));
        if (ord($r[5]) & 0x10) $t += 10;                  // pie de etiqueta
        if ($t >= strlen($r)) return $d;
        $r = substr($r, $t);
    }
    if (strlen($r) > 128 && substr($r, -128, 3) === 'TAG') $r = substr($r, 0, -128);
    return $r;
}
