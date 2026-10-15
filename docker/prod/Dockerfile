# syntax=docker/dockerfile:1
# Imagem de produção do backend, construída só no CI (a VPS nunca faz build).
# A mesma imagem atende os papéis app, worker e migrate (ver entrypoint.sh).

ARG PHP_IMAGE=php:8.4.26-fpm-trixie
ARG COMPOSER_IMAGE=composer:2.10.3
ARG EXTENSION_INSTALLER_IMAGE=mlocati/php-extension-installer:2.12.0

FROM ${COMPOSER_IMAGE} AS composer
FROM ${EXTENSION_INSTALLER_IMAGE} AS extension-installer

FROM ${PHP_IMAGE} AS php

COPY --from=extension-installer /usr/bin/install-php-extensions /usr/local/bin/

# O primeiro migrate em banco vazio carrega o schema dump pelo psql, que precisa ser da major do servidor.
# O apt fixa só a major: o Debian tira do espelho a revisão anterior a cada atualização de segurança.
# Depois das extensões sai o que só serve para compilar. A oficial marca a toolchain como manual, então tudo
# vira auto e só volta a manual o psql, os certificados, o tzdata e as bibliotecas que o PHP carrega.
RUN install-php-extensions gd pcntl pdo_pgsql redis-6.3.0 \
    && apt-get update \
    && apt-get install -y --no-install-recommends postgresql-client-17 \
    && apt-mark auto '.*' > /dev/null \
    && apt-mark manual postgresql-client-17 ca-certificates tzdata > /dev/null \
    && find /usr/local -type f \( -executable -o -name '*.so' \) -exec ldd '{}' ';' 2> /dev/null \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' \
        | sort -u \
        | xargs -r dpkg-query --search 2> /dev/null \
        | grep -v '^diversion' | cut -d: -f1 | tr ',' '\n' | tr -d ' ' | sort -u \
        | xargs -r apt-mark manual > /dev/null \
    && apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false \
    && rm -rf /var/lib/apt/lists/* /usr/src/* /usr/local/include/* /usr/local/bin/install-php-extensions /var/www/html \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

# A raiz vira uma camada só: apagar numa camada nova não tira a toolchain das camadas da oficial.
FROM scratch AS base

COPY --from=php / /

ENV PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin \
    PHP_INI_DIR=/usr/local/etc/php

STOPSIGNAL SIGQUIT

FROM base AS vendor

COPY --from=composer /usr/bin/composer /usr/bin/composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress --prefer-dist

COPY . .
RUN rm -rf docker \
    && mkdir -p bootstrap/cache \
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

EXPOSE 9000

ENTRYPOINT ["luxclin-entrypoint"]
CMD ["app"]
