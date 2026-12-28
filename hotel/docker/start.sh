#!/bin/sh
# Container start: listen on the host's $PORT, cache config, start Apache, then migrate.
# Apache starts before the migrations so Render sees the port open within seconds. Migrations
# against Supabase take 1-7 s each, and waiting for them first made Render's port scan time out.
# If a migration fails, Apache is stopped and the container exits, so the failure is not silent.
set -e

sed -ri "s/^Listen .*/Listen ${PORT:-10000}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT:-10000}>/" /etc/apache2/sites-available/000-default.conf

php artisan package:discover --ansi
php artisan config:cache
php artisan route:cache

chown -R www-data:www-data storage bootstrap/cache

apache2-foreground &
APACHE_PID=$!

# The shell is PID 1, so pass stop signals on to Apache: SIGTERM from Render, and SIGWINCH,
# the php:apache image's STOPSIGNAL (Apache's graceful stop), from `docker stop`.
trap 'kill -TERM "$APACHE_PID" 2>/dev/null' TERM INT
trap 'kill -WINCH "$APACHE_PID" 2>/dev/null' WINCH

if ! php artisan migrate --force; then
    echo "Migrations failed: stopping Apache." >&2
    kill -TERM "$APACHE_PID" 2>/dev/null || true
    wait "$APACHE_PID" || true
    exit 1
fi

# Wait for Apache; a stop signal interrupts the first wait, so wait again for it to exit.
set +e
wait "$APACHE_PID"
STATUS=$?
if kill -0 "$APACHE_PID" 2>/dev/null; then
    wait "$APACHE_PID"
    STATUS=$?
fi
exit "$STATUS"
