#!/bin/sh
# Start-up for the backend container. Migrations run on every start (idempotent). The scheduler runs in the same container.
set -e
# Azure App Service routes to WEBSITES_PORT; other hosts set PORT. Prefer WEBSITES_PORT, then PORT, then 8080.
PORT="${WEBSITES_PORT:-${PORT:-8080}}"
echo "salora: web server will listen on port ${PORT}"
# Listen on the chosen port and also on 80, because Azure App Service can probe port 80 while WEBSITES_PORT is being applied.
if [ "${PORT}" = "80" ]; then PORTS="80"; else PORTS="${PORT} 80"; fi
: > /etc/apache2/ports.conf
VHOST_PORTS=""
for p in $PORTS; do echo "Listen $p" >> /etc/apache2/ports.conf; VHOST_PORTS="$VHOST_PORTS *:$p"; done
sed -ri "s/<VirtualHost [^>]*>/<VirtualHost$VHOST_PORTS>/" /etc/apache2/sites-available/000-default.conf
echo "salora: apache ports: $PORTS"

cd /var/www/html
if [ -z "${APP_KEY}" ]; then echo "APP_KEY is not set; refusing to start." >&2; exit 1; fi
php artisan migrate --force
php artisan db:seed --class=DatabaseSeeder --force
php artisan config:cache
php artisan route:cache

( while true; do php artisan schedule:run >> /dev/null 2>&1; sleep 60; done ) &
/usr/sbin/sshd
export P="${PORT}"
# Self-check after start-up: logs the HTTP status the app gives on its own port, to tell a port problem from an application problem.
( sleep 15; php -r '$c=stream_context_create(["http"=>["timeout"=>20,"ignore_errors"=>true]]); $r=@file_get_contents("http://127.0.0.1:".getenv("P")."/api/v1/health",false,$c); echo "salora self-check: ".($http_response_header[0] ?? "no response")." ".substr((string)$r,0,200).PHP_EOL;' ) &
exec apache2-foreground
