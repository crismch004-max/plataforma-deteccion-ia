#!/usr/bin/env python3
"""Genera un CSV de respuestas INVENTADAS, con las mismas columnas que el panel, para probar el pipeline.
No sirve para sacar conclusiones: los participantes se llaman SIM... y el modelo que salga no se publica.

Uso:  python simular.py [salida.csv] [--participantes 35]
"""
import argparse

import numpy as np
import pandas as pd


def simular(participantes=35, semilla=1):
    r = np.random.default_rng(semilla)
    items = []
    for tipo in ('imagen', 'audio'):
        for etiqueta in ('ia', 'real'):
            for k in range(10):
                sub = 'voz' if tipo == 'audio' else ('rostro' if k < 4 else 'otro')
                items.append((f"{'AUD' if tipo == 'audio' else 'IMG'}-{(0 if etiqueta == 'ia' else 50) + k + 1:03d}",
                              tipo, sub, etiqueta, r.normal(0, 0.6)))
    filas = []
    for p in range(participantes):
        habilidad = r.normal(0, 0.5)
        familiaridad = int(r.integers(1, 6))
        perfil = {'participante': f'SIM{p:03d}', 'edad': int(r.integers(18, 61)),
                  'nivel_educativo': str(r.choice(['Bachillerato', 'Tercer nivel (grado)', 'Cuarto nivel (posgrado)'])),
                  'familiaridad_ia': familiaridad, 'dispositivo': str(r.choice(['movil', 'computadora', 'tablet'], p=[.6, .35, .05]))}
        for orden, i in enumerate(r.choice(len(items), 20, replace=False), start=1):
            codigo, tipo, subtipo, etiqueta, facilidad = items[i]
            z = 0.4 + habilidad + facilidad + 0.15 * (familiaridad - 3) - (0.3 if tipo == 'audio' else 0)
            acierto = int(r.random() < 1 / (1 + np.exp(-z)))
            confianza = int(np.clip(round(r.normal(3 + 0.6 * acierto, 1)), 1, 5))
            filas.append({**perfil, 'evaluacion': 1, 'item': codigo, 'tipo': tipo, 'subtipo': subtipo, 'etiqueta': etiqueta,
                          'es_ia': int(etiqueta == 'ia'), 'orden': orden, 'acierto': acierto, 'confianza': confianza,
                          'tiempo_ms': int(np.exp(r.normal(9.0 - 0.2 * acierto, 0.6))),
                          'reproducciones': int(r.integers(1, 4)) if tipo == 'audio' else 0,
                          'cambios': int(r.random() < 0.15)})
    return pd.DataFrame(filas)


if __name__ == '__main__':
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('salida', nargs='?', default='respuestas_simuladas.csv')
    ap.add_argument('--participantes', type=int, default=35)
    a = ap.parse_args()
    df = simular(a.participantes)
    df.to_csv(a.salida, index=False, encoding='utf-8-sig')
    print(f'{len(df)} respuestas simuladas en {a.salida}')
