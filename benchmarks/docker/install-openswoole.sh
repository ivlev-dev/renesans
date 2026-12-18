#!/usr/bin/env bash
set -u

log() { echo "[openswoole] $*"; }

if php -m | grep -qi '^openswoole$'; then
    log "already installed"
    exit 0
fi

if command -v pie >/dev/null 2>&1; then
    log "trying PIE openswoole/ext-openswoole:26.11.1"
    if pie install --no-cache "openswoole/ext-openswoole:26.11.1"; then
        log "installed via PIE (26.11.1)"
        exit 0
    fi
    log "trying PIE openswoole/ext-openswoole (latest)"
    if pie install --no-cache openswoole/ext-openswoole; then
        log "installed via PIE (latest)"
        exit 0
    fi
fi

if command -v pecl >/dev/null 2>&1; then
    log "trying pecl openswoole"
    if pecl install --force openswoole; then
        docker-php-ext-enable openswoole || true
        if php -m | grep -qi '^openswoole$'; then
            log "installed via pecl"
            exit 0
        fi
    fi
fi

log "trying source build from GitHub openswoole/openswoole develop"
rm -rf /tmp/openswoole-src
if git clone --depth 1 https://github.com/openswoole/openswoole.git /tmp/openswoole-src \
    && cd /tmp/openswoole-src \
    && phpize \
    && ./configure --enable-openswoole \
    && make -j"$(nproc)" \
    && make install \
    && docker-php-ext-enable openswoole; then
    log "installed from source"
    exit 0
fi

log "WARNING: failed to install OpenSwoole on PHP $(php -r 'echo PHP_VERSION;'); benchmarks will skip it"
exit 0
