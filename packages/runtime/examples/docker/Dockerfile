FROM php:8.6-cli

RUN docker-php-ext-install pcntl \
    && rm -rf /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY composer.json composer.lock ./
COPY packages ./packages

RUN composer install --no-dev --prefer-dist --no-interaction --no-scripts --optimize-autoloader \
    && groupadd --gid 1000 app \
    && useradd --uid 1000 --gid 1000 --create-home --shell /bin/bash app \
    && mkdir -p /app/bin \
    && cp packages/runtime/examples/serve.php /app/bin/serve.php \
    && chown -R app:app /app

USER app

ENV RENESANS_ADDRESS=0.0.0.0:8080
ENV RENESANS_WORKERS=4
ENV RENESANS_GRACEFUL_TIMEOUT=10
ENV RENESANS_MEMORY_LIMIT_MB=256

EXPOSE 8080
STOPSIGNAL SIGTERM

CMD ["php", "/app/bin/serve.php"]
