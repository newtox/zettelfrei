#!/bin/sh
mkdir -p /var/www/html/storage/app/private \
    /var/www/html/storage/framework/cache/data \
    /var/www/html/storage/framework/sessions \
    /var/www/html/storage/framework/views \
    /var/www/html/storage/logs \
    /var/www/html/storage/database

if [ "$DB_CONNECTION" = "sqlite" ] && [ ! -f "$DB_DATABASE" ]; then
    touch "$DB_DATABASE"
fi

if [ -z "$APP_KEY" ]; then
    echo "APP_KEY fehlt. Erzeuge einen mit: docker run --rm --entrypoint php ghcr.io/newtox/zettelfrei artisan key:generate --show" >&2
    exit 1
fi
