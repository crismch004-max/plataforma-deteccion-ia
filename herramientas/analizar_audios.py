#!/usr/bin/env python3
"""Análisis acústico exploratorio de los audios del banco (real vs. generado por IA).

NO modifica los originales de public/items/audios/ (solo los lee). Para compararlos bajo los mismos parámetros crea,
fuera de public/, una copia normalizada de cada audio: WAV mono, 44,1 kHz, 16 bits, volumen homogeneo (-20 LUFS).
Qué produce en herramientas/salida_audio/ (todo reproducible, no se despliega):
  audios_normalizados/AUD-xxx.wav    copias para analizar (los originales no se tocan)
  analisis_audios.csv                una fila por audio con sus rasgos
  resumen_descriptivo.csv            por rasgo y clase: n, mediana, minimo, maximo, media
  figuras/distribuciones.png         cada audio como un punto, por rasgo y clase
  figuras/espectrogramas.png         espectrograma de los 22 audios
  informe_audios.txt                 resumen y avisos
  cargar_analisis_audios.sql         para cargar los resultados en Neon (tras sql/migracion_p2.sql)

Rasgos del ARCHIVO ORIGINAL (formato): códec, canales, frecuencia de muestreo, bitrate, duración, volumen (LUFS), pico.
Rasgos de la SEÑAL (sobre la copia normalizada): F0, HNR, jitter, shimmer, centroide, rolloff, planitud, pausas, ritmo.
Con tan pocos audios el análisis es DESCRIPTIVO y EXPLORATORIO: no permite concluir qué distingue la voz real de la sintética.

Requisitos:  ffmpeg y ffprobe instalados, y   pip install librosa praat-parselmouth matplotlib pandas numpy scipy soundfile
Uso:         python herramientas/analizar_audios.py [--items public/items/audios] [--salida herramientas/salida_audio]
"""
import argparse, json, os, re, subprocess, sys, warnings
warnings.filterwarnings('ignore')

import numpy as np
import pandas as pd
import soundfile as sf
import librosa
import parselmouth
from parselmouth.praat import call
from scipy.signal import find_peaks
import matplotlib
matplotlib.use('Agg')
import matplotlib.pyplot as plt

RANGOS = [(1, 50, 'ia'), (51, 100, 'real')]   # misma convención que public/inc/banco_config.php
LUFS_OBJETIVO, PICO_MAX, SR = -20.0, -2.0, 44100
VERSION = 1


def etiqueta(numero):
    return next((e for d, h, e in RANGOS if d <= numero <= h), None)


def ejecutar(cmd):
    return subprocess.run(cmd, capture_output=True, text=True, check=False)


def sonda(ruta):
    r = ejecutar(['ffprobe', '-v', 'error', '-select_streams', 'a:0', '-show_entries',
                  'format=format_name,duration,bit_rate:stream=codec_name,sample_rate,channels', '-of', 'json', ruta])
    d = json.loads(r.stdout)
    f, s = d['format'], d['streams'][0]
    return {'codec': s.get('codec_name'), 'contenedor': f.get('format_name', '').split(',')[0],
            'canales': int(s.get('channels', 0)), 'frecuencia_muestreo_hz': int(s.get('sample_rate', 0)),
            'bitrate_kbps': round(int(f.get('bit_rate', 0)) / 1000, 1), 'duracion_s': round(float(f.get('duration', 0)), 3)}


def normalizar(origen, destino):
    """Normalización de volumen en dos pasadas (loudnorm, lineal) a WAV mono 44,1 kHz. Devuelve la medición del original."""
    r = ejecutar(['ffmpeg', '-hide_banner', '-nostats', '-i', origen, '-af',
                  f'loudnorm=I={LUFS_OBJETIVO}:TP={PICO_MAX}:LRA=11:print_format=json', '-f', 'null', '-'])
    m = re.search(r'\{[^{}]*"input_i"[^{}]*\}', r.stderr, re.S)
    med = json.loads(m.group(0))
    filtro = (f'loudnorm=I={LUFS_OBJETIVO}:TP={PICO_MAX}:LRA=11:measured_I={med["input_i"]}:measured_TP={med["input_tp"]}:'
              f'measured_LRA={med["input_lra"]}:measured_thresh={med["input_thresh"]}:offset={med["target_offset"]}:linear=true')
    r2 = ejecutar(['ffmpeg', '-hide_banner', '-y', '-i', origen, '-af', filtro, '-ac', '1', '-ar', str(SR), '-c:a', 'pcm_s16le', destino])
    if r2.returncode != 0:
        raise RuntimeError('ffmpeg falló con ' + origen + ': ' + r2.stderr[-300:])
    return {'lufs_original': float(med['input_i']), 'pico_original_db': float(med['input_tp']), 'lra_original': float(med['input_lra'])}


