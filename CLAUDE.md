# CLAUDE.md — Contexto del proyecto (Grupo 6)

> Este archivo da a Claude el contexto completo del proyecto: qué es, qué está decidido, qué existe ya en el código, qué falta implementar y las reglas de trabajo. **Leerlo completo antes de proponer o cambiar algo.** Estado al 1 de diciembre de 2026.

---

## 1. Qué es este proyecto

Plataforma web de evaluación + artículo científico de la asignatura **Lectura y escritura de textos académicos** (ESPE, NRC 36675), carrera de **Tecnologías de la Información**.

- **Autores:** Cristian Mañay (ORCID 0009-0002-3346-1383) y Francisco Carrión (ORCID 0009-0001-6738-0074).
- **Tutor de seguimiento (Unidad 2):** Ing. Orlen Ismael Araujo Sandoval. Firma las 4 revisiones (hitos).
- **Título aprobado (no cambiar):** *Diagnóstico de la capacidad de los usuarios para identificar contenido generado por inteligencia artificial mediante una plataforma web de evaluación.*
- **Pregunta de investigación (vigente):** *¿Cuánto aciertan los usuarios ecuatorianos al distinguir contenido real del generado por IA, y qué tan seguros están de sus respuestas?*

El usuario entra a la página, ve imágenes y escucha audios, decide si cada uno es **real o generado por IA** e indica **qué tan seguro está**. No es un detector donde se sube contenido.

---

## 2. ⚠️ Cambio de enfoque: NO debe ser solo un test

El 1/12 el tutor observó dos problemas:

1. **"¿De qué le sirve al usuario?"** Hoy la plataforma solo recoge datos para los investigadores; el participante no se lleva nada.
2. **"Parece solo un cuestionario."** Falta algo propio de la carrera: **procesamiento de datos y desarrollo**. Otros grupos usan cámaras, sensores, modelos de predicción y datasets según su tema.

Por eso el proyecto pasa de *diagnóstico con cuestionario* a **desarrollo aplicado con procesamiento de datos y aprendizaje automático**, con valor directo para el usuario. Toda propuesta de código o de texto debe respetar estos tres pilares:

| Pilar | Qué significa | Equivalente a lo que usan otros grupos |
|---|---|---|
| **A. Telemetría de comportamiento** | Capturar con JavaScript cómo responde la persona, no solo qué responde | Las cámaras/sensores, pero con señales de comportamiento y sin hardware |
| **B. Procesamiento de datos y modelo de ML** | Pipeline (ETL) + métricas + modelo predictivo entrenado con las respuestas | Los modelos de predicción y datasets |
| **C. Valor para el usuario** | Reporte personal al terminar: resultados, pistas para aprender, nivel de riesgo y guía de verificación | Lo que hace que la plataforma "sirva" al participante |

El **título y la pregunta de investigación se mantienen**; cambia el objetivo y el tipo de aporte. Hay que avisar a la ingeniera del cambio.

---

## 3. Decisiones ya tomadas

### Contenido y diseño de la prueba
- **Banco de 20 ítems en total** (no un banco mayor): **10 imágenes + 10 audios**, mitad reales y mitad IA.
- Imágenes: rostros y también otros tipos. Las 5 de IA ya existen (**2 rostros, 3 de otros tipos**); las 5 reales deben seguir la misma proporción.
- **Sin video** (casi no hay servicios gratuitos para clonar voz/video de forma usable).
- Generación de ítems: **ChatGPT** para imágenes (más natural que Gemini, que fue la elección inicial) y **ElevenLabs** para audios. La IA **no es parte del sistema en ejecución**; solo produce el contenido de los ítems.
- Después de cada respuesta: **escala de confianza de 5 niveles**.
- Datos del perfil: **edad, nivel educativo, familiaridad con la IA**.
- Retroalimentación: **solo al final** de la prueba (no después de cada ítem, para no contaminar las respuestas siguientes).

### Metodología
- Enfoque cuantitativo, **descriptivo-correlacional**, aplicación única (**transversal**), muestreo **por conveniencia**, adultos ecuatorianos.
- **Muestra:** lo escrito hasta ahora era 40–80; se está reduciendo a **~30 participantes** (no confirmado). Recomendación: apuntar a 35–40 para tener margen por abandonos o respuestas inválidas. Si cambia, actualizar metodología e introducción.
- Con ~30 personas × 20 ítems ≈ **600 respuestas**: el análisis y el modelo se hacen **a nivel de respuesta**, no de persona.

