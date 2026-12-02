#!/bin/sh
# Starts the cloud website: Apache on the port the web host gives ($PORT), after creating or
# updating the database tables (tools/cloud-schema.php never deletes data and never stops the start).
set -e
PORT="${PORT:-10000}"
case "$PORT" in *[!0-9]*) echo "PORT must be a number" >&2; exit 1 ;; esac
sed -i "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:[0-9]*>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-enabled/000-default.conf
php /var/www/html/tools/cloud-schema.php || true
exec "$@"
