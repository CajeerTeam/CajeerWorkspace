FROM php:8.4-cli-bookworm
RUN apt-get update \
    && apt-get install -y --no-install-recommends git python3 unzip openssl libpq-dev libcurl4-openssl-dev libsqlite3-dev \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql \
    && if ! php -m | grep -qx pdo_sqlite; then docker-php-ext-install pdo_sqlite; fi \
    && if ! php -m | grep -qx curl; then docker-php-ext-install curl; fi \
    && rm -rf /var/lib/apt/lists/* \
    && groupadd --gid 1000 workspace \
    && useradd --uid 1000 --gid 1000 --create-home --shell /bin/bash workspace
USER workspace
