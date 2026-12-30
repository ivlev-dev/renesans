# syntax=docker/dockerfile:1

FROM php:8.6-nts-bookworm@sha256:cbb8f3803a71d38d6b6075247df00b982eefdeae8ff8e40e755fda85e14c4ae1

ARG USER_ID=1000
ARG GROUP_ID=1000

RUN apt-get update && apt-get install -y --no-install-recommends \
        autoconf \
        automake \
        bash \
        build-essential \
        git \
        libfreetype6-dev \
        libicu-dev \
        libjpeg62-turbo-dev \
        libmagickwand-dev \
        libonig-dev \
        libpng-dev \
        libtool \
        libwebp-dev \
        libzip-dev \
        m4 \
        pkg-config \
        procps \
        unzip \
    && rm -rf /var/lib/apt/lists/*

RUN docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" zip intl exif gd mbstring pcntl

COPY --from=composer:2@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e /usr/bin/composer /usr/bin/composer
COPY --from=ghcr.io/php/pie:bin@sha256:884a8acc7c2ead5091d93aa584d2af7f339ece214071c0abc80e0dae29093747 /pie /usr/bin/pie

RUN --mount=type=secret,id=GITHUB_TOKEN,env=GITHUB_TOKEN,required=false \
    if [ -n "${GITHUB_TOKEN:-}" ]; then export COMPOSER_AUTH="{\"github-oauth\":{\"github.com\":\"${GITHUB_TOKEN}\"}}"; else :; fi \
    && pie install --no-cache arnaud-lb/inotify \
    && pie install --no-cache "imagick/imagick:dev-master#6e058f221ce6e51173608b99da6e47e45b621934"

RUN --mount=type=secret,id=GITHUB_TOKEN,env=GITHUB_TOKEN,required=false \
    if [ -n "${GITHUB_TOKEN:-}" ]; then export COMPOSER_AUTH="{\"github-oauth\":{\"github.com\":\"${GITHUB_TOKEN}\"}}"; else :; fi \
    && apt-get update \
    && apt-get install -y --no-install-recommends libbrotli-dev libzstd-dev \
    && rm -rf /var/lib/apt/lists/* \
    && pie install --no-cache kjdev/zstd \
    && pie install --no-cache kjdev/brotli

# PCOV (форк с поддержкой PHP 8.6) для покрытия кода в CI; по умолчанию выключен.
RUN --mount=type=secret,id=GITHUB_TOKEN,env=GITHUB_TOKEN,required=false \
    if [ -n "${GITHUB_TOKEN:-}" ]; then export COMPOSER_AUTH="{\"github-oauth\":{\"github.com\":\"${GITHUB_TOKEN}\"}}"; else :; fi \
    && pie install --no-cache "vitaliyboyko/pcov:2.1.4" \
    && printf 'pcov.enabled=0\n' > /usr/local/etc/php/conf.d/99-pcov.ini

COPY docker/php/php.ini /usr/local/etc/php/conf.d/99-renesans.ini

RUN groupadd --gid "$GROUP_ID" app 2>/dev/null || true \
    && useradd --uid "$USER_ID" --gid "$GROUP_ID" --create-home --shell /bin/bash app 2>/dev/null || true

WORKDIR /app

USER app
