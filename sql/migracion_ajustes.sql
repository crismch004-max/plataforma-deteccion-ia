-- Originales de los audios corregidos con el botón «Ajustar» (para poder deshacer).
-- La página de análisis crea esta tabla sola; este archivo queda como referencia. No borra ni cambia datos existentes.
CREATE TABLE IF NOT EXISTS audio_ajustes (
    item_id   INTEGER PRIMARY KEY REFERENCES items(id) ON DELETE CASCADE,
    mime      VARCHAR(40)  NOT NULL,
    datos     BYTEA        NOT NULL,
    archivo   VARCHAR(120) NOT NULL,
    cambios   TEXT         NOT NULL,
    creado_en TIMESTAMPTZ  NOT NULL DEFAULT now()
);
ALTER TABLE audio_ajustes ADD COLUMN IF NOT EXISTS parametros TEXT;   -- valores de las barras de volumen y duración
