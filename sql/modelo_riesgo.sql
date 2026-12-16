-- ============================================================================
--  MODELO DE RIESGO: datos, métricas y veredicto en Neon (PostgreSQL)
-- ============================================================================
--  · Solo CREA objetos nuevos (3 tablas y 7 vistas con prefijo "modelo_" o "v_modelo_").
--    No modifica las tablas de la plataforma.
--  · No pone claves foráneas hacia participantes/items a propósito: así no
--    bloquea el borrado de cuentas o ítems desde el panel. La relación es por
--    "codigo".
--  · No inserta datos. Las métricas aparecen cuando se carga una evaluación
--    real con el script modelo_a_neon.py.
--  · Se puede ejecutar varias veces.
-- ============================================================================

BEGIN;

-- ----------------------------------------------------------------------------
-- 1. TABLAS
-- ----------------------------------------------------------------------------

-- Una fila por cada vez que se entrena y evalúa el modelo.
CREATE TABLE IF NOT EXISTS modelo_evaluaciones (
    id                SERIAL PRIMARY KEY,
    creado_en         TIMESTAMPTZ NOT NULL DEFAULT now(),
    datos             VARCHAR(10) NOT NULL CHECK (datos IN ('reales', 'simulados')),
    n_participantes   INTEGER     NOT NULL,
    n_respuestas      INTEGER     NOT NULL,
    n_parametros      INTEGER     NOT NULL,   -- columnas que usa la regresión
    auc_ic_inf        DOUBLE PRECISION NOT NULL,  -- IC 95 % remuestreando personas
    auc_ic_sup        DOUBLE PRECISION NOT NULL,
    mejora_ic_inf     DOUBLE PRECISION NOT NULL,  -- IC 95 % de (AUC modelo - AUC solo confianza)
    mejora_ic_sup     DOUBLE PRECISION NOT NULL
);

-- Predicciones FUERA DE MUESTRA: cada respuesta la predice un modelo que no vio a esa persona.
CREATE TABLE IF NOT EXISTS modelo_predicciones (
    evaluacion_modelo_id INTEGER     NOT NULL REFERENCES modelo_evaluaciones(id) ON DELETE CASCADE,
    participante         VARCHAR(12) NOT NULL,     -- participantes.codigo
    item                 VARCHAR(12) NOT NULL,     -- items.codigo
    intento              SMALLINT    NOT NULL,
    acierto              BOOLEAN     NOT NULL,     -- lo que pasó
    p_modelo             DOUBLE PRECISION NOT NULL CHECK (p_modelo BETWEEN 0 AND 1),  -- prob. de acertar
    p_confianza          DOUBLE PRECISION NOT NULL CHECK (p_confianza BETWEEN 0 AND 1), -- regla simple
    PRIMARY KEY (evaluacion_modelo_id, participante, item, intento)
);

-- Peso de cada variable, con su intervalo de confianza.
CREATE TABLE IF NOT EXISTS modelo_coeficientes (
    evaluacion_modelo_id INTEGER     NOT NULL REFERENCES modelo_evaluaciones(id) ON DELETE CASCADE,
    variable             VARCHAR(60) NOT NULL,
    coeficiente          DOUBLE PRECISION NOT NULL,
    ic_inf               DOUBLE PRECISION NOT NULL,
    ic_sup               DOUBLE PRECISION NOT NULL,
    PRIMARY KEY (evaluacion_modelo_id, variable)
);

-- ----------------------------------------------------------------------------
-- 2. SUFICIENCIA DE DATOS (funciona hoy, sin haber entrenado nada)
--    Real = participantes no marcados como prueba, solo su primer intento,
--    con tiempos entre 0,5 s y 5 min (la misma limpieza que modelo.py).
-- ----------------------------------------------------------------------------
CREATE OR REPLACE VIEW v_modelo_datos AS
WITH primer AS (          -- primera evaluación de cada participante
    SELECT DISTINCT ON (participante_id) participante_id, id AS evaluacion_id
    FROM evaluaciones ORDER BY participante_id, iniciada_en, id
)
SELECT p.codigo AS participante, i.codigo AS item, i.tipo, i.etiqueta,
       r.acierto, r.confianza, r.tiempo_ms, r.reproducciones, r.cambios