def rasgos(ruta_wav):
    y, sr = sf.read(ruta_wav, dtype='float32')
    dur = len(y) / sr
    # Habla frente a silencio (relativo al máximo de la propia señal, ya normalizada)
    tramos = librosa.effects.split(y, top_db=30, frame_length=2048, hop_length=512)
    habla = sum(int(b - a) for a, b in tramos) / sr
    pausas = [(tramos[i + 1][0] - tramos[i][1]) / sr for i in range(len(tramos) - 1)]
    pausas = [p for p in pausas if p >= 0.2]
    ini = tramos[0][0] / sr if len(tramos) else dur
    fin = (len(y) - tramos[-1][1]) / sr if len(tramos) else 0.0
    # Espectro, solo en tramos con habla
    S = np.abs(librosa.stft(y, n_fft=2048, hop_length=512))
    rms = librosa.feature.rms(S=S, frame_length=2048)[0]
    rms_db = 20 * np.log10(np.maximum(rms, 1e-8))
    act = rms_db > (rms_db.max() - 35)
    cent = librosa.feature.spectral_centroid(S=S, sr=sr)[0][act]
    r95 = librosa.feature.spectral_rolloff(S=S, sr=sr, roll_percent=0.95)[0][act]
    r99 = librosa.feature.spectral_rolloff(S=S, sr=sr, roll_percent=0.99)[0][act]
    plan = librosa.feature.spectral_flatness(S=S)[0][act]
    # Voz con Praat
    snd = parselmouth.Sound(ruta_wav)
    pit = snd.to_pitch(time_step=0.01, pitch_floor=75, pitch_ceiling=500)
    f0 = pit.selected_array['frequency']; f0v = f0[f0 > 0]
    hnr = np.nan
    try:
        h = snd.to_harmonicity_cc(time_step=0.01, minimum_pitch=75)
        hv = h.values[0]; hv = hv[hv > -200]; hnr = float(np.mean(hv)) if len(hv) else np.nan
    except Exception:
        pass
    jit = shi = np.nan
    try:
        pp = call(snd, 'To PointProcess (periodic, cc)', 75, 500)
        jit = float(call(pp, 'Get jitter (local)', 0, 0, 0.0001, 0.02, 1.3))
        shi = float(call([snd, pp], 'Get shimmer (local)', 0, 0, 0.0001, 0.02, 1.3, 1.6))
    except Exception:
        pass
    # Núcleos silábicos aproximados (picos de intensidad con voz), por segundo de habla
    nuc = np.nan
    try:
        it = snd.to_intensity(minimum_pitch=75, time_step=0.01)
        I = it.values[0]; t = it.xs()
        pk, _ = find_peaks(I, height=np.median(I) + 2, prominence=2.0, distance=8)
        con_voz = [p for p in pk if pit.get_value_at_time(t[p]) == pit.get_value_at_time(t[p]) and pit.get_value_at_time(t[p]) > 0]
        nuc = len(con_voz) / habla if habla > 0 else np.nan
    except Exception:
        pass
    q = lambda a, p: float(np.percentile(a, p)) if len(a) else np.nan
    return {
        'f0_mediana_hz': q(f0v, 50), 'f0_media_hz': float(np.mean(f0v)) if len(f0v) else np.nan, 'f0_sd_hz': float(np.std(f0v)) if len(f0v) else np.nan,
        'f0_p5_hz': q(f0v, 5), 'f0_p95_hz': q(f0v, 95), 'fraccion_sonora': float(len(f0v) / len(f0)) if len(f0) else np.nan,
        'hnr_db': hnr, 'jitter_local': jit, 'shimmer_local': shi,
        'centroide_hz': float(np.mean(cent)), 'rolloff95_hz': float(np.median(r95)), 'rolloff99_hz': float(np.median(r99)),
        'planitud_espectral_db': float(10 * np.log10(max(np.mean(plan), 1e-12))),
        'proporcion_habla': float(habla / dur), 'pausas_n': len(pausas), 'pausa_media_s': float(np.mean(pausas)) if pausas else 0.0,
        'silencio_inicial_s': float(ini), 'silencio_final_s': float(fin), 'nucleos_por_s_habla': nuc,
    }


