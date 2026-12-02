#!/bin/sh
# Development entrypoint: prepares a fresh clone without manual steps.
#   1. backend/.env from .env.example
#   2. composer install when vendor/ is missing or out of date
#   3. APP_KEY when empty
# app, worker and scheduler start at the same time, so the work runs under a lock.
set -e

cd /var/www/html

bootstrap() {
    if [ ! -f .env ]; then
        echo "[entrypoint] Creating .env from .env.example"
        cp .env.example .env
    fi

    if [ ! -f vendor/autoload.php ] || [ composer.lock -nt vendor/autoload.php ]; then
        echo "[entrypoint] Installing Composer dependencies"
        composer install --no-interaction --no-progress --prefer-dist
        touch vendor/autoload.php
    fi

    if ! grep -Eq '^APP_KEY=.+' .env; then
        echo "[entrypoint] Generating APP_KEY"
        php artisan key:generate --ansi --force
    fi
}

mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache

(
    flock 9
    bootstrap
) 9>storage/.bootstrap.lock

exec "$@"