FROM respuestas r
JOIN participantes p ON p.id = r.participante_id
JOIN items i         ON i.id = r.item_id
LEFT JOIN primer x   ON x.participante_id = r.participante_id
WHERE COALESCE((to_jsonb(p) ->> 'es_prueba')::boolean, FALSE) = FALSE
  AND (r.evaluacion_id IS NULL OR r.evaluacion_id = x.evaluacion_id)
  AND r.tiempo_ms BETWEEN 500 AND 300000;

CREATE OR REPLACE VIEW v_modelo_suficiencia AS
SELECT count(DISTINCT participante)                          AS participantes,
       count(*)                                              AS respuestas,
       count(*) FILTER (WHERE acierto)                       AS aciertos,
       count(*) FILTER (WHERE NOT acierto)                   AS errores,
       round(100.0 * avg(acierto::int), 1)                   AS pct_aciertos,
       greatest(0, 20 - count(DISTINCT participante))        AS faltan_para_minimo,
       greatest(0, 50 - count(DISTINCT participante))        AS faltan_para_recomendado
FROM v_modelo_datos;

-- ----------------------------------------------------------------------------
-- 3. MÉTRICAS de la última evaluación cargada con datos REALES
-- ----------------------------------------------------------------------------
CREATE OR REPLACE VIEW v_modelo_ultima AS
SELECT * FROM modelo_evaluaciones WHERE datos = 'reales' ORDER BY creado_en DESC, id DESC LIMIT 1;

-- AUC = probabilidad de que un acierto reciba mayor puntaje que un error (Mann-Whitney, con empates).
-- Brier = error cuadrático medio de la probabilidad (menor es mejor).
CREATE OR REPLACE VIEW v_modelo_metricas AS
WITH pr AS (
    SELECT p.* FROM modelo_predicciones p JOIN v_modelo_ultima u ON u.id = p.evaluacion_modelo_id
),
largo AS (
    SELECT 'Modelo completo' AS modelo, 1 AS orden, acierto, p_modelo AS p FROM pr
    UNION ALL
    SELECT 'Solo la confianza', 2, acierto, p_confianza FROM pr
),
rangos AS (
    SELECT *,
           rank() OVER (PARTITION BY modelo ORDER BY p)
             + (count(*) OVER (PARTITION BY modelo, p) - 1) / 2.0 AS rango,
           avg(acierto::int) OVER (PARTITION BY modelo) AS base
    FROM largo
)
SELECT modelo,
       count(*)                                  AS respuestas,
       (sum(rango) FILTER (WHERE acierto) - count(*) FILTER (WHERE acierto) * (count(*) FILTER (WHERE acierto) + 1) / 2.0)
         / NULLIF(count(*) FILTER (WHERE acierto) * count(*) FILTER (WHERE NOT acierto), 0)   AS auc,
       avg(power(p - acierto::int, 2))           AS brier,
       max(base * (1 - base))                    AS brier_sin_modelo,
       1 - avg(power(p - acierto::int, 2)) / NULLIF(max(base * (1 - base)), 0)                AS mejora_brier,
       avg(((p >= 0.5) = acierto)::int)          AS exactitud,
       greatest(max(base), 1 - max(base))        AS exactitud_sin_modelo,
       -- La clase de interés es el ERROR:
       count(*) FILTER (WHERE NOT acierto AND p <  0.5) AS error_detectado,
       count(*) FILTER (WHERE NOT acierto AND p >= 0.5) AS error_no_detectado,
       count(*) FILTER (WHERE acierto     AND p <  0.5) AS falsa_alarma,
       count(*) FILTER (WHERE acierto     AND p >= 0.5) AS acierto_reconocido
