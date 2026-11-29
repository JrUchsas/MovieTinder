# Stage 1: PHP + Apache base image with PostgreSQL, SQLite, and MongoDB extensions
FROM php:8.3-apache AS base

RUN apt-get update && apt-get install -y --no-install-recommends \
    git \
    unzip \
    pkg-config \
    libssl-dev \
    libpq-dev \
    libsqlite3-dev \
    libzip-dev \
    libonig-dev \
    && docker-php-ext-install pdo_pgsql pgsql pdo_sqlite mbstring bcmath zip opcache \
    && pecl install mongodb \
    && docker-php-ext-enable mongodb \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && printf '<Directory /var/www/html/public>\n\tOptions Indexes FollowSymLinks\n\tAllowOverride All\n\tRequire all granted\n</Directory>\n' > /etc/apache2/conf-available/laravel.conf \
    && a2enconf laravel

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Stage 2: Install PHP dependencies (using base so ext-mongodb / pdo_pgsql checks pass)
FROM base AS vendor

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction

COPY . .
RUN composer dump-autoload --optimize --no-dev --no-interaction \
    && php artisan package:discover --ansi

# Stage 3: Build Vite / Vue frontend assets (needs vendor/tightenco/ziggy from vendor stage)
FROM node:22-alpine AS assets

WORKDIR /app

COPY package.json package-lock.json ./
RUN npm ci

COPY resources ./resources
COPY public ./public
COPY vite.config.ts tsconfig.json tailwind.config.js ./
COPY --from=vendor /var/www/html/vendor ./vendor

RUN npm run build

# Stage 4: Final production image
FROM base AS production

WORKDIR /var/www/html

COPY . .
COPY --from=vendor /var/www/html/vendor ./vendor
COPY --from=assets /app/public/build ./public/build

RUN mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && printf "max_execution_time = 60\nmemory_limit = 256M\nopcache.enable = 1\nopcache.memory_consumption = 128\nopcache.interned_strings_buffer = 16\nopcache.max_accelerated_files = 10000\nopcache.validate_timestamps = 0\n" > /usr/local/etc/php/conf.d/app.ini \
    && chown -R www-data:www-data storage bootstrap/cache

# Bind Apache to Render's $PORT, cache config/views, run SQL migrations when not on MongoDB, and start Apache
# Note: route:cache is omitted because routes/web.php defines Closure routes for "/" and "/dashboard".
CMD ["sh", "-c", "\
    echo \"Listen ${PORT:-10000}\" > /etc/apache2/ports.conf && \
    sed -ri \"s/<VirtualHost \\*:[0-9]+>/<VirtualHost *:${PORT:-10000}>/\" /etc/apache2/sites-available/000-default.conf && \
    php artisan config:cache && \
    php artisan view:cache && \
    if [ \"${DB_CONNECTION}\" = \"sqlite\" ] && [ ! -f database/database.sqlite ]; then touch database/database.sqlite && chown www-data:www-data database/database.sqlite; fi && \
    if [ \"${DB_CONNECTION}\" = \"mongodb\" ]; then php artisan migrate --path=database/migrations/mongodb --force; else php artisan migrate --force; fi && \
    chown -R www-data:www-data storage bootstrap/cache && \
    apache2-foreground \
"]
