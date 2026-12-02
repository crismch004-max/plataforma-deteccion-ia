-- Pistas con marca visual. Ejecutar en Neon DESPUES de sql/schema.sql.
-- Solo se escribe pista donde hay un error visible y comprobado. Las imágenes de IA sin pista
-- muestran un mensaje general en resultado.php; las reales muestran su fuente (columna herramienta).
-- Marca: centro (x, y) y radio r, en % del ancho de la imagen (cuadrada).
UPDATE items SET
  pista   = 'La placa del auto está en blanco: no tiene letras ni números. Los textos y las placas son lugares donde la IA suele fallar.',
  marca_x = 22, marca_y = 77, marca_r = 5
WHERE archivo = 'img_004.jpg';

-- Comprobar: SELECT codigo, archivo, etiqueta, pista, marca_x, marca_y, marca_r FROM items WHERE pista IS NOT NULL;
