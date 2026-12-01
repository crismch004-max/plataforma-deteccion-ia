# Plataforma web de evaluación: detección de contenido generado con IA

Proyecto académico del Grupo 6 (Cristian Mañay y Francisco Carrión), asignatura Lectura y Escritura de Textos Académicos, Universidad de las Fuerzas Armadas ESPE. Es un prototipo para un artículo científico, no un producto profesional, pero debe estar bien hecho. Idioma de trabajo: español.

## Qué es
Plataforma web que mide cuántos adultos ecuatorianos (muestra de 40 a 80, por conveniencia) distinguen contenido real de contenido generado con IA, y qué tan seguros están de sus respuestas. No es un detector: el participante no sube contenido, solo responde un test.

Título del artículo: «Diagnóstico de la capacidad de los usuarios para identificar contenido generado por inteligencia artificial mediante una plataforma web de evaluación».

## Decisiones ya tomadas (no cambiar sin avisar)
- Test de **20 ítems en total, en orden aleatorio**: 10 imágenes y 10 audios en español, mitad reales y mitad de IA (5 de cada combinación). Todos los participantes ven los mismos 20, en orden aleatorio.
- Imágenes: 6 rostros (3 reales y 3 de IA) y 4 de otros tipos (2 y 2), según el banco actual. Sin video.
- Por ítem: respuesta «Real / Generado por IA» y confianza en escala de 5 niveles (1 nada seguro a 5 totalmente seguro). Se guarda también el tiempo de respuesta.
- Registro anónimo: código, edad (18 a 99), nivel educativo y familiaridad con la IA (1 a 5). No se piden nombre, correo ni cédula.
- Retroalimentación solo al final: puntaje total, aciertos por tipo de contenido y respuesta correcta de cada ítem.
- Accesibilidad: WCAG 2.1 (contraste, texto grande, foco visible, etiquetas en los campos, controles de audio).
- Generadores de IA: Gemini y ChatGPT para imágenes, ElevenLabs para audios. Se registra la herramienta de cada ítem.

## Stack y despliegue
- PHP 8.2 + Apache (Docker), PostgreSQL, Bootstrap 5, JavaScript.
- Código en GitHub; **Render** (plan gratuito, Docker) despliega automáticamente desde `main`; base de datos en **Neon** (plan gratuito).
- Desarrollo local: XAMPP con la extensión `pdo_pgsql` activa y PostgreSQL local. Usar una base local para pruebas, no la de Neon.
- Variables de entorno: `DATABASE_URL` (cadena de Neon; en Render) y `ADMIN_KEY` (clave de `items.php`). En local, `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`.
- Render gratis se duerme tras 15 min sin visitas (la primera carga tarda cerca de 1 minuto). El almacenamiento de Render no es permanente: los archivos de los ítems van dentro del repositorio.

## Estructura
- `Dockerfile`: PHP + Apache con `pdo_pgsql`, escucha en el puerto de Render (`PORT`).
- `sql/schema.sql`: tablas `participantes`, `items` y `respuestas` (idempotente, `IF NOT EXISTS`). Se ejecuta en el SQL Editor de Neon.
- `public/index.php` (portada), `consentimiento.php`, `registro.php`, `test.php`, `resultado.php`, `items.php` (verificación de ítems, requiere `?k=ADMIN_KEY`).
- `public/inc/db.php` (conexión PDO), `public/inc/layout.php` (cabecera, pie y `e()` para escapar) y `public/inc/test.php` (orden aleatorio de ítems).
- `public/assets/estilo.css`: estilos accesibles.
- `public/items/`: imágenes (JPG, 1024 px cuadradas) y audios (MP3, 10 a 15 s). Los nombres coinciden con la columna `archivo` de la tabla `items` (ej. `img_001.jpg`, `aud_001.mp3`).
- `public/prototipo/`: prototipo HTML estático de las 6 pantallas con datos de ejemplo.

## Convenciones de código
- Consultas siempre con PDO y sentencias preparadas. Escapar toda salida con `e()`.
- Nunca poner contraseñas ni cadenas de conexión en el repositorio (el repo es público).
- Mensajes de error al usuario en español y sin detalles técnicos; el detalle va a `error_log`.
- No exponer la etiqueta real/IA de los ítems al participante antes de terminar el test.
- Mantener el diseño accesible (labels, `aria-*`, foco visible, contraste alto).

## Plan (4 sprints, 16 nov a 12 dic 2026, revisiones los miércoles)
- Sprint 1: base, arquitectura, entorno, prueba de publicación (Hito 1, presentado el 23/11).
- Sprint 2: prototipo, ítems y registro (Hito 2). Pendiente de cierre: **ACT-10**, cargar los ítems a la base de datos y mostrarlos en la plataforma.
- Sprint 3 (desde 30/11): test de 20 ítems con confianza y guardado de respuestas (**Hito 3, miércoles 02/12**), retroalimentación al final (03/12) y pruebas de caja negra (04/12).
- Sprint 4: panel del investigador con exportación a .csv, pruebas de carga y rendimiento, accesibilidad y metodología del artículo (Hito 4, 09/12).

## Estado actual
- Hecho: portada, consentimiento, registro (pasa directo al test), esquema SQL, prototipo de 6 pantallas, `items.php`, despliegue en Render.
- Hecho (probado en local con PostgreSQL y 20 ítems de prueba): `test.php` (ítem, respuesta, confianza 1 a 5, tiempo, acierto calculado en el servidor, orden aleatorio estable por participante, protección contra doble envío con `item_id`) y `resultado.php` (retroalimentación final, solo al terminar los 20).
- Ítems: los 20 están listos (10 imágenes y 10 audios, mitad reales y mitad de IA). Falta subir los archivos a `public/items/` y cargarlos con `sql/cargar_items_plantilla.sql` (ACT-10). Fuente de cada foto real registrada en el Excel `Registro_de_items_Grupo6.xlsx`.
- Siguiente: Hito 3 (02/12) demostrar el test de principio a fin; después pruebas de caja negra, panel del investigador con `.csv`, pruebas de carga y metodología.

## Notas de uso
- Antes de la recolección real hay que borrar los participantes de prueba (`DELETE FROM participantes;`).
- Las tablas y formatos de Excel que se entregan van limpios, sin colores y todo en negro.
- En los textos del artículo se usa forma impersonal, sin primera persona del plural.
