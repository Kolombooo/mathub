# Build the /newadmin dashboard (React + Ant Design) into static files.
FROM node:22-alpine AS newadmin
WORKDIR /build
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci
COPY frontend/ ./
# vite.config.ts writes to ../public/assets/newadmin, i.e. /public/assets/newadmin here.
RUN npm run build

FROM php:8.2-apache

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# league/commonmark requires ext-mbstring, which isn't compiled in by default
# and needs the Oniguruma headers to build. libonig-dev is left installed
# (not purged) since mbstring.so links against its runtime library, and
# apt's --auto-remove would otherwise cascade-remove that too. unzip is for
# Composer, which otherwise has no way to extract package dist archives.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libonig-dev unzip \
    && docker-php-ext-install mbstring \
    && rm -rf /var/lib/apt/lists/*

COPY docker/apache-vhost.conf /etc/apache2/sites-available/000-default.conf
RUN a2enmod rewrite deflate headers

WORKDIR /var/www/html

# Composer files first so dependency install is cached unless they change.
COPY composer.json composer.lock ./
COPY src ./src
RUN composer install --no-dev --no-interaction --optimize-autoloader

COPY . .
COPY --from=newadmin /public/assets/newadmin ./public/assets/newadmin

# content/ and data/ are meant to be mounted as volumes; make sure they exist
# even on a fresh checkout, and are writable by the user Apache runs as.
RUN mkdir -p content data \
    && chown -R www-data:www-data /var/www/html \
    && chmod -R u+rwX,g+rwX /var/www/html/content /var/www/html/data

EXPOSE 80
