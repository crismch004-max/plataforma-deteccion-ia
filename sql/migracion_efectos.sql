-- Editor de audios con FFmpeg. Ejecutar una vez en el SQL Editor de Neon. No borra ni cambia datos existentes.
-- En el borrador se guardan las dos versiones: "datos" (original, no se toca) y "editado" (con los ajustes).
ALTER TABLE audio_borradores ADD COLUMN IF NOT EXISTS editado BYTEA;
ALTER TABLE audio_borradores ADD COLUMN IF NOT EXISTS edicion TEXT;

-- Al aprobar un audio editado, el original se conserva aquí y se registra qué ajustes se aplicaron.
CREATE TABLE IF NOT EXISTS audio_originales (
    item_id   INTEGER PRIMARY KEY REFERENCES items(id) ON DELETE CASCADE,
    mime      VARCHAR(40),
    datos     BYTEA NOT NULL,
    edicion   TEXT NOT NULL,
    creado_en TIMESTAMPTZ NOT NULL DEFAULT now()
);
