UPDATE items i SET codigo = m.codigo, archivo = m.archivo
FROM (VALUES
    ('img_001', 'IMG-001', 'imagenes/001.jpg'),
    ('img_002', 'IMG-002', 'imagenes/002.png'),
    ('img_003', 'IMG-003', 'imagenes/003.png'),
    ('img_004', 'IMG-004', 'imagenes/004.jpg'),
    ('img_005', 'IMG-005', 'imagenes/005.png'),
    ('img_006', 'IMG-051', 'imagenes/051.png'),
    ('img_007', 'IMG-052', 'imagenes/052.png'),
    ('img_008', 'IMG-053', 'imagenes/053.png'),
    ('img_009', 'IMG-054', 'imagenes/054.png'),
    ('img_010', 'IMG-055', 'imagenes/055.png'),
    ('aud_001', 'AUD-001', 'audios/001.mp3'),
    ('aud_002', 'AUD-002', 'audios/002.mp3'),
    ('aud_003', 'AUD-003', 'audios/003.mp3'),
    ('aud_004', 'AUD-004', 'audios/004.mp3'),
    ('aud_005', 'AUD-005', 'audios/005.mp3'),
    ('aud_006', 'AUD-051', 'audios/051.mp3'),
    ('aud_007', 'AUD-052', 'audios/052.mp3'),
    ('aud_008', 'AUD-053', 'audios/053.mp3'),
    ('aud_009', 'AUD-054', 'audios/054.mp3'),
    ('aud_010', 'AUD-055', 'audios/055.mp3')
) AS m(viejo, codigo, archivo)
WHERE regexp_replace(i.archivo, '\.[^.]+$', '') = m.viejo
  AND NOT EXISTS (SELECT 1 FROM items x WHERE x.codigo = m.codigo AND x.id <> i.id);
