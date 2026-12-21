# The PHP the compatibility matrix runs on (scripts/matrix.sh). The extensions are the ones CI installs
# (.github/workflows/ci.yml); composer is mounted from the host by the script.
#
#   docker build --build-arg PHP_VERSION=8.3 -t lrm-php:8.3-full docker/php
#   docker build --build-arg PHP_VERSION=8.3 --build-arg WITH_INTL=yes -t lrm-php:8.3-intl docker/php   (adds the intl extension, which CI may or may not have)
ARG PHP_VERSION=8.3
ARG WITH_INTL=no
FROM php:${PHP_VERSION}-cli

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev unzip git \
    && docker-php-ext-install pdo_pgsql pdo_mysql pcntl sockets \
    && pecl install redis && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/*

ARG WITH_INTL
RUN if [ "$WITH_INTL" = yes ]; then \
        apt-get update && apt-get install -y --no-install-recommends libicu-dev \
        && docker-php-ext-install intl \
        && rm -rf /var/lib/apt/lists/*; \
    fi
