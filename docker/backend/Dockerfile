# Backend image: PHP 8.3 + the extensions Laravel needs for this project.
#
# What each extension is for:
#   pdo_pgsql  - talk to PostgreSQL
#   redis      - queue, locks and cache via Redis (phpredis, the fast C client)
#   pcntl      - lets queue workers stop cleanly (finish the current job first)
#   bcmath     - exact decimal maths (money is stored as integer cents, but
#                bcmath is a safety net for any conversion)
#   zip        - lets Composer unpack packages quickly
#   opcache    - keeps compiled code in memory (see php.ini)
#
# Composer (PHP's package manager) is copied in from its official image.
FROM php:8.3-cli-bookworm

RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip libpq-dev libzip-dev \
 && docker-php-ext-install pdo_pgsql pcntl bcmath zip opcache \
 && pecl install redis \
 && docker-php-ext-enable redis \
 && apt-get clean && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY php.ini /usr/local/etc/php/conf.d/zz-project.ini
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/backend
