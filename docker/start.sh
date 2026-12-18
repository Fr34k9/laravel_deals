#!/bin/sh
set -eu

export PORT="${PORT:-80}"

envsubst '${PORT}' < /etc/nginx/nginx.conf.template > /etc/nginx/nginx.conf

mkdir -p \
    /app/storage/framework/cache/data \
    /app/storage/framework/sessions \
    /app/storage/framework/views \
    /app/storage/logs \
    /app/bootstrap/cache

chown -R www-data:www-data /app/storage /app/bootstrap/cache

# Rebuild caches at startup with runtime env vars (e.g. PROXY_URL, DB_*) present.
su -s /bin/sh www-data -c "php /app/artisan optimize"

exec /usr/bin/supervisord -c /etc/supervisor/supervisord.conf