FORMATO = ['duracion_s', 'bitrate_kbps', 'canales', 'frecuencia_muestreo_hz', 'lufs_original', 'pico_original_db', 'rolloff99_hz']


def mejor_corte(df, c):
    """Descriptivo: con un único corte en el rasgo c, ¿cuántos audios quedarían bien clasificados? (se elige con los mismos datos,
    por eso exagera lo que ocurriría con audios nuevos)."""
    v = df[c].astype(float).values; real = (df.etiqueta == 'real').values
    cand = np.unique(v); cortes = (cand[:-1] + cand[1:]) / 2 if len(cand) > 1 else cand
    mejor = (0, None, None)
    for t in cortes:
        for sentido in ('mayor_real', 'mayor_ia'):
            pred_real = v > t if sentido == 'mayor_real' else v <= t
            ok = int((pred_real == real).sum())
            if ok > mejor[0]: mejor = (ok, t, sentido)
    return mejor
ETIQ = {'ia': 'IA', 'real': 'Real'}
GRAFICAR = [('duracion_s', 'Duración (s)'), ('bitrate_kbps', 'Bitrate del archivo (kbps)'), ('lufs_original', 'Volumen original (LUFS)'),
            ('rolloff99_hz', 'Ancho de banda (rolloff 99 %, Hz)'), ('f0_mediana_hz', 'F0 mediana (Hz)'), ('f0_sd_hz', 'F0 desviación (Hz)'),
            ('hnr_db', 'Relación armónico-ruido (dB)'), ('centroide_hz', 'Centroide espectral (Hz)'),
            ('proporcion_habla', 'Proporción de habla'), ('pausas_n', 'Pausas ≥ 0,2 s (n)'), ('nucleos_por_s_habla', 'Núcleos silábicos / s de habla (aprox.)'),
            ('planitud_espectral_db', 'Planitud espectral (dB)')]


def figuras(df, carpeta, normalizados):
    os.makedirs(carpeta, exist_ok=True)
    col = {'ia': '#1f6fb4', 'real': '#d9701b'}; mk = {'ia': 'o', 'real': 's'}
    fig, axs = plt.subplots(3, 4, figsize=(15, 9.5))
    rng = np.random.default_rng(7)
    for ax, (c, tit) in zip(axs.ravel(), GRAFICAR):
        for i, et in enumerate(['ia', 'real']):
            v = df[df.etiqueta == et][c].dropna()
            ax.scatter(i + rng.uniform(-0.12, 0.12, len(v)), v, c=col[et], marker=mk[et], s=38, alpha=0.85, edgecolor='white', linewidth=0.5)
            if len(v):
                ax.hlines(v.median(), i - 0.28, i + 0.28, colors='black', linewidth=1.6)
        ax.set_xticks([0, 1]); ax.set_xticklabels([f'IA (n={int((df.etiqueta=="ia").sum())})', f'Real (n={int((df.etiqueta=="real").sum())})'])
        ax.set_xlim(-0.6, 1.6); ax.set_title(tit, fontsize=10); ax.grid(axis='y', alpha=0.25)
    fig.suptitle('Audios del banco: cada punto es un audio; la línea negra es la mediana de su grupo\n'
                 'Exploratorio y descriptivo (n pequeño): no permite concluir qué distingue a una voz real de una sintética. Si un grupo tiene dos conjuntos, la mediana puede caer entre ambos', fontsize=11)
    fig.tight_layout(rect=[0, 0, 1, 0.94]); fig.savefig(os.path.join(carpeta, 'distribuciones.png'), dpi=130); plt.close(fig)

    filas = int(np.ceil(len(df) / 4))
    fig, axs = plt.subplots(filas, 4, figsize=(15, 2.5 * filas))
    for ax in axs.ravel():
        ax.axis('off')
    for ax, (_, f) in zip(axs.ravel(), df.iterrows()):
        y, sr = sf.read(os.path.join(normalizados, f['codigo'] + '.wav'), dtype='float32')
        M = librosa.power_to_db(librosa.feature.melspectrogram(y=y, sr=sr, n_fft=2048, hop_length=512, n_mels=96, fmax=16000), ref=np.max)
        ax.axis('on'); ax.imshow(M, origin='lower', aspect='auto', cmap='magma', vmin=-80, vmax=0, extent=[0, len(y) / sr, 0, 16])
        ax.set_title(f"{f['codigo']} · {ETIQ[f['etiqueta']]} · {f['duracion_s']:.1f} s", fontsize=9, color=col[f['etiqueta']])
        ax.set_yticks([0, 8, 16]); ax.tick_params(labelsize=7)
    fig.supylabel('Frecuencia (kHz)', fontsize=9); fig.supxlabel('Tiempo (s). Copias normalizadas', fontsize=9)
    fig.tight_layout(); fig.savefig(os.path.join(carpeta, 'espectrogramas.png'), dpi=110); plt.close(fig)


