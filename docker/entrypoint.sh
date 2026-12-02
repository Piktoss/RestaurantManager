#!/bin/sh

set -eu

if [ "${1:-}" = "apache2-foreground" ]; then
    php docker/initialize.php

    echo "Preparing Symfony cache..."
    php bin/console cache:clear --no-interaction
    chown -R www-data:www-data var

    echo "Starting Symfony application..."
fi

# Preserve the PHP image's normal handling of custom CLI commands.
exec docker-php-entrypoint "$@"
