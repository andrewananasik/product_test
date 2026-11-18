FROM composer:2 AS composer

FROM php:8.5-cli AS php

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev unzip \
    && docker-php-ext-install pdo_pgsql \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer /usr/bin/composer /usr/local/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /app

FROM php AS api

COPY backend/ ./
RUN composer install --no-interaction --prefer-dist --no-progress

CMD ["sh", "-ec", "php bin/console doctrine:migrations:migrate --no-interaction && exec php -S 0.0.0.0:8080 -t public public/index.php"]
