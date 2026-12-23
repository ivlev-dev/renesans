# syntax=docker/dockerfile:1

FROM ghcr.io/roadrunner-server/roadrunner:3.5.0 AS roadrunner

FROM dunglas/frankenphp:1.14.1-php8.6 AS frankenphp

FROM php:8.6-nts-bookworm

ARG INSTALL_OPENSWOOLE=1

RUN apt-get update && apt-get install -y --no-install-recommends \
        autoconf \
        automake \
        bash \
        build-essential \
        ca-certificates \
        curl \
        git \
        libcurl4-openssl-dev \
        libonig-dev \
        libssl-dev \
        libtool \
        m4 \
        pkg-config \
        procps \
        unzip \
        zlib1g-dev \
    && rm -rf /var/lib/apt/lists/*

RUN apt-get update \
    && (apt-get install -y --no-install-recommends wrk || true) \
    && rm -rf /var/lib/apt/lists/* \
    && if ! command -v wrk >/dev/null 2>&1; then \
        git clone --depth 1 https://github.com/wg/wrk.git /tmp/wrk \
        && make -C /tmp/wrk -j"$(nproc)" \
        && cp /tmp/wrk/wrk /usr/local/bin/wrk \
        && rm -rf /tmp/wrk; \
    fi \
    && if ! command -v hyperfine >/dev/null 2>&1; then \
        apt-get update && (apt-get install -y --no-install-recommends hyperfine || true) && rm -rf /var/lib/apt/lists/*; \
    fi

RUN for ext in pcntl posix sockets mbstring; do \
        if ! php -m | grep -qi "^${ext}$"; then \
            docker-php-ext-install -j"$(nproc)" "${ext}"; \
        fi; \
    done

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY --from=ghcr.io/php/pie:bin /pie /usr/bin/pie

COPY benchmarks/docker/install-openswoole.sh /usr/local/bin/install-openswoole.sh
RUN chmod +x /usr/local/bin/install-openswoole.sh \
    && if [ "$INSTALL_OPENSWOOLE" = "1" ]; then /usr/local/bin/install-openswoole.sh; else echo "[openswoole] skipped (INSTALL_OPENSWOOLE=$INSTALL_OPENSWOOLE)"; fi

RUN cd /tmp \
    && curl -fsSL https://pecl.php.net/get/protobuf-5.38.0RC1.tgz -o protobuf.tgz \
    && tar xzf protobuf.tgz \
    && cd protobuf-5.38.0RC1 \
    && phpize \
    && ./configure \
    && make -j"$(nproc)" \
    && make install \
    && docker-php-ext-enable protobuf \
    && rm -rf /tmp/protobuf-5.38.0RC1 /tmp/protobuf.tgz

RUN --mount=type=secret,id=GITHUB_TOKEN,env=GITHUB_TOKEN,required=false \
    if [ -n "${GITHUB_TOKEN:-}" ]; then export COMPOSER_AUTH="{\"github-oauth\":{\"github.com\":\"${GITHUB_TOKEN}\"}}"; else :; fi \
    && apt-get update \
    && apt-get install -y --no-install-recommends libbrotli-dev libzstd-dev \
    && rm -rf /var/lib/apt/lists/* \
    && pie install --no-cache arnaud-lb/inotify \
    && pie install --no-cache kjdev/zstd \
    && pie install --no-cache kjdev/brotli

COPY benchmarks/docker/php.ini /usr/local/etc/php/conf.d/99-benchmarks.ini

COPY --from=roadrunner /usr/bin/rr /usr/local/bin/rr
COPY --from=frankenphp /usr/local/bin/frankenphp /usr/local/bin/frankenphp
COPY --from=frankenphp /usr/local/lib/libphp.so /usr/local/lib/libphp.so
COPY --from=frankenphp /usr/local/lib/libwatcher-c.so.0 /usr/local/lib/libwatcher-c.so.0
COPY --from=frankenphp /usr/local/lib/libwatcher-c.so /usr/local/lib/libwatcher-c.so
COPY --from=frankenphp /usr/local/lib/libwatcher-c.so.0.14.5 /usr/local/lib/libwatcher-c.so.0.14.5
RUN ldconfig

WORKDIR /app/benchmarks
CMD ["sleep", "infinity"]
