#!/usr/bin/env python3
"""Pipeline de datos y modelo exploratorio: predice si una respuesta será correcta.

Entrada: el CSV "Respuestas" que descarga el panel del investigador (ya viene sin alias y sin participantes de prueba).
  1. Extrae    lee el CSV.
  2. Limpia    deja el primer intento de cada persona y quita respuestas incompletas o con tiempos absurdos.
  3. Transforma construye las variables (una fila por respuesta).
  4. Modela    regresión logística y random forest, validados con GroupKFold por participante.
  5. Exporta   informe, coeficientes, datos limpios y modelo_riesgo.json (lo usa PHP para el nivel de riesgo).

Uso:  python modelo.py respuestas.csv [--salida carpeta] [--publicar]
"""
import argparse
import json
import shutil
import sys
from datetime import date
from pathlib import Path

import numpy as np
import pandas as pd
from sklearn.ensemble import RandomForestClassifier
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import accuracy_score, f1_score, roc_auc_score
from sklearn.model_selection import GroupKFold

RAIZ = Path(__file__).resolve().parents[2]
NUMERICAS = ['edad', 'familiaridad_ia', 'es_ia', 'confianza', 'log_tiempo', 'reproducciones', 'cambios']
CATEGORICAS = ['contenido', 'dispositivo', 'nivel_educativo']
MIN_MS, MAX_MS = 500, 300_000          # menos de 0,5 s o más de 5 min no es una respuesta atenta
MIN_PARTICIPANTES = 10


def leer(ruta):
    return pd.read_csv(ruta, sep=None, engine='python', encoding='utf-8-sig')


def limpiar(df):
    """Devuelve el conjunto limpio y cuántas filas se quitaron en cada paso."""
    pasos = [('filas leídas', len(df))]
    intento = df['evaluacion'].fillna(0)
    df = df[intento == intento.groupby(df['participante']).transform('min')]
    pasos.append(('solo el primer intento de cada persona', len(df)))
    df = df.dropna(subset=['acierto', 'confianza', 'tiempo_ms', 'edad'])
    pasos.append(('sin datos incompletos', len(df)))
    df = df[df['tiempo_ms'].between(MIN_MS, MAX_MS)]
    pasos.append(('sin tiempos absurdos', len(df)))
    return df.reset_index(drop=True), pasos


def transformar(df):
    """Mismas variables que variables_modelo() de public/inc/estadistica.php."""
    x = pd.DataFrame(index=df.index)
    for c in ['edad', 'familiaridad_ia', 'es_ia', 'confianza', 'reproducciones', 'cambios']:
        x[c] = pd.to_numeric(df[c], errors='coerce')
    x['log_tiempo'] = np.log(df['tiempo_ms'].clip(MIN_MS, MAX_MS) / 1000)
    subtipo = df['subtipo'] if 'subtipo' in df else pd.Series(index=df.index, dtype=object)
    x['contenido'] = np.where(df['tipo'] == 'audio', 'voz', np.where(subtipo == 'rostro', 'rostro', 'otro'))
    x['dispositivo'] = df['dispositivo'].fillna('sin dato').astype(str)
    x['nivel_educativo'] = df['nivel_educativo'].astype(str)
    return x, df['acierto'].astype(int).to_numpy()


class Preparador:
    """Imputa, estandariza y codifica. Se ajusta solo con los datos de entrenamiento de cada partición."""

    def ajustar(self, x):
        self.mediana = x[NUMERICAS].median().fillna(0)
        lleno = x[NUMERICAS].fillna(self.mediana)
        self.media = lleno.mean()
        self.desv = lleno.std(ddof=0).replace(0, 1)
        self.categorias = {c: sorted(x[c].unique()) for c in CATEGORICAS}
        return self

    def aplicar(self, x):
        columnas = [((x[c].fillna(self.mediana[c]) - self.media[c]) / self.desv[c]).to_numpy() for c in NUMERICAS]
        nombres = list(NUMERICAS)
        for c in CATEGORICAS:
            for v in self.categorias[c]:
                columnas.append((x[c] == v).astype(float).to_numpy())
                nombres.append(f'{c}={v}')
        return np.column_stack(columnas), nombres


def nuevo_logistico():
    return LogisticRegression(max_iter=2000)   # regularización L2 por defecto


def nuevo_bosque():
    return RandomForestClassifier(n_estimators=300, min_samples_leaf=10, random_state=36675, n_jobs=-1)


def validar(x, y, grupos, fabrica):
    """Predicciones fuera de muestra: nadie está a la vez en entrenamiento y en prueba."""
    p = np.zeros(len(y))
    for entreno, prueba in GroupKFold(n_splits=min(5, len(set(grupos)))).split(x, y, grupos):
        prep = Preparador().ajustar(x.iloc[entreno])
        modelo = fabrica().fit(prep.aplicar(x.iloc[entreno])[0], y[entreno])
        p[prueba] = modelo.predict_proba(prep.aplicar(x.iloc[prueba])[0])[:, list(modelo.classes_).index(1)]
    return p


