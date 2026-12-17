#!/bin/sh
set -e

mkdir -p \
    /var/www/html/storage/app/public \
    /var/www/html/storage/framework/cache/data \
    /var/www/html/storage/framework/sessions \
    /var/www/html/storage/framework/views \
    /var/www/html/storage/logs \
    /var/www/html/bootstrap/cache

chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache || true

if [ ! -L /var/www/html/public/storage ]; then
    php /var/www/html/artisan storage:link --no-interaction >/dev/null 2>&1 || true
fi

exec "$@"
