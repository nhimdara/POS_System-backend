#!/usr/bin/env bash
set -euo pipefail

cd /var/www/html

echo "[entrypoint] Starting POS System Backend..."

# Render injects PORT dynamically (default 10000)
PORT="${PORT:-10000}"
echo "[entrypoint] Configuring Apache to listen on port ${PORT}"
sed -ri "s/^Listen [0-9]+/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

# Support both DB_URL (Laravel) and DATABASE_URL (Render default)
if [ -z "${DB_URL:-}" ] && [ -n "${DATABASE_URL:-}" ]; then
    echo "[entrypoint] Mapping DATABASE_URL -> DB_URL"
    export DB_URL="${DATABASE_URL}"
fi

# Warn clearly if APP_KEY is missing
if [ -z "${APP_KEY:-}" ]; then
    echo "[entrypoint] ERROR: APP_KEY is not set! Generate one with 'php artisan key:generate --show' and add it to Render Environment Variables."
    exit 1
fi

# Ensure runtime directories and permissions exist
mkdir -p \
    storage/app/public \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache

chown -R www-data:www-data storage bootstrap/cache

# Ensure public/storage symlink points to the container path
if [ ! -L public/storage ]; then
    echo "[entrypoint] Creating storage symlink"
    php artisan storage:link --no-interaction || true
fi

# Cache configuration, routes, and views for production performance
echo "[entrypoint] Caching config, routes, and views..."
php artisan config:cache || { echo "[entrypoint] WARNING: config:cache failed"; php artisan config:clear || true; }
php artisan route:cache || { echo "[entrypoint] WARNING: route:cache failed"; php artisan route:clear || true; }
php artisan view:cache || { echo "[entrypoint] WARNING: view:cache failed"; php artisan view:clear || true; }

# Run database migrations automatically when enabled (default: true on Render)
if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
    echo "[entrypoint] Running database migrations (DB_CONNECTION=${DB_CONNECTION:-not set})..."
    MAX_RETRIES=5
    RETRY_DELAY=3
    for i in $(seq 1 "${MAX_RETRIES}"); do
        if php artisan migrate --force --no-interaction; then
            echo "[entrypoint] Migrations completed successfully."
            break
        fi
        if [ "${i}" -eq "${MAX_RETRIES}" ]; then
            echo "[entrypoint] ERROR: Database migrations failed after ${MAX_RETRIES} attempts."
            echo "[entrypoint] Check DB_CONNECTION, DB_URL/DATABASE_URL, and that the database is reachable."
            exit 1
        fi
        echo "[entrypoint] Migration attempt ${i}/${MAX_RETRIES} failed; retrying in ${RETRY_DELAY}s..."
        sleep "${RETRY_DELAY}"
    done
fi

# Optional one-time seeding when explicitly enabled
if [ "${RUN_SEEDER:-false}" = "true" ]; then
    echo "[entrypoint] Running database seeder..."
    php artisan db:seed --force --no-interaction
fi

echo "[entrypoint] Verifying Apache configuration..."
apache2ctl configtest

echo "[entrypoint] Starting Apache..."
exec apache2-foreground