def metricas(y, p):
    pred = (p >= 0.5).astype(int)
    return {'exactitud': float(accuracy_score(y, pred)),
            # F1 sobre los ERRORES (la clase de interés para el riesgo)
            'f1': float(f1_score(1 - y, 1 - pred, zero_division=0)),
            'auc': float(roc_auc_score(y, p))}


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('csv')
    ap.add_argument('--salida', default=str(RAIZ / 'herramientas' / 'salida_modelo'))
    ap.add_argument('--publicar', action='store_true', help='copia el modelo a public/inc/ (solo datos reales)')
    args = ap.parse_args()

    df, pasos = limpiar(leer(args.csv))
    grupos = df['participante'].astype(str).to_numpy()
    n_part = len(set(grupos))
    if n_part < MIN_PARTICIPANTES or df['acierto'].nunique() < 2:
        sys.exit(f'Datos insuficientes: {n_part} participantes y {len(df)} respuestas (mínimo {MIN_PARTICIPANTES} participantes).')
    simulados = bool(df['participante'].astype(str).str.startswith('SIM').any())
    x, y = transformar(df)

    resultados = {nombre: metricas(y, validar(x, y, grupos, f))
                  for nombre, f in (('Regresión logística', nuevo_logistico), ('Random forest', nuevo_bosque))}
    base = max(y.mean(), 1 - y.mean())

    prep = Preparador().ajustar(x)
    matriz, nombres = prep.aplicar(x)
    logistico = nuevo_logistico().fit(matriz, y)
    bosque = nuevo_bosque().fit(matriz, y)
    coef = dict(zip(nombres, logistico.coef_[0]))
    importancia = {}
    for nombre, v in zip(nombres, bosque.feature_importances_):
        importancia[nombre.split('=')[0]] = importancia.get(nombre.split('=')[0], 0) + float(v)

    # Cortes bajo/medio/alto: terciles de la probabilidad media de error de cada persona (no una regla fija).
    error = pd.Series(1 - logistico.predict_proba(matriz)[:, list(logistico.classes_).index(1)])
    por_persona = error.groupby(grupos).mean()
    cortes = [float(por_persona.quantile(1 / 3)), float(por_persona.quantile(2 / 3))]

    lr = resultados['Regresión logística']
    exportado = {
        'version': 1, 'datos': 'simulados' if simulados else 'reales', 'fecha': date.today().isoformat(),
        'n_respuestas': int(len(df)), 'n_participantes': int(n_part),
        'auc': lr['auc'], 'f1': lr['f1'], 'exactitud': lr['exactitud'],
        'intercepto': float(logistico.intercept_[0]),
        'numericas': {c: {'mediana': float(prep.mediana[c]), 'media': float(prep.media[c]),
                          'desv': float(prep.desv[c]), 'coef': float(coef[c])} for c in NUMERICAS},
        'categoricas': {c: {str(v): float(coef[f'{c}={v}']) for v in prep.categorias[c]} for c in CATEGORICAS},
        'cortes': cortes,
    }

    salida = Path(args.salida)
    salida.mkdir(parents=True, exist_ok=True)
    (salida / 'modelo_riesgo.json').write_text(json.dumps(exportado, ensure_ascii=False, indent=1), encoding='utf-8')
    df.to_csv(salida / 'dataset_limpio.csv', index=False, encoding='utf-8-sig')
    pd.DataFrame({'variable': nombres, 'coeficiente_logistico': logistico.coef_[0]}).to_csv(
        salida / 'coeficientes.csv', index=False, encoding='utf-8-sig')

    lineas = [f"MODELO EXPLORATORIO ({'DATOS SIMULADOS' if simulados else 'datos reales'}) - {date.today().isoformat()}", '']
    lineas += ['Limpieza:'] + [f'  {paso}: {n}' for paso, n in pasos]
    lineas += ['', f'Participantes: {n_part}. Respuestas: {len(df)}. Aciertos: {y.mean():.1%}.',
               f'Exactitud de referencia (predecir siempre lo más frecuente): {base:.3f}', '',
               'Validación GroupKFold por participante:']
    lineas += [f"  {n:<20} exactitud {m['exactitud']:.3f}  F1 (errores) {m['f1']:.3f}  AUC {m['auc']:.3f}"
               for n, m in resultados.items()]
    lineas += ['', 'Coeficientes de la regresión logística (positivo = más probable acertar):']
    lineas += [f'  {n:<40} {c:+.3f}' for n, c in sorted(coef.items(), key=lambda kv: -abs(kv[1]))]
    lineas += ['', 'Importancia de variables (random forest):']
    lineas += [f'  {n:<40} {v:.3f}' for n, v in sorted(importancia.items(), key=lambda kv: -kv[1])]
    lineas += ['', 'Con una muestra pequeña y por conveniencia, estos resultados no permiten generalizar.']
    informe = '\n'.join(lineas)
    (salida / 'informe.txt').write_text(informe, encoding='utf-8')
    print(informe)

    if args.publicar:
        if simulados:
            print('\nNO se publicó: los datos son simulados.')
        elif lr['auc'] < 0.60 or n_part < 20:
            print('\nNO se publicó: hacen falta al menos 20 participantes y un AUC de 0,60 o más.')
        else:
            shutil.copy(salida / 'modelo_riesgo.json', RAIZ / 'public' / 'inc' / 'modelo_riesgo.json')
            print('\nPublicado en public/inc/modelo_riesgo.json. Súbelo a GitHub para activarlo.')


if __name__ == '__main__':
    main()
