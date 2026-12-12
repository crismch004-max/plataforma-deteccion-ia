-- Anota en cada borrador el modelo, la emoción y los parámetros de ElevenLabs usados.
-- Ejecutar una vez en el SQL Editor de Neon. No borra ni cambia datos existentes.
ALTER TABLE audio_borradores ADD COLUMN IF NOT EXISTS ajustes TEXT;
