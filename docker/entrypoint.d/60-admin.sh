#!/bin/sh
if [ "$AUTORUN_ENABLED" = "true" ] && [ -n "$ADMIN_EMAIL" ] && [ -n "$ADMIN_PASSWORD" ]; then
    php /var/www/html/artisan user:create "$ADMIN_EMAIL" --admin --password="$ADMIN_PASSWORD" >/dev/null 2>&1 || true
fi
