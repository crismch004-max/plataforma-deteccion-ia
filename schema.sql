-- Esquema de la plataforma (PostgreSQL). Ejecutar una vez en el SQL Editor de Neon.
CREATE TABLE IF NOT EXISTS participantes (
    id               SERIAL PRIMARY KEY,
    codigo           VARCHAR(12) NOT NULL UNIQUE,
    edad             SMALLINT    NOT NULL CHECK (edad BETWEEN 18 AND 99),
    nivel_educativo  VARCHAR(30) NOT NULL,
    familiaridad_ia  SMALLINT    NOT NULL CHECK (familiaridad_ia BETWEEN 1 AND 5),
    consentimiento   BOOLEAN     NOT NULL DEFAULT TRUE,
    creado_en        TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS items (
    id          SERIAL PRIMARY KEY,
    codigo      VARCHAR(12) NOT NULL UNIQUE,
    tipo        VARCHAR(10) NOT NULL CHECK (tipo IN ('imagen', 'audio')),
    categoria   VARCHAR(30) NOT NULL,
    etiqueta    VARCHAR(10) NOT NULL CHECK (etiqueta IN ('real', 'ia')),
    herramienta VARCHAR(40),
    archivo     VARCHAR(120) NOT NULL
);

CREATE TABLE IF NOT EXISTS respuestas (
    id              SERIAL PRIMARY KEY,
    participante_id INTEGER     NOT NULL REFERENCES participantes(id) ON DELETE CASCADE,
    item_id         INTEGER     NOT NULL REFERENCES items(id),
    respuesta       VARCHAR(10) NOT NULL CHECK (respuesta IN ('real', 'ia')),
    acierto         BOOLEAN     NOT NULL,
    confianza       SMALLINT    NOT NULL CHECK (confianza BETWEEN 1 AND 5),
    tiempo_ms       INTEGER,
    creado_en       TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (participante_id, item_id)
);

-- Telemetría de comportamiento y orden de presentación (idempotente: se puede volver a ejecutar).
-- participantes: dispositivo ('movil', 'tablet' o 'computadora') y ancho de pantalla en px.
ALTER TABLE participantes ADD COLUMN IF NOT EXISTS dispositivo     VARCHAR(12);
ALTER TABLE participantes ADD COLUMN IF NOT EXISTS ancho_pantalla  SMALLINT;
-- respuestas: posición del ítem en el test (1 a 20), veces que se reprodujo el audio,
-- cambios de opción antes de confirmar y ms desde que se mostró el ítem hasta elegir la confianza.
ALTER TABLE respuestas ADD COLUMN IF NOT EXISTS orden               SMALLINT;
ALTER TABLE respuestas ADD COLUMN IF NOT EXISTS reproducciones      SMALLINT;
ALTER TABLE respuestas ADD COLUMN IF NOT EXISTS cambios             SMALLINT;
ALTER TABLE respuestas ADD COLUMN IF NOT EXISTS tiempo_confianza_ms INTEGER;

-- Pista y marca visual por ítem (solo imágenes). La marca es un círculo: centro (x, y) y radio r, en % del ancho.
ALTER TABLE items ADD COLUMN IF NOT EXISTS pista   TEXT;
ALTER TABLE items ADD COLUMN IF NOT EXISTS marca_x SMALLINT;
ALTER TABLE items ADD COLUMN IF NOT EXISTS marca_y SMALLINT;
ALTER TABLE items ADD COLUMN IF NOT EXISTS marca_r SMALLINT;

CREATE TABLE IF NOT EXISTS usuarios (
    id              SERIAL PRIMARY KEY,
    usuario         VARCHAR(20)  NOT NULL,
    clave_hash      VARCHAR(255) NOT NULL,
    participante_id INTEGER UNIQUE REFERENCES participantes(id) ON DELETE SET NULL,
    intentos        SMALLINT     NOT NULL DEFAULT 0,
    bloqueado_hasta TIMESTAMPTZ,
    creado_en       TIMESTAMPTZ  NOT NULL DEFAULT now()
);
-- El nombre de usuario puede repetirse: cada cuenta se identifica por usuarios.id.
CREATE INDEX IF NOT EXISTS usuarios_usuario_lower_idx ON usuarios (lower(usuario));
-- Copia del alias en participantes, para verlo en la tabla (la relación sigue siendo usuarios.participante_id).
ALTER TABLE participantes ADD COLUMN IF NOT EXISTS usuario VARCHAR(20);

CREATE TABLE IF NOT EXISTS evaluaciones (
    id              SERIAL PRIMARY KEY,
    usuario_id      INTEGER     NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
    participante_id INTEGER     NOT NULL REFERENCES participantes(id) ON DELETE CASCADE,
    iniciada_en     TIMESTAMPTZ NOT NULL DEFAULT now(),
    finalizada_en   TIMESTAMPTZ,
    total           SMALLINT,
    aciertos        SMALLINT,
    total_imagen    SMALLINT,
    aciertos_imagen SMALLINT,
    total_audio     SMALLINT,
    aciertos_audio  SMALLINT,
    sobreconfianza  SMALLINT
);
CREATE INDEX IF NOT EXISTS evaluaciones_usuario_idx ON evaluaciones (usuario_id, finalizada_en);
CREATE UNIQUE INDEX IF NOT EXISTS evaluaciones_activa_uq ON evaluaciones (usuario_id) WHERE finalizada_en IS NULL;

ALTER TABLE respuestas ADD COLUMN IF NOT EXISTS evaluacion_id INTEGER REFERENCES evaluaciones(id) ON DELETE CASCADE;
ALTER TABLE respuestas DROP CONSTRAINT IF EXISTS respuestas_participante_id_item_id_key;
CREATE UNIQUE INDEX IF NOT EXISTS respuestas_evaluacion_item_uq ON respuestas (evaluacion_id, item_id);

ALTER TABLE items ADD COLUMN IF NOT EXISTS activo BOOLEAN NOT NULL DEFAULT TRUE;

CREATE TABLE IF NOT EXISTS evaluacion_items (
    evaluacion_id INTEGER  NOT NULL REFERENCES evaluaciones(id) ON DELETE CASCADE,
    orden         SMALLINT NOT NULL,
    item_id       INTEGER  NOT NULL REFERENCES items(id),
    PRIMARY KEY (evaluacion_id, orden)
);
