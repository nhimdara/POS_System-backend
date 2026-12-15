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

# Ensure SQLite database file exists when using sqlite
if [ "${DB_CONNECTION:-sqlite}" = "sqlite" ]; then
    SQLITE_PATH="${DB_DATABASE:-database/database.sqlite}"
    if [ "${SQLITE_PATH}" != ":memory:" ]; then
        mkdir -p "$(dirname "${SQLITE_PATH}")"
        touch "${SQLITE_PATH}"
        chown www-data:www-data "${SQLITE_PATH}"
    fi
fi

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
    DB_CONN="${DB_CONNECTION:-sqlite}"
    echo "[entrypoint] DB config: DB_CONNECTION=${DB_CONN}, DB_URL=$([ -n "${DB_URL:-}" ] && echo 'set' || echo 'not set'), DB_HOST=${DB_HOST:-not set}"

    if [ "${DB_CONN}" = "pgsql" ] && [ -z "${DB_URL:-}" ] && { [ -z "${DB_HOST:-}" ] || [ "${DB_HOST}" = "127.0.0.1" ] || [ "${DB_HOST}" = "localhost" ]; }; then
        echo "[entrypoint] ERROR: DB_CONNECTION=pgsql, but neither DB_URL/DATABASE_URL nor a remote DB_HOST is set."
        echo "[entrypoint] Render does not run PostgreSQL inside the web container (127.0.0.1:5432 will always fail)."
        echo "[entrypoint] Fix in Render Dashboard -> Environment:"
        echo "[entrypoint]   1. Create/open your Render PostgreSQL database."
        echo "[entrypoint]   2. Copy its 'Internal Database URL'."
        echo "[entrypoint]   3. Add env var DB_URL=<Internal Database URL> (or DATABASE_URL=<Internal Database URL>)."
        echo "[entrypoint]   (Alternatively, set DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD from your DB.)"
        exit 1
    fi

    echo "[entrypoint] Running database migrations..."
    # Neon PgBouncer (-pooler) can abort DDL transactions during Laravel migrations (SQLSTATE[25P02]).
    # Automatically use the direct (unpooled) host for migrations when DB_URL contains "-pooler.".
    MIGRATE_DB_URL="${DB_URL:-}"
    if [[ "${MIGRATE_DB_URL}" == *"-pooler."* ]]; then
        MIGRATE_DB_URL="${MIGRATE_DB_URL/-pooler./.}"
        echo "[entrypoint] Using direct (unpooled) Neon connection for migrations."
    fi

    MAX_RETRIES=5
    RETRY_DELAY=3
    for i in $(seq 1 "${MAX_RETRIES}"); do
        if [ -n "${MIGRATE_DB_URL}" ]; then
            DB_URL="${MIGRATE_DB_URL}" php artisan config:clear >/dev/null 2>&1 || true
            if DB_URL="${MIGRATE_DB_URL}" php artisan migrate --force --no-interaction; then
                php artisan config:cache >/dev/null 2>&1 || true
                echo "[entrypoint] Migrations completed successfully."
                break
            fi
        elif php artisan migrate --force --no-interaction; then
            echo "[entrypoint] Migrations completed successfully."
            break
        fi
        if [ "${i}" -eq "${MAX_RETRIES}" ]; then
            php artisan config:cache >/dev/null 2>&1 || true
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
