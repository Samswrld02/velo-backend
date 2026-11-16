#!/bin/sh
set -e

ROLE="${ROLE:-app}"

if [ -z "${APP_KEY:-}" ]; then
    echo "APP_KEY is required" >&2
    exit 1
fi

# Ensure runtime dirs exist and are writable when a volume replaces storage.
mkdir -p \
    /var/www/html/storage/app/public \
    /var/www/html/storage/framework/cache \
    /var/www/html/storage/framework/sessions \
    /var/www/html/storage/framework/views \
    /var/www/html/storage/logs \
    /var/www/html/bootstrap/cache

chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache 2>/dev/null || true

case "$ROLE" in
    queue)
        exec php artisan queue:work --queue=default,gmail --sleep=1 --tries=3 --timeout=3600
        ;;
    scheduler)
        exec php artisan schedule:work
        ;;
    reverb)
        exec php artisan reverb:start --host=0.0.0.0 --port=8080
        ;;
    app)
        php-fpm -D
        exec nginx -g 'daemon off;'
        ;;
    *)
        echo "Unknown ROLE: $ROLE (expected app|queue|scheduler|reverb)" >&2
        exit 1
        ;;
esac
