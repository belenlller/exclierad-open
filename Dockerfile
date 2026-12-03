# Stage 1a: Composer dependencies (to resolve Ziggy during Vite build)
FROM composer:2.8 AS composer-builder
WORKDIR /app
COPY composer.* ./
RUN composer install --no-dev --no-scripts --no-interaction --ignore-platform-reqs

# Stage 1b: Build assets (Vite)
FROM node:24-alpine AS node-builder
WORKDIR /app
COPY package*.json ./
RUN npm ci
COPY . .
COPY --from=composer-builder /app/vendor ./vendor
RUN npm run build

# Stage 2: Production PHP environment
FROM php:8.5.12-apache AS php-prod

# Configurar Apache document root a public/
ENV APACHE_DOCUMENT_ROOT /var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf
RUN sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

# Habilitar mod_rewrite y headers de Apache
RUN a2enmod rewrite headers

# Instalar dependencias del sistema y extensiones de PHP necesarias.
#
# ⚠️ NI `opcache` NI `pdo_sqlite` van en `docker-php-ext-install`: en `php:8.5-apache`
# las dos ya vienen dentro de la imagen (verificado en otro sistema de la familia el 23-sep-2026 con
# `php -m` sobre la imagen, build 4b2eb27f). opcache va compilado ESTÁTICO: pedirlo
# aquí dice «Build complete», no deja módulo y `make install` revienta con
#     cp: cannot stat 'modules/*': No such file or directory
# `docker/opcache.ini` lo sigue configurando igual.
#
# Y SIN `-j$(nproc)`: la compilación paralela es una carrera de libtool que rompe el
# build de forma intermitente (mkdir '.libs': File exists). En serie es determinista.
RUN apt-get update && apt-get install -y \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    libzip-dev \
    libsqlite3-dev \
    zip \
    unzip \
    git \
    dcmtk \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install gd pdo_mysql zip \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# Límites de subida (DICOM .zip): PHP trae 2M/8M por defecto → 413 en archivos grandes.
# Cloud Run topa en ~32 MB por request; ponemos PHP por encima para no rechazar antes.
RUN { \
      echo 'upload_max_filesize = 64M'; \
      echo 'post_max_size = 64M'; \
      echo 'memory_limit = 512M'; \
      echo 'max_execution_time = 300'; \
    } > /usr/local/etc/php/conf.d/uploads.ini

# No anunciar la versión de PHP (`X-Powered-By`) — M-010.
RUN echo 'expose_php = Off' > /usr/local/etc/php/conf.d/security.ini

# Configurar Opcache para producción
COPY docker/opcache.ini /usr/local/etc/php/conf.d/opcache.ini

# Descargar e instalar Composer
COPY --from=composer:2.8 /usr/bin/composer /usr/bin/composer

# Configurar directorio de trabajo
WORKDIR /var/www/html

# Copiar la aplicación
COPY . .

# Eliminar build y node_modules locales (por si acaso) y copiar el build de producción del stage 1
RUN rm -rf public/build node_modules
COPY --from=node-builder /app/public/build ./public/build

# Instalar dependencias de PHP sin las de desarrollo
RUN composer install --no-dev --optimize-autoloader --no-interaction

# Asegurar permisos correctos para Laravel
RUN chown -R www-data:www-data /var/www/html \
    && chmod -R 775 /var/www/html/storage /var/www/html/bootstrap/cache

# Puerto por defecto para Cloud Run (Apache escucha en 80 de forma predeterminada, lo cambiamos a 8080)
RUN sed -ri -e 's!Listen 80!Listen 8080!g' /etc/apache2/ports.conf
RUN sed -ri -e 's!:80!:8080!g' /etc/apache2/sites-available/*.conf

# Copiar script de entrada
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

# Exponer el puerto 8080
EXPOSE 8080

ENTRYPOINT ["entrypoint.sh"]
CMD ["apache2-foreground"]
