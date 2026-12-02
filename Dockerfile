FROM php:8.4-apache

# Fixtures are development-only in this project; this image runs the local demo.
ENV APP_ENV=dev \
    APP_DEBUG=0 \
    COMPOSER_ALLOW_SUPERUSER=1 \
    PGCONNECT_TIMEOUT=3

RUN apt-get update && apt-get install -y --no-install-recommends \
    curl \
    git \
    unzip \
    libpq-dev \
    libicu-dev \
    libzip-dev \
    libonig-dev \
    && rm -rf /var/lib/apt/lists/*

RUN docker-php-ext-install \
    pdo_pgsql \
    intl \
    zip \
    mbstring \
    bcmath \
    opcache

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Cache locked dependencies separately from application changes. Keep dev
# dependencies because DoctrineFixturesBundle is not enabled in production.
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-interaction --no-progress --prefer-dist \
    --no-scripts --no-autoloader

COPY . .

# Download and compile the frontend during the build, never during startup.
RUN composer dump-autoload --optimize --no-scripts \
    && php bin/console importmap:install --no-interaction \
    && php bin/console assets:install public --no-interaction \
    && php bin/console asset-map:compile --no-interaction \
    && mkdir -p var/cache var/log \
    && chown -R www-data:www-data var

COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/entrypoint.sh /usr/local/bin/app-entrypoint

# Windows checkouts may use CRLF even when the source script specifies LF.
RUN sed -i 's/\r$//' /usr/local/bin/app-entrypoint \
    && chmod +x /usr/local/bin/app-entrypoint

EXPOSE 80

HEALTHCHECK --interval=10s --timeout=5s --start-period=90s --retries=6 \
    CMD curl --fail --silent --show-error --output /dev/null \
        --header 'Accept: text/html' http://127.0.0.1/auth/login || exit 1

ENTRYPOINT ["app-entrypoint"]
CMD ["apache2-foreground"]
