#!/bin/sh
set -eu

PORT="${PORT:-8080}"

mkdir -p \
    /var/www/html/storage/fonts \
    /var/www/html/storage/app/private \
    /var/www/html/storage/app/public \
    /var/www/html/storage/framework/cache \
    /var/www/html/storage/framework/sessions \
    /var/www/html/storage/framework/views \
    /var/www/html/storage/logs \
    /var/www/html/bootstrap/cache \
    /var/lib/nginx/tmp/client_body \
    /var/lib/nginx/tmp/proxy \
    /var/lib/nginx/tmp/fastcgi \
    /var/lib/nginx/tmp/uwsgi \
    /var/lib/nginx/tmp/scgi \
    /var/log/nginx \
    /run/nginx

chown -R www-data:www-data \
    /var/www/html/storage \
    /var/www/html/bootstrap/cache \
    /var/lib/nginx \
    /var/log/nginx \
    /run/nginx

chmod -R 0775 \
    /var/www/html/storage \
    /var/www/html/bootstrap/cache \
    /var/lib/nginx \
    /var/log/nginx \
    /run/nginx

sed "s/__PORT__/${PORT}/g" /etc/nginx/nginx.conf.template > /etc/nginx/nginx.conf

if [ ! -e /var/www/html/public/storage ]; then
    su-exec www-data php /var/www/html/artisan storage:link || true
fi

if [ -n "${APP_KEY:-}" ]; then
    su-exec www-data php /var/www/html/artisan optimize || true
fi

exec /usr/bin/supervisord -c /etc/supervisor/conf.d/supervisord.conf
