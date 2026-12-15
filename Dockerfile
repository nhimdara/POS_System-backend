FROM php:8.4-apache-bookworm

# Install system dependencies and PHP extensions required by Laravel + PostgreSQL/MySQL/SQLite
RUN apt-get update && apt-get install -y --no-install-recommends \
    curl \
    git \
    unzip \
    libfreetype6-dev \
    libicu-dev \
    libjpeg62-turbo-dev \
    libonig-dev \
    libpng-dev \
    libpq-dev \
    libsqlite3-dev \
    libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        exif \
        gd \
        intl \
        opcache \
        pcntl \
        pdo_mysql \
        pdo_pgsql \
        pdo_sqlite \
        pgsql \
        zip \
    && rm -rf /var/lib/apt/lists/*

# Install Node.js 22 (required for Vite+ and @laravel/vite-plugin-wayfinder build)
RUN curl -fsSL https://deb.nodesource.com/setup_22.x | bash - \
    && apt-get install -y --no-install-recommends nodejs \
    && rm -rf /var/lib/apt/lists/*

# Install Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Configure Apache to serve Laravel's public/ directory with mod_rewrite enabled
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN a2enmod rewrite headers \
    && sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && printf '<Directory /var/www/html/public>\n    Options -Indexes +FollowSymLinks\n    AllowOverride All\n    Require all granted\n</Directory>\nServerName localhost\n' > /etc/apache2/conf-available/laravel.conf \
    && a2enconf laravel

WORKDIR /var/www/html

# Copy application source
COPY . .

# Ensure required Laravel directories exist before composer/vite build
RUN mkdir -p \
    storage/app/public \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache

# Install PHP production dependencies
RUN composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader

# Build frontend assets (PHP + vendor must be present for Wayfinder)
RUN npm ci && npm run build && rm -rf node_modules

# Configure entrypoint and permissions
RUN chmod +x docker/render-entrypoint.sh \
    && chown -R www-data:www-data storage bootstrap/cache

# Recommended production PHP defaults
RUN printf 'expose_php=Off\nmemory_limit=256M\nupload_max_filesize=20M\npost_max_size=25M\nopcache.enable=1\nopcache.validate_timestamps=0\n' > /usr/local/etc/php/conf.d/production.ini

EXPOSE 10000

ENTRYPOINT ["/var/www/html/docker/render-entrypoint.sh"]
