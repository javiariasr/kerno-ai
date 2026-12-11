# Imagen de desarrollo de la app (FrankenPHP + PHP 8.4). La imagen base de
# compose.yaml no trae pdo_pgsql ni Composer; compose.override.yaml la usa.
FROM dunglas/frankenphp:1-php8.4-alpine

RUN install-php-extensions pdo_pgsql intl zip opcache apcu

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY docker/php/uploads.ini $PHP_INI_DIR/conf.d/zz-kerno-uploads.ini

WORKDIR /app
