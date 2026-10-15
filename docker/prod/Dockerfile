# syntax=docker/dockerfile:1
# Imagem de produção do backend, construída só no CI (a VPS nunca faz build).
# A mesma imagem atende os papéis app, worker e migrate (ver entrypoint.sh).

ARG PHP_IMAGE=php:8.4.26-fpm-trixie
ARG COMPOSER_IMAGE=composer:2.10.3
ARG EXTENSION_INSTALLER_IMAGE=mlocati/php-extension-installer:2.12.0

FROM ${COMPOSER_IMAGE} AS composer
FROM ${EXTENSION_INSTALLER_IMAGE} AS extension-installer

FROM ${PHP_IMAGE} AS base

COPY --from=extension-installer /usr/bin/install-php-extensions /usr/local/bin/

# O primeiro migrate em banco vazio carrega o schema dump pelo psql, que precisa ser da major do servidor.
# O apt fixa só a major: o Debian tira do espelho a revisão anterior a cada atualização de segurança.
RUN install-php-extensions gd pcntl pdo_pgsql redis-6.3.0 \
    && apt-get update \
    && apt-get install -y --no-install-recommends postgresql-client-17 \
    && rm -rf /var/lib/apt/lists/* \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

FROM base AS vendor

COPY --from=composer /usr/bin/composer /usr/bin/composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress --prefer-dist

COPY . .
RUN mkdir -p bootstrap/cache \
    && composer dump-autoload --no-dev --optimize --classmap-authoritative --no-interaction

FROM base AS runtime

COPY docker/prod/php.ini "$PHP_INI_DIR/conf.d/zz-luxclin.ini"
COPY docker/prod/php-fpm.conf /usr/local/etc/php-fpm.d/zz-luxclin.conf
COPY docker/prod/entrypoint.sh /usr/local/bin/luxclin-entrypoint

WORKDIR /var/www

COPY --from=vendor /var/www /var/www

RUN mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions \
        storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache

USER www-data

ENTRYPOINT ["luxclin-entrypoint"]
CMD ["app"]
