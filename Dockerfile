# Contexico image. Target app: PHP-FPM with the tools for text, OCR and thumbnails (also runs the queue workers and
# the scheduler). Target web: nginx with the public files. No secrets go into the image: APP_KEY and the database
# passwords are created on the first start in the config volume (docker/entrypoint.sh setup).

FROM composer:2 AS composer

FROM php:8.3-fpm-bookworm AS app

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        poppler-utils tesseract-ocr tesseract-ocr-ces tesseract-ocr-eng imagemagick libzip-dev unzip \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql zip pcntl opcache \
    && rm -rf /var/lib/apt/lists/* \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/php.ini "$PHP_INI_DIR/conf.d/90-contexico.ini"
COPY --from=composer /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/contexico

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist

COPY . .
RUN composer dump-autoload --no-dev --optimize --no-interaction \
    && mkdir -p storage/app/documents storage/app/private storage/app/public storage/app/thumbnails \
        storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs storage/services \
        bootstrap/cache /config /inbox \
    && ln -s /config/.env .env \
    && chown -R www-data:www-data storage bootstrap/cache /config /inbox

USER www-data
EXPOSE 9000
ENTRYPOINT ["bash", "/var/www/contexico/docker/entrypoint.sh"]
CMD ["php-fpm"]

FROM nginx:stable-alpine AS web

COPY docker/nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=app /var/www/contexico/public /var/www/contexico/public