TIPOS_SQL = {'version_analisis': 'INTEGER', 'codec': 'TEXT', 'contenedor': 'TEXT', 'canales': 'INTEGER',
             'frecuencia_muestreo_hz': 'INTEGER', 'pausas_n': 'INTEGER'}   # el resto: DOUBLE PRECISION


def sql_carga(df, ruta):
    """SQL autosuficiente para Neon: crea o completa la tabla si hace falta, carga los resultados y muestra una comprobación."""
    cols = [c for c in df.columns if c not in ('etiqueta', 'codigo')]
    tipo = lambda c: TIPOS_SQL.get(c, 'DOUBLE PRECISION')
    def v(c, x):
        t = tipo(c)
        if t == 'TEXT': return "'" + str(x).replace("'", "''") + "'::text"
        if x is None or (isinstance(x, float) and np.isnan(x)): return 'NULL::' + t.lower()
        return (str(int(x)) if t == 'INTEGER' else repr(round(float(x), 6))) + '::' + t.lower()
    with open(ruta, 'w', encoding='utf-8') as f:
        f.write('-- Generado por herramientas/analizar_audios.py. Se puede ejecutar completo y más de una vez.\n')
        f.write('-- Requisito: la tabla items ya tiene los audios (sincroniza el banco antes: abre items.php o ejecuta herramientas/sincronizar_banco.php).\n\n')
        f.write('CREATE TABLE IF NOT EXISTS item_audio_analisis (item_id INTEGER PRIMARY KEY REFERENCES items(id) ON DELETE CASCADE);\n')
        for c in cols:
            f.write(f'ALTER TABLE item_audio_analisis ADD COLUMN IF NOT EXISTS {c} {tipo(c)};\n')
        f.write('ALTER TABLE item_audio_analisis ADD COLUMN IF NOT EXISTS analizado_en TIMESTAMPTZ NOT NULL DEFAULT now();\n')
        f.write('CREATE UNIQUE INDEX IF NOT EXISTS item_audio_analisis_item_idx ON item_audio_analisis (item_id);\n\n')
        for _, r in df.iterrows():
            vals = ', '.join(v(c, r[c]) for c in cols)
            sets = ', '.join(f'{c} = EXCLUDED.{c}' for c in cols)
            f.write(f"INSERT INTO item_audio_analisis (item_id, {', '.join(cols)})\n"
                    f"  SELECT id, {vals} FROM items WHERE codigo = '{r['codigo']}'\n"
                    f"  ON CONFLICT (item_id) DO UPDATE SET {sets}, analizado_en = now();\n")
        f.write("\n-- Comprobación: todos los audios deben aparecer con cargado = true\n")
        f.write("SELECT i.codigo, a.item_id IS NOT NULL AS cargado FROM items i LEFT JOIN item_audio_analisis a ON a.item_id = i.id\n"
                "  WHERE i.tipo = 'audio' AND i.activo ORDER BY i.codigo;\n")


