#!/usr/bin/env python3
"""Evalúa el modelo de riesgo y genera el SQL para guardar los resultados en Neon.

Va en herramientas/modelo/ (usa la limpieza y el modelo de modelo.py).
No se conecta a ninguna base: escribe un archivo .sql para pegar en el SQL Editor de Neon,
después de haber ejecutado modelo_riesgo_neon.sql.

Uso:  python herramientas/modelo/modelo_a_neon.py respuestas.csv [--salida cargar_modelo.sql]
"""
import argparse
import sys

import numpy as np
import pandas as pd
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import roc_auc_score
from sklearn.model_selection import GroupKFold

from modelo import MIN_PARTICIPANTES, Preparador, leer, limpiar, nuevo_logistico, transformar, validar

REMUESTRAS_AUC = 2000
REMUESTRAS_COEF = 500


def solo_confianza(confianza, y, grupos):
    """Regla simple con la que se compara el modelo: predecir solo con la seguridad declarada."""
    x = confianza.reshape(-1, 1)
    p = np.zeros(len(y))
    for entreno, prueba in GroupKFold(n_splits=min(5, len(set(grupos)))).split(x, y, grupos):
        m = LogisticRegression().fit(x[entreno], y[entreno])
        p[prueba] = m.predict_proba(x[prueba])[:, 1]
    return p


def texto(v):
    return "'" + str(v).replace("'", "''") + "'"


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('csv')
    ap.add_argument('--salida', default='cargar_modelo.sql')
    a = ap.parse_args()

    df, _ = limpiar(leer(a.csv))
    grupos = df['participante'].astype(str).to_numpy()
    personas = np.unique(grupos)
    if len(personas) < MIN_PARTICIPANTES or df['acierto'].nunique() < 2:
        sys.exit(f'Datos insuficientes: {len(personas)} participantes y {len(df)} respuestas '
                 f'(mínimo {MIN_PARTICIPANTES} participantes). No se generó ningún archivo.')
    datos = 'simulados' if any(g.startswith('SIM') for g in personas) else 'reales'

    x, y = transformar(df)
    p_modelo = validar(x, y, grupos, nuevo_logistico)
    p_conf = solo_confianza(df['confianza'].to_numpy(dtype=float), y, grupos)

    # Intervalos al 95 %: se remuestrean PERSONAS (las 20 respuestas de una persona no son independientes).
    r = np.random.default_rng(36675)
    filas_de = {g: np.flatnonzero(grupos == g) for g in personas}

    def muestra():
        return np.concatenate([filas_de[g] for g in r.choice(personas, len(personas))])

    aucs, mejoras = [], []
    for _i in range(REMUESTRAS_AUC):
        i = muestra()
        if len(np.unique(y[i])) < 2:
            continue
        m, s = roc_auc_score(y[i], p_modelo[i]), roc_auc_score(y[i], p_conf[i])
        aucs.append(m)
        mejoras.append(m - s)

    prep = Preparador().ajustar(x)
    matriz, nombres = prep.aplicar(x)
    coef = nuevo_logistico().fit(matriz, y).coef_[0]
    repeticiones = []
    for _i in range(REMUESTRAS_COEF):
        i = muestra()
        if len(np.unique(y[i])) < 2:
            continue
        repeticiones.append(nuevo_logistico().fit(matriz[i], y[i]).coef_[0])
    bajo, alto = np.percentile(repeticiones, [2.5, 97.5], axis=0)

    ic = np.percentile(aucs, [2.5, 97.5])
    mic = np.percentile(mejoras, [2.5, 97.5])
    preds = ',\n'.join(
        f"    ({texto(g)}, {texto(item)}, {int(intento)}, {'TRUE' if ok else 'FALSE'}, {pm:.6f}, {pc:.6f})"
        for g, item, intento, ok, pm, pc in zip(grupos, df['item'], df['evaluacion'].fillna(0), y, p_modelo, p_conf))
    pesos = ',\n'.join(f'    ({texto(n)}, {c:.6f}, {li:.6f}, {ls:.6f})' for n, c, li, ls in zip(nombres, coef, bajo, alto))

    sql = f"""-- Resultados del modelo ({datos}). Pegar en el SQL Editor de Neon.
BEGIN;
INSERT INTO modelo_evaluaciones (datos, n_participantes, n_respuestas, n_parametros,
                                 auc_ic_inf, auc_ic_sup, mejora_ic_inf, mejora_ic_sup)
VALUES ({texto(datos)}, {len(personas)}, {len(df)}, {len(nombres)}, {ic[0]:.6f}, {ic[1]:.6f}, {mic[0]:.6f}, {mic[1]:.6f});

INSERT INTO modelo_predicciones (evaluacion_modelo_id, participante, item, intento, acierto, p_modelo, p_confianza)
SELECT currval('modelo_evaluaciones_id_seq'), v.* FROM (VALUES
{preds}
) AS v;

INSERT INTO modelo_coeficientes (evaluacion_modelo_id, variable, coeficiente, ic_inf, ic_sup)
SELECT currval('modelo_evaluaciones_id_seq'), v.* FROM (VALUES
{pesos}
) AS v;
COMMIT;

SELECT * FROM v_modelo_estado;
"""
    with open(a.salida, 'w', encoding='utf-8') as f:
        f.write(sql)
    print(f'Datos {datos}: {len(personas)} participantes, {len(df)} respuestas.')
    print(f'AUC modelo {roc_auc_score(y, p_modelo):.3f} (IC 95 % {ic[0]:.3f} a {ic[1]:.3f}); '
          f'solo confianza {roc_auc_score(y, p_conf):.3f}.')
    print(f'Archivo generado: {a.salida}')
    if datos == 'simulados':
        print('Son datos SIMULADOS: se guardan marcados así y el veredicto no los usa.')


if __name__ == '__main__':
    main()
