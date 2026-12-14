-- SOLO LECTURA: describe la estructura de la base (no muestra ni cambia datos de participantes).
-- Sirve para reconstruir sql/migracion_p1.sql y sql/migracion_p3.sql, que no están en el repositorio.
-- Neon → SQL Editor → pegar todo → Run → descargar el resultado como CSV.
SELECT 'columna' AS objeto, table_name AS tabla, column_name AS nombre,
       data_type || COALESCE('(' || character_maximum_length || ')', '')
       || CASE WHEN is_nullable = 'NO' THEN ' NOT NULL' ELSE '' END
       || COALESCE(' DEFAULT ' || column_default, '') AS definicion,
       ordinal_position AS orden
FROM information_schema.columns
WHERE table_schema = current_schema()
UNION ALL
SELECT 'restriccion', t.relname, c.conname, pg_get_constraintdef(c.oid), 0
FROM pg_constraint c
JOIN pg_class t ON t.oid = c.conrelid
JOIN pg_namespace n ON n.oid = t.relnamespace
WHERE n.nspname = current_schema()
UNION ALL
SELECT 'indice', tablename, indexname, indexdef, 0
FROM pg_indexes
WHERE schemaname = current_schema()
ORDER BY 2, 1, 5, 3;