### Tecnología y despliegue
- **PHP + PostgreSQL + Bootstrap** (+ JavaScript vanilla). Se cambió de MySQL a PostgreSQL. Descartados: React, Supabase, Vercel.
- Despliegue: **GitHub → Render** (PHP en contenedor Docker) + **Neon** (PostgreSQL gestionado). Los archivos de los ítems se guardan **en el repositorio**.
- Estructura del prototipo: `Dockerfile`, `src/`, `public/`. Pruebas locales con XAMPP + PostgreSQL.
- La plataforma **ya está publicada** en Render con Neon y el registro de participantes guarda datos.
- Debe seguir en línea **hasta febrero de 2027**.

---

## 4. Qué falta implementar

### Pilar A — Telemetría de comportamiento (JavaScript → PostgreSQL)
Registrar por cada respuesta:

| Señal | Cómo | Para qué |
|---|---|---|
| Tiempo de respuesta (ms) | `performance.now()` desde que se muestra el ítem hasta confirmar | Detectar decisiones impulsivas |
| Reproducciones del audio | Contador en el evento `play` | Ver si escuchar más veces mejora el acierto |
| Cambios de respuesta | Contador cada vez que cambia la selección antes de confirmar | Medir indecisión |
| Tiempo hasta elegir confianza | Marca de tiempo | Relación duda–confianza |
| Tipo de dispositivo y tamaño de pantalla | `navigator.userAgent`, `window.innerWidth` | Celular vs. computadora |

**Privacidad (obligatorio):** consentimiento informado en el registro; datos anonimizados con un ID aleatorio; **no** se usa cámara ni micrófono; **no** se guarda IP, nombre ni correo.

### Pilar B — Procesamiento de datos y modelo
1. **Pipeline ETL en Python** (pandas): leer de Neon → limpiar (respuestas incompletas, tiempos absurdos, p. ej. < 500 ms o > 5 min) → construir el dataset de una fila por respuesta.
2. **Métricas:**
   - Por usuario: acierto total, por imágenes, por audios.
   - Por ítem: **índice de dificultad** (proporción de aciertos).
   - **Calibración de la confianza**: aciertos por nivel de confianza; casos de "muy seguro y equivocado" (sobreconfianza).
   - Sensibilidad (detectar IA) y especificidad (reconocer lo real).
3. **Modelo de aprendizaje automático (scikit-learn):**
   - Objetivo: predecir si una respuesta será **correcta o incorrecta**.
   - Variables: tipo de contenido (imagen/audio, rostro/otro), real o IA, confianza, tiempo de respuesta, reproducciones, cambios, dispositivo, edad, nivel educativo, familiaridad con la IA.
   - Modelos: **regresión logística** y **random forest**, comparados.
   - Validación: **`GroupKFold` agrupando por participante** (cada persona aporta 20 filas que no son independientes; sin esto el modelo parecería mejor de lo que es).
   - Métricas del modelo: exactitud, F1, AUC-ROC; importancia de variables (coeficientes y *feature importance*).
   - Presentar como **modelo exploratorio**; no prometer alta precisión con ~30 personas.
4. **Uso en producción sin otro servidor:** entrenar fuera de línea, exportar los **coeficientes de la regresión logística a JSON** y que PHP calcule el nivel de riesgo del usuario al terminar. El random forest queda solo para el análisis del artículo.
5. Mientras no haya datos reales: probar todo con **datos simulados**; reentrenar con los reales cuando cierre la recolección.
6. **Dataset propio anonimizado:** ítems con metadatos (tipo, real/IA, generador) + respuestas anonimizadas, documentado como conjunto de datos reutilizable.

### Pilar C — Reporte personal para el usuario (pantalla final)
1. Resultado: aciertos totales y por tipo (imágenes / audios).
2. **Revisión ítem por ítem**: si era real o IA, si acertó, y una **pista breve** de la señal que lo delata (p. ej. "los dedos de la mano están deformes", "la voz no respira entre frases"). Hay que redactar **20 pistas**, una por ítem.
3. **Calibración de su confianza**: cuántas veces estuvo muy seguro y se equivocó.
4. **Nivel de riesgo** (bajo / medio / alto) calculado con el modelo, no con una regla fija.
5. **Guía corta de verificación**: buscar la fuente, búsqueda inversa de imagen, desconfiar de la urgencia, confirmar por otro canal, hacer una pregunta que solo la persona real sabría.
6. Opcional: "acertaste más que el X % de participantes".
7. **Pregunta final de utilidad percibida** (escala 1–5): "¿La retroalimentación te ayudó a reconocer señales de contenido manipulado?". Es el dato que demuestra el aporte para el usuario.

