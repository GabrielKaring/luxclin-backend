# syntax=docker/dockerfile:1
# Imagem de produção do backend, construída só no CI (a VPS nunca faz build).
# A mesma imagem atende os papéis app, worker, reverb e migrate (ver entrypoint.sh).

# Imagens fixadas por digest (o índice multiplataforma): a tag do Docker Hub pode ser republicada.
ARG PHP_IMAGE=docker.io/library/php:8.4.27-fpm-trixie
ARG PHP_IMAGE_DIGEST=sha256:e2d8e787dc775bdbd9d7e0c5e8f2f9ddb41ce5977c8bbaf99a2ba2e7d90fd8ae
ARG COMPOSER_IMAGE=docker.io/library/composer:2.10.3@sha256:af98f42dfff7c68ba8d53c2164fd9fde1087b7d449514baa38c418b1f6bc4bac
ARG EXTENSION_INSTALLER_IMAGE=docker.io/mlocati/php-extension-installer:2.12.0@sha256:1afade3e29cfc97362cf5885e5ac333bf2faab1146cb28ebbb59b17e68f87e88

FROM ${COMPOSER_IMAGE} AS composer
FROM ${EXTENSION_INSTALLER_IMAGE} AS extension-installer

FROM ${PHP_IMAGE}@${PHP_IMAGE_DIGEST} AS php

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

ARG PHP_IMAGE
ARG PHP_IMAGE_DIGEST

# O achatamento em scratch apaga a ligação com a imagem oficial; os rótulos a refazem.
LABEL org.opencontainers.image.base.name="${PHP_IMAGE}" \
      org.opencontainers.image.base.digest="${PHP_IMAGE_DIGEST}"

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
