-- Registro de archivos de audio eliminados, para que no vuelvan a aparecer y se puedan reutilizar sus números.
-- Ejecutar una vez en el SQL Editor de Neon. No borra ni cambia datos existentes.
CREATE TABLE IF NOT EXISTS audio_borrados (
    id            SERIAL PRIMARY KEY,
    archivo       VARCHAR(120) NOT NULL,      -- p. ej. audios/054.mp3
    sha_git       CHAR(40)     NOT NULL,      -- huella del contenido, como la calcula GitHub
    github_estado VARCHAR(10)  NOT NULL DEFAULT 'pendiente',
    creado_en     TIMESTAMPTZ  NOT NULL DEFAULT now(),
    UNIQUE (archivo, sha_git)
);