### Panel analítico (para los investigadores)
Página protegida con gráficos en vivo: aciertos por tipo, dificultad por ítem, curva de calibración, distribución de tiempos y resultados del modelo.

### Opcional (solo si sobra tiempo)
**Humano vs. detector automático:** pasar los 20 ítems por un detector preentrenado (p. ej. de Hugging Face) y comparar con el acierto humano. Verificar antes que funcione con estos ítems; en audio es más difícil.

### Contenido pendiente
- 5 imágenes reales (2 rostros + 3 de otros tipos).
- 10 audios (5 reales + 5 ElevenLabs).
- 20 pistas de retroalimentación.

---

## 5. Modelo de datos propuesto (adaptar al esquema real)

> Revisar primero el esquema existente en el repositorio; esto es una guía, no el esquema actual.

```sql
participante (id UUID PK, edad_rango, nivel_educativo, familiaridad_ia SMALLINT,
              dispositivo, ancho_pantalla, consentimiento BOOLEAN, creado_en TIMESTAMPTZ)
item         (id PK, tipo  -- 'imagen'|'audio'
              , subtipo -- 'rostro'|'otro'|'voz'
              , es_ia BOOLEAN, generador, archivo, pista TEXT)
respuesta    (id PK, participante_id FK, item_id FK, orden SMALLINT,
              eligio_ia BOOLEAN, correcta BOOLEAN, confianza SMALLINT CHECK (confianza BETWEEN 1 AND 5),
              tiempo_ms INT, reproducciones SMALLINT, cambios SMALLINT, creado_en TIMESTAMPTZ)
resultado    (participante_id PK FK, aciertos SMALLINT, aciertos_img SMALLINT, aciertos_audio SMALLINT,
              sobreconfianza SMALLINT, nivel_riesgo, utilidad_percibida SMALLINT)
```

El orden de los ítems debe ser **aleatorio por participante** y guardarse (`orden`) para controlar efectos de fatiga.

---

## 6. Arquitectura de la plataforma (entregable de la Unidad 2)

El ingeniero devolvió la versión anterior porque era un **flujo de proceso, no una arquitectura**. La nueva debe:

- Mostrar **componentes de software y hardware**, con **logos** de cada herramienta.
- Mantener 3 secciones: **Entrada → Procesamiento y analítica → Salida**.
- Mostrar la **contenerización** como componente (qué contiene el contenedor).
- **Sin pasos ni comandos**, muy poco texto: cajas pequeñas con logo y pocas palabras, flechas con una etiqueta. Blanco y negro. Se hace en draw.io (ellos pegan los logos).

Componentes a incluir:
- **Entrada:** usuario (navegador / celular), contenido de los ítems (ChatGPT, ElevenLabs, fuentes reales) — la IA solo alimenta el contenido.
- **Procesamiento y analítica:** GitHub → Render (contenedor Docker con PHP + Apache + Bootstrap/JS de telemetría), Neon (PostgreSQL), **módulo de analítica en Python (pandas, scikit-learn)**.
- **Salida:** reporte personal del usuario, panel analítico, dataset anonimizado, resultados para el artículo.

El flujo de proceso es un **entregable aparte**.

---

## 7. Objetivos (borrador, pendiente de aprobación)

**Objetivo general:**
Desarrollar una plataforma web que, mediante el procesamiento y análisis de las respuestas y del comportamiento de usuarios ecuatorianos al identificar contenido real y generado por inteligencia artificial, diagnostique su capacidad y su confianza, estime su nivel de vulnerabilidad con un modelo de aprendizaje automático y les ofrezca retroalimentación personalizada orientada a la verificación de contenido digital.

**Objetivos específicos:**
1. Diseñar un banco de 20 ítems (imágenes y audios, reales y generados con IA) con la señal que permite distinguir cada uno.
2. Implementar la plataforma web con registro de respuestas, confianza y telemetría de comportamiento, y un pipeline de procesamiento de datos.
3. Entrenar y evaluar un modelo de clasificación que estime la probabilidad de error y el nivel de vulnerabilidad.
4. Entregar a cada participante un reporte personalizado y valorar su utilidad percibida.

**Redacción cuidadosa:** decir "retroalimentación *orientada a* la verificación", **no** "mejora la capacidad", porque no hay medición antes y después. El pretest/postest va como **trabajo futuro**.

---

## 8. Estado del artículo

**Formato:** plantilla **Springer LLNCS** en Overleaf; citas numéricas **splncs04** (`[1]`, `[3,5]`, `[1-3]`, orden de primera aparición); bibliografía en **`.bib` aparte**; **máximo 15 páginas** (12–15); por ahora **sin resumen**, solo palabras clave. El contenido se arma primero en Word.

