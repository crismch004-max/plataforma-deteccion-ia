FROM php:8.2-apache

# Extensión de PostgreSQL para PHP (pdo_pgsql) y ffmpeg (editor de audios del panel)
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev ffmpeg \
    && docker-php-ext-install pdo_pgsql exif \
    && rm -rf /var/lib/apt/lists/*

# Render asigna el puerto con la variable PORT
ENV PORT=10000
RUN sed -i 's/Listen 80/Listen ${PORT}/' /etc/apache2/ports.conf \
    && sed -i 's/:80>/:${PORT}>/' /etc/apache2/sites-available/000-default.conf

RUN sed -i 's/Options Indexes FollowSymLinks/Options FollowSymLinks/' /etc/apache2/apache2.conf

# Los archivos del banco solo se entregan por media.php: su nombre revela la etiqueta (real / IA)
RUN printf '<Directory /var/www/html/items>\n    Require all denied\n</Directory>\n' > /etc/apache2/conf-available/items-privados.conf \
    && a2enconf items-privados

# Carga de audios reales desde el panel
RUN printf 'upload_max_filesize=16M\npost_max_size=160M\nmax_file_uploads=10\n' > /usr/local/etc/php/conf.d/subidas.ini

COPY public/ /var/www/html/
EXPOSE 10000
