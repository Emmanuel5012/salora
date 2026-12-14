#!/bin/sh
# Start-up for the backend container. Migrations run on every start (idempotent). The scheduler runs in the same container.
set -e
PORT="${PORT:-8080}"
sed -ri "s/Listen 80/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

cd /var/www/html
if [ -z "${APP_KEY}" ]; then echo "APP_KEY is not set; refusing to start." >&2; exit 1; fi
php artisan migrate --force
php artisan db:seed --class=DatabaseSeeder --force
php artisan config:cache
php artisan route:cache

( while true; do php artisan schedule:run >> /dev/null 2>&1; sleep 60; done ) &
exec apache2-foreground