def main():
    base = os.path.dirname(os.path.abspath(__file__))
    ap = argparse.ArgumentParser()
    ap.add_argument('--items', default=os.path.join(base, '..', 'public', 'items', 'audios'))
    ap.add_argument('--salida', default=os.path.join(base, 'salida_audio'))
    a = ap.parse_args()
    norm = os.path.join(a.salida, 'audios_normalizados'); os.makedirs(norm, exist_ok=True)
    filas = []
    for nombre in sorted(os.listdir(a.items)):
        m = re.match(r'^(\d{1,4})\.(\w+)$', nombre)
        if not m or etiqueta(int(m.group(1))) is None:
            continue
        n = int(m.group(1)); codigo = f'AUD-{n:03d}'; origen = os.path.join(a.items, nombre)
        print('Analizando', codigo, '...', flush=True)
        f = {'codigo': codigo, 'etiqueta': etiqueta(n), 'version_analisis': VERSION}
        f.update(sonda(origen))
        f.update(normalizar(origen, os.path.join(norm, codigo + '.wav')))
        f.update(rasgos(os.path.join(norm, codigo + '.wav')))
        filas.append(f)
    if not filas:
        sys.exit('No se encontraron audios en ' + a.items)
    df = pd.DataFrame(filas)
    df.to_csv(os.path.join(a.salida, 'analisis_audios.csv'), index=False, encoding='utf-8-sig')
    num = [c for c in df.columns if c not in ('codigo', 'etiqueta', 'codec', 'contenedor', 'version_analisis')]
    res = []
    for c in num:
        for et in ('ia', 'real'):
            v = df[df.etiqueta == et][c].dropna()
            res.append({'rasgo': c, 'clase': et, 'n': len(v), 'mediana': v.median(), 'minimo': v.min(), 'maximo': v.max(), 'media': v.mean()})
    pd.DataFrame(res).to_csv(os.path.join(a.salida, 'resumen_descriptivo.csv'), index=False, encoding='utf-8-sig')
    figuras(df, os.path.join(a.salida, 'figuras'), norm)
    sql_carga(df, os.path.join(a.salida, 'cargar_analisis_audios.sql'))

    L = ['ANÁLISIS ACÚSTICO EXPLORATORIO DE LOS AUDIOS DEL BANCO',
         f'Audios: {len(df)} (IA: {(df.etiqueta=="ia").sum()}, reales: {(df.etiqueta=="real").sum()}). Los originales no se modificaron;',
         f'el análisis de la señal se hizo sobre copias WAV mono {SR} Hz normalizadas a {LUFS_OBJETIVO:g} LUFS.', '',
         'RASGOS DE FORMATO EN LOS QUE LOS GRUPOS NO SE SOLAPAN (cada grupo ocupa un rango distinto):']
    hay = False
    for c in FORMATO:
        ia, re_ = df[df.etiqueta == 'ia'][c], df[df.etiqueta == 'real'][c]
        if ia.max() < re_.min() or re_.max() < ia.min():
            hay = True; L.append(f'  - {c}: IA {ia.min():g} a {ia.max():g}  |  real {re_.min():g} a {re_.max():g}')
    if not hay: L.append('  (ninguno: en cada rasgo los rangos de IA y real se solapan en parte)')
    L += ['', 'PISTAS DE FORMATO: con UN solo corte, cuántos de los ' + str(len(df)) + ' audios quedarían bien clasificados',
          '(sin mirar la voz; el corte se eligió con estos mismos audios, así que exagera lo que pasaría con audios nuevos):']
    for c in FORMATO:
        ok, t, sentido = mejor_corte(df, c)
        if t is not None:
            L.append(f"  - {c}: corte en {t:.4g}, \"{'mayor = real' if sentido == 'mayor_real' else 'mayor = IA'}\" -> {ok} de {len(df)} ({100 * ok / len(df):.0f} %)")
    reales = df[df.etiqueta == 'real']
    L.append(f"  - Códec/bitrate: {int((reales.codec == 'opus').sum())} de {len(reales)} reales están en Opus (~15-20 kbps) y ningún audio IA lo está.")
    L.append(f"  - Duración: {int((df.duracion_s > df[df.etiqueta == 'ia'].duracion_s.max()).sum())} audios superan la duración del IA más largo ({df[df.etiqueta == 'ia'].duracion_s.max():.1f} s); todos son reales.")
    L += ['', 'Lectura: si un rasgo de formato separa por completo a los grupos, ese rasgo por sí solo permite adivinar la clase,',
          'sin escuchar la voz. Conviene igualarlo (duración, códec, volumen) al agregar audios nuevos antes de analizar la voz.',
          'F0, HNR, jitter y shimmer dependen sobre todo de quién habla (sexo, edad) y del micrófono; con pocos hablantes',
          'por grupo no se pueden atribuir a "ser IA" o "ser real". Todo lo anterior es descriptivo; no hay pruebas de hipótesis.',
          '', 'Medianas por grupo:']
    for c in ['duracion_s', 'bitrate_kbps', 'lufs_original', 'f0_mediana_hz', 'hnr_db', 'centroide_hz', 'rolloff99_hz', 'proporcion_habla', 'pausas_n', 'nucleos_por_s_habla']:
        L.append(f"  {c:22} IA {df[df.etiqueta=='ia'][c].median():10.2f}   real {df[df.etiqueta=='real'][c].median():10.2f}")
    open(os.path.join(a.salida, 'informe_audios.txt'), 'w', encoding='utf-8').write('\n'.join(L) + '\n')
    print('\n'.join(L)); print('\nListo. Resultados en', os.path.abspath(a.salida))


if __name__ == '__main__':
    main()