| Sección | Estado |
|---|---|
| Introducción | Escrita (5 párrafos). Falta más contexto. Máx. 2 carillas en la plantilla, 7–10 fuentes, máx. 3 autores por referencia. **Actualizar el objetivo y el aporte con el nuevo enfoque.** |
| Trabajos relacionados | Escrita, con Figura 1 (PRISMA) y Tabla 1 (22 estudios). Falta análisis crítico. |
| Metodología | **Por escribir**: diseño, muestra, ítems, plataforma, telemetría, pipeline, modelo, consideraciones éticas. |
| Resultados | Por escribir (tras la recolección). |
| Discusión | Por escribir; las **limitaciones van al final** de la discusión. |
| Conclusiones | Por escribir. |

Intro + Trabajos relacionados ocupan ~8 de 15 páginas → quedan ~7.

**Correcciones pendientes (calificación 13/20):**
1. Figura PRISMA **original, en inglés**, con letra del mismo tamaño que el texto.
2. Toda tabla e imagen **descrita completa** en el texto, no solo citada.
3. Más contexto en la introducción.
4. **Análisis crítico** en Trabajos relacionados.
5. **Recomendaciones más profundas** para la plataforma (el modelo y la telemetría ayudan aquí).
6. Completar referencias con `[DATO FALTANTE]`: Kamali, Cooper, Han, Liu, Chen, INEC, Kramer; verificar Maldonado y Sumsub.

**Revisión sistemática:** SLR con PRISMA en ScienceDirect, IEEE Xplore y Web of Science. PRISMA corregido (era 10/20) con el criterio EC5 (excluye colecciones de WoS distintas a la principal).

**Limitaciones a declarar:** muestra pequeña y por conveniencia (no generalizable a Ecuador), diseño transversal sin pretest/postest, banco de solo 20 ítems, modelo exploratorio, generadores de IA específicos.

---

## 9. Calendario (Unidad 2: 16/11 – 12/12/2026)

Cuatro sprints de una semana, revisión semanal con el tutor.

| Hito | Fecha | Estado |
|---|---|---|
| 1 | 18/11 (presentado 23/11) | ✅ Prueba GitHub → Render → Neon funcionando |
| 2 | 25/11 | ✅ Primeros ítems de imagen IA |
| 3 | 2/12 | En curso: nuevo enfoque, telemetría, arquitectura corregida |
| 4 | 9/12 | Plataforma completa + pipeline/modelo con datos simulados |

**Orden de trabajo sugerido:**
1. Telemetría en JS + tablas en PostgreSQL.
2. Consentimiento informado en el registro; orden aleatorio de ítems.
3. Completar los 20 ítems y redactar las 20 pistas.
4. Pantalla de reporte personal + pregunta de utilidad percibida.
5. Pipeline Python + modelo con datos simulados; exportar coeficientes a JSON.
6. Panel analítico.
7. Abrir la plataforma a participantes (**fecha por definir**) y reentrenar con datos reales.
8. Rehacer la arquitectura y redactar la metodología.

---

## 10. Reglas de trabajo para Claude

**Redacción del artículo**
- Español, **forma impersonal**: nunca primera persona del plural ("analizamos", "debemos", "nuestro"). Usar "se analizó", "se propone".
- Al corregir textos de los autores: **no cambiar sus ideas ni el contexto**, solo mejorar la redacción.
- Ejemplos simples y con palabras propias, sin citas dentro de los ejemplos.
- El objetivo no lleva citas; el planteamiento del problema, máximo 3.
- **Nunca inventar** referencias, DOI, cifras ni datos: marcar `[DATO FALTANTE]`.
- Compilatio tolera hasta 10 % de IA + plagio: los textos generados deben reescribirse con la voz de los autores antes de entregar.

**Documentos y tablas**
- Word: todo el texto en **negro**.
- Tablas (Excel u otras): formato limpio, sin colores, sin bloqueos, todo en negro.

**Código**
- Mantener la pila decidida (PHP + PostgreSQL + Bootstrap + JS vanilla; Python solo para analítica). No migrar a frameworks nuevos.
- No romper el despliegue en Render/Neon; las variables de conexión van por variables de entorno, nunca en el repositorio.
- Toda nueva captura de datos debe ser anónima y estar cubierta por el consentimiento.
- Preferir soluciones simples que se puedan explicar en la exposición: el tutor evalúa que los autores entiendan lo que presentan.
