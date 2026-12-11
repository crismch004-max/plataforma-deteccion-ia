-- Permite nombres de usuario repetidos y completa participantes.usuario.
-- Ejecutar en el SQL Editor de Neon. No borra filas y se puede volver a ejecutar.
BEGIN;

-- 1) La columna ya existe en Neon; en una base local puede faltar.
ALTER TABLE participantes ADD COLUMN IF NOT EXISTS usuario VARCHAR(20);

-- 2) Quita toda restricción de "nombre único" en usuarios y participantes.
DO $$
DECLARE r record;
BEGIN
    FOR r IN
        SELECT i.indexrelid::regclass AS indice, i.indrelid::regclass AS tabla, c.conname
        FROM pg_index i
        LEFT JOIN pg_constraint c ON c.conindid = i.indexrelid AND c.conrelid = i.indrelid
        WHERE i.indisunique AND NOT i.indisprimary
          AND i.indrelid IN ('usuarios'::regclass, 'participantes'::regclass)
          AND substring(pg_get_indexdef(i.indexrelid) from ' USING .*') ~ '\musuario\M'
    LOOP
        IF r.conname IS NOT NULL THEN
            EXECUTE format('ALTER TABLE %s DROP CONSTRAINT %I', r.tabla, r.conname);
        ELSE
            EXECUTE format('DROP INDEX %s', r.indice);
        END IF;
    END LOOP;
END $$;

-- 3) Índice normal (no único) para que el inicio de sesión siga siendo rápido.
CREATE INDEX IF NOT EXISTS usuarios_usuario_lower_idx ON usuarios (lower(usuario));

-- 4) Copia el nombre a los participantes que ya tienen cuenta, relacionando por ID.
UPDATE participantes p
SET usuario = u.usuario
FROM usuarios u
WHERE u.participante_id = p.id AND p.usuario IS DISTINCT FROM u.usuario;

COMMIT;

-- Comprobación:
SELECT u.id AS usuario_id, u.usuario, p.id AS participante_id, p.codigo, p.usuario AS nombre_en_participantes
FROM usuarios u LEFT JOIN participantes p ON p.id = u.participante_id
ORDER BY u.id;
