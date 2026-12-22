# syntax=docker/dockerfile:1.7
#
# One image for app (php-fpm), worker (Horizon) and scheduler.
# Only the command changes between services.
#
# Targets:
#   dev   -> local development, code bind-mounted, Composer included
#   prod  -> self-contained, no dev dependencies, runs as www-data

ARG PHP_VERSION=8.4.28
ARG COMPOSER_VERSION=2.11.3
ARG PHP_EXT_INSTALLER_VERSION=2.13.4

FROM composer:${COMPOSER_VERSION} AS composer
FROM mlocati/php-extension-installer:${PHP_EXT_INSTALLER_VERSION} AS ext-installer

# ---------------------------------------------------------------------------
# base: PHP runtime + extensions shared by every target
# ---------------------------------------------------------------------------
FROM php:${PHP_VERSION}-fpm-alpine AS base

COPY --from=ext-installer /usr/bin/install-php-extensions /usr/local/bin/

# redis is pinned: without a version each build takes the newest one, and 6.4.0
# fails with this installer (it asks for phpser, which is not in the image).
RUN install-php-extensions \
        bcmath \
        intl \
        opcache \
        pcntl \
        pdo_pgsql \
        pgsql \
        redis-6.3.0 \
        zip \
    && apk add --no-cache fcgi tini

COPY docker/php/conf.d/app.ini "$PHP_INI_DIR/conf.d/zz-app.ini"
COPY docker/php/php-fpm.d/zz-app.conf /usr/local/etc/php-fpm.d/zz-app.conf
COPY docker/php/healthcheck.sh /usr/local/bin/php-fpm-healthcheck

WORKDIR /var/www/html

ENTRYPOINT ["/sbin/tini", "--"]
CMD ["php-fpm"]

# ---------------------------------------------------------------------------
# dev: Composer, pcov for coverage, user mapped to the host UID
# ---------------------------------------------------------------------------
FROM base AS dev

ARG HOST_UID=1000
ARG HOST_GID=1000

RUN install-php-extensions pcov \
    && apk add --no-cache git unzip shadow \
    && groupmod -o -g "${HOST_GID}" www-data \
    && usermod -o -u "${HOST_UID}" -g www-data www-data \
    && mkdir -p /composer/cache \
    && chown -R www-data:www-data /composer /var/www/html

COPY --from=composer /usr/bin/composer /usr/bin/composer
COPY docker/php/conf.d/dev.ini "$PHP_INI_DIR/conf.d/zz-dev.ini"
COPY docker/php/entrypoint.dev.sh /usr/local/bin/entrypoint

ENV COMPOSER_HOME=/composer

USER www-data

ENTRYPOINT ["/sbin/tini", "--", "entrypoint"]
CMD ["php-fpm"]

# ---------------------------------------------------------------------------
# vendor: production dependencies only (build tools stay in this stage)
# ---------------------------------------------------------------------------
FROM base AS vendor

COPY --from=composer /usr/bin/composer /usr/bin/composer

COPY backend/composer.json backend/composer.lock ./
RUN composer install \
        --no-dev \
        --no-interaction \
        --no-progress \
        --no-scripts \
        --no-autoloader \
        --prefer-dist

COPY backend/ ./
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative \
    && rm -f .env

# ---------------------------------------------------------------------------
# prod: final lightweight image
# ---------------------------------------------------------------------------
FROM base AS prod

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php/conf.d/prod.ini "$PHP_INI_DIR/conf.d/zz-prod.ini"

COPY --from=vendor --chown=www-data:www-data /var/www/html /var/www/html

RUN php artisan package:discover --ansi \
    && chown -R www-data:www-data storage bootstrap/cache

USER www-data