FROM rangos
GROUP BY modelo, orden
ORDER BY orden;

-- Calibración: cuando el modelo dice "70 %", ¿acierta cerca del 70 %?
CREATE OR REPLACE VIEW v_modelo_calibracion AS
SELECT least(floor(p_modelo * 5), 4)::int + 1        AS tramo,
       count(*)                                      AS respuestas,
       avg(p_modelo)                                 AS previsto,
       avg(acierto::int)                             AS observado,
       abs(avg(p_modelo) - avg(acierto::int))        AS diferencia
FROM modelo_predicciones p JOIN v_modelo_ultima u ON u.id = p.evaluacion_modelo_id
GROUP BY 1 ORDER BY 1;

-- Por persona: riesgo previsto frente a su proporción real de errores.
CREATE OR REPLACE VIEW v_modelo_personas AS
SELECT participante,
       count(*)                      AS respuestas,
       avg(1 - p_modelo)             AS riesgo_previsto,
       avg((NOT acierto)::int)       AS error_real
FROM modelo_predicciones p JOIN v_modelo_ultima u ON u.id = p.evaluacion_modelo_id
GROUP BY participante;

-- ----------------------------------------------------------------------------
-- 4. VEREDICTO
--    Obligatorios : datos reales verificados en la base, 20 personas o más,
--                   AUC >= 0,60, límite inferior del IC 95 % > 0,50 y Brier mejor
--                   que no usar modelo.
--    Recomendados : 50 personas o más, 10 o más casos de la clase menos frecuente
--                   por parámetro, error de calibración <= 0,10 y ganancia real
--                   sobre usar solo la confianza.
-- ----------------------------------------------------------------------------
CREATE OR REPLACE VIEW v_modelo_criterios AS
WITH u AS (SELECT * FROM v_modelo_ultima),
m AS (SELECT * FROM v_modelo_metricas WHERE modelo = 'Modelo completo'),
ver AS (     -- predicciones que NO corresponden a una respuesta real guardada en la base
    SELECT count(*) AS total,
           count(*) FILTER (WHERE d.participante IS NULL) AS sin_respaldo
    FROM modelo_predicciones p
    JOIN u ON u.id = p.evaluacion_modelo_id
    LEFT JOIN v_modelo_datos d
           ON d.participante = p.participante AND d.item = p.item AND d.acierto = p.acierto
),
pers AS (SELECT count(*) AS n FROM v_modelo_personas),
ev AS (SELECT least(count(*) FILTER (WHERE p.acierto), count(*) FILTER (WHERE NOT p.acierto)) AS minoria
       FROM modelo_predicciones p JOIN u ON u.id = p.evaluacion_modelo_id),
cal AS (SELECT sum(respuestas * diferencia) / NULLIF(sum(respuestas), 0) AS ece FROM v_modelo_calibracion)
SELECT c.orden, c.nivel, c.criterio, c.valor, c.minimo, COALESCE(c.cumple, FALSE) AS cumple
FROM u, m, ver, pers, ev, cal,
LATERAL (VALUES
  (1, 'Obligatorio', 'Predicciones sin respuesta real en la base', ver.sin_respaldo::text, '0',
       ver.total > 0 AND ver.sin_respaldo = 0),
  (2, 'Obligatorio', 'Participantes', pers.n::text, '20', pers.n >= 20),
  (3, 'Obligatorio', 'AUC', round(m.auc::numeric, 3)::text, '0.60', m.auc >= 0.60),
  (4, 'Obligatorio', 'AUC: límite inferior del IC 95 %', round(u.auc_ic_inf::numeric, 3)::text, '> 0.50', u.auc_ic_inf > 0.50),
  (5, 'Obligatorio', 'Mejora del Brier frente a no usar modelo', round(m.mejora_brier::numeric, 3)::text, '> 0', m.mejora_brier > 0),
  (6, 'Recomendado', 'Participantes', pers.n::text, '50', pers.n >= 50),
  (7, 'Recomendado', 'Casos por parámetro', round(ev.minoria::numeric / u.n_parametros, 1)::text, '10',
       ev.minoria >= 10 * u.n_parametros),
  (8, 'Recomendado', 'Error de calibración (ECE)', round(cal.ece::numeric, 3)::text, '<= 0.10', cal.ece <= 0.10),
  (9, 'Recomendado', 'Ganancia de AUC sobre solo la confianza (límite inferior IC 95 %)',
       round(u.mejora_ic_inf::numeric, 3)::text, '> 0', u.mejora_ic_inf > 0)
) AS c(orden, nivel, criterio, valor, minimo, cumple)
ORDER BY c.orden;

