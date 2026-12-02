#!/bin/sh
# The entrypoint of the production image (Dockerfile). Each container caches the config from its
# own environment first. `serve` (the app service) then runs the migrations, marks itself ready
# for its health check, and starts FrankenPHP. Any other command runs as given, for example the
# worker's `php artisan queue:work database`.
set -eu

rm -f /tmp/app-ready
php artisan optimize

if [ "${1:-}" = "serve" ]; then
    php artisan migrate --force
    touch /tmp/app-ready
    exec frankenphp run --config /etc/frankenphp/Caddyfile
fi

exec "$@"
