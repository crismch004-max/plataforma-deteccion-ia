#!/usr/bin/env python3
"""Revisión de procedencia de las imágenes del banco (solo lectura; no modifica archivos ni la base de datos).

Lee el manifiesto C2PA de cada imagen (credenciales de contenido que incluyen ChatGPT, Gemini y otras herramientas)
y resume quién lo firmó, si la firma es íntegra y qué acciones declara (creada, editada, convertida...).
Uso:   pip install c2pa-python
       python herramientas/revisar_c2pa.py [-o revision_imagenes.txt]

Cómo leer el resultado:
  - "creada con IA" = acción c2pa.created con tipo de fuente trainedAlgorithmicMedia.
  - "editada" = c2pa.edited / c2pa.opened sobre un original; el contenido puede ser real y estar retocado.
  - "sin manifiesto" = no hay metadatos de origen. NO prueba que sea real: se pierden al recortar, capturar o recomprimir.
  - Una firma "Valid" con aviso signingCredential.untrusted solo significa que la lista de emisores de confianza no está
    configurada en este equipo; el contenido firmado no fue alterado.
La etiqueta correcta (real / IA) la confirma una persona del equipo con evidencia de origen (foto original, prompt, fecha).
"""
import argparse, json, os, re, sys

try:
    import c2pa
except ImportError:
    sys.exit('Falta la librería: pip install c2pa-python')

RAIZ = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', 'public', 'items', 'imagenes')
RANGOS = [(1, 50, 'ia'), (51, 100, 'real')]   # misma convención que public/inc/banco_config.php


def etiqueta(numero):
    return next((e for d, h, e in RANGOS if d <= numero <= h), '?')


def revisar(ruta):
    try:
        m = json.loads(c2pa.Reader(ruta).json())
    except Exception as ex:
        return {'manifiesto': False, 'detalle': 'sin manifiesto C2PA'}
    man = m['manifests'][m['active_manifest']]
    acciones = []
    for a in man.get('assertions', []):
        if a['label'].startswith('c2pa.actions'):
            for x in a['data'].get('actions', []):
                fuente = (x.get('digitalSourceType') or '').rsplit('/', 1)[-1]
                agente = x.get('softwareAgent')
                agente = agente if isinstance(agente, str) else (agente or {}).get('name')
                acciones.append((x.get('action', ''), fuente, agente))
    info = (man.get('claim_generator_info') or [{}])[0].get('name', '')
    firmante = (man.get('signature_info') or {}).get('issuer', '')
    fecha = ((man.get('signature_info') or {}).get('time') or '')[:10]
    ia = any(a == 'c2pa.created' and f == 'trainedAlgorithmicMedia' for a, f, _ in acciones)
    mejora = any(f in ('algorithmicallyEnhanced', 'compositeWithTrainedAlgorithmicMedia') or (a == 'c2pa.edited' and f == 'trainedAlgorithmicMedia') for a, f, _ in acciones)
    return {'manifiesto': True, 'firma': m.get('validation_state', '?'), 'firmante': firmante, 'fecha': fecha, 'generador': info,
            'acciones': acciones, 'creada_ia': ia, 'edicion_ia': mejora, 'ingredientes': len(man.get('ingredients', []))}


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('-o', '--salida', help='guardar el informe en un archivo de texto')
    args = ap.parse_args()
    out = []
    out.append('REVISIÓN DE PROCEDENCIA DE IMÁGENES (C2PA) - solo lectura')
    out.append('Código    Etiq.  Resultado de la lectura')
    por_revisar = []
    for nombre in sorted(os.listdir(RAIZ)):
        mt = re.match(r'^(\d+)\.\w+$', nombre)
        if not mt:
            continue
        n = int(mt.group(1)); et = etiqueta(n)
        r = revisar(os.path.join(RAIZ, nombre))
        if not r['manifiesto']:
            res = 'sin manifiesto de origen (no es prueba de que sea real)'
        else:
            ac = ', '.join(f"{a.replace('c2pa.', '')}{'/' + f if f else ''}" for a, f, _ in r['acciones'])
            tipo = 'CREADA CON IA' if r['creada_ia'] else ('editada/mejorada con IA' if r['edicion_ia'] else 'manifiesto sin declaración de IA')
            res = f"{tipo} | {r['generador']} | firmante: {r['firmante']} ({r['fecha']}) | firma: {r['firma']} | acciones: {ac}"
        marca = ''
        if et == 'real' and r['manifiesto']:
            marca = '  <-- REVISAR: etiquetada real'; por_revisar.append(f'IMG-{n:03d}')
        elif et == 'ia' and r['manifiesto'] and not r['creada_ia']:
            marca = '  <-- REVISAR: etiquetada IA, el manifiesto no declara creación con IA'; por_revisar.append(f'IMG-{n:03d}')
        elif et == 'ia' and not r['manifiesto']:
            marca = '  <-- procedencia no comprobable desde el archivo'
        out.append(f'IMG-{n:03d}  {et:5}  {res}{marca}')
    out.append('')
    out.append('Para revisar con el equipo: ' + (', '.join(por_revisar) if por_revisar else 'ninguna'))
    texto = '\n'.join(out)
    print(texto)
    if args.salida:
        with open(args.salida, 'w', encoding='utf-8') as f:
            f.write(texto + '\n')


if __name__ == '__main__':
    main()