-- Siempre devuelve una fila, aunque todavía no haya ninguna evaluación.
CREATE OR REPLACE VIEW v_modelo_estado AS
SELECT CASE
         WHEN NOT EXISTS (SELECT 1 FROM v_modelo_ultima) AND s.participantes < 20 THEN 'SIN DATOS SUFICIENTES'
         WHEN NOT EXISTS (SELECT 1 FROM v_modelo_ultima)                          THEN 'PENDIENTE DE EVALUAR'
         WHEN EXISTS (SELECT 1 FROM v_modelo_criterios WHERE nivel = 'Obligatorio' AND NOT cumple) THEN 'NO CONFIABLE'
         WHEN EXISTS (SELECT 1 FROM v_modelo_criterios WHERE nivel = 'Recomendado' AND NOT cumple) THEN 'PRELIMINAR'
         ELSE 'VÁLIDO (EXPLORATORIO)'
       END                                             AS estado,
       s.participantes                                 AS participantes_hoy,
       s.respuestas                                    AS respuestas_hoy,
       (SELECT creado_en FROM v_modelo_ultima)         AS ultima_evaluacion,
       s.participantes - (SELECT n_participantes FROM v_modelo_ultima) AS participantes_nuevos
FROM v_modelo_suficiencia s;

COMMIT;

SELECT * FROM v_modelo_estado;

-- ============================================================================
--  CONSULTAS DEL APARTADO (ejecutar una por una)
-- ============================================================================
-- Estado general
--   SELECT * FROM v_modelo_estado;
-- Cuántos datos reales hay y cuántos faltan
--   SELECT * FROM v_modelo_suficiencia;
-- Criterios uno por uno
--   SELECT * FROM v_modelo_criterios;
-- Métricas: modelo completo frente a la regla simple
--   SELECT * FROM v_modelo_metricas;
-- Calibración
--   SELECT * FROM v_modelo_calibracion;
-- Factores (es "claro" solo si el intervalo no cruza el 0)
--   SELECT c.variable, c.coeficiente, c.ic_inf, c.ic_sup, (c.ic_inf > 0 OR c.ic_sup < 0) AS claro
--   FROM modelo_coeficientes c JOIN v_modelo_ultima u ON u.id = c.evaluacion_modelo_id
--   ORDER BY abs(c.coeficiente) DESC;
-- ¿El riesgo previsto se parece al error real de cada persona?
--   SELECT count(*) AS personas, corr(riesgo_previsto, error_real) AS correlacion,
--          avg(abs(riesgo_previsto - error_real)) AS diferencia_media
--   FROM v_modelo_personas;
-- Descriptivos con datos reales (no dependen del modelo)
--   SELECT confianza, count(*) AS respuestas, round(100.0 * avg(acierto::int), 1) AS pct_aciertos
--   FROM v_modelo_datos GROUP BY confianza ORDER BY confianza;
--   SELECT tipo, etiqueta, count(*) AS respuestas, round(100.0 * avg(acierto::int), 1) AS pct_aciertos
--   FROM v_modelo_datos GROUP BY tipo, etiqueta ORDER BY tipo, etiqueta;
