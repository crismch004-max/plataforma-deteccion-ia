-- Plantilla para cargar los ítems. Una fila por ítem; el nombre del archivo debe
-- coincidir con el de public/items/. Etiqueta: 'real' o 'ia'. Tipo: 'imagen' o 'audio'.
-- Ejecutar en el SQL Editor de Neon DESPUÉS de sql/schema.sql y de subir los archivos.
INSERT INTO items (codigo, tipo, categoria, etiqueta, herramienta, archivo) VALUES
('IMG-001', 'imagen', 'Rostro',    'ia',   'Gemini',                    'img_001.jpg'),
('IMG-006', 'imagen', 'Rostro',    'real', 'Fuente: (URL de la foto)',  'img_006.jpg'),
('AUD-001', 'audio',  'Audio',     'ia',   'ElevenLabs',                'aud_001.mp3'),
('AUD-006', 'audio',  'Audio',     'real', 'Grabación propia con autorización', 'aud_006.mp3')
ON CONFLICT (codigo) DO NOTHING;
-- Comprobar: SELECT tipo, etiqueta, COUNT(*) FROM items GROUP BY tipo, etiqueta;  (esperado: 5 de cada combinación)
