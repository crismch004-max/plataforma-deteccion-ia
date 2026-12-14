-- Varios círculos por imagen en las pistas: lista [[x, y, radio], ...] en formato JSON.
-- El panel de pistas crea la columna solo; ejecutar esto en Neon únicamente si avisa que falta.
ALTER TABLE items ADD COLUMN IF NOT EXISTS marcas TEXT;
