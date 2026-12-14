-- Fase 4. Idempotente. El panel y el reporte intentan crear estas columnas solos; ejecútalo en Neon si no pudieran.
-- Participantes de prueba (se excluyen de estadísticas, CSV y modelo).
ALTER TABLE participantes ADD COLUMN IF NOT EXISTS es_prueba BOOLEAN NOT NULL DEFAULT FALSE;
-- Utilidad percibida de la retroalimentación (1 a 5), por evaluación.
ALTER TABLE evaluaciones ADD COLUMN IF NOT EXISTS utilidad SMALLINT;
