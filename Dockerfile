# syntax=docker/dockerfile:1

# vendor stage: Composer fetches songbook/engine from its own repository as
# pinned in composer.lock; src is copied in so the optimized classmap includes
# the app's own classes.
FROM composer:2 AS vendor

RUN apk add --no-cache git

WORKDIR /build
COPY composer.json composer.lock ./
COPY src /build/src

RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --classmap-authoritative

FROM php:8.4-cli AS runtime

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends atomicparsley ca-certificates curl ffmpeg unzip; \
    rm -rf /var/lib/apt/lists/*; \
    if ! php -m | grep -qi '^sqlite3$'; then \
        apt-get update; \
        apt-get install -y --no-install-recommends libsqlite3-dev $PHPIZE_DEPS; \
        docker-php-ext-install sqlite3; \
        apt-get purge -y --auto-remove $PHPIZE_DEPS libsqlite3-dev; \
        rm -rf /var/lib/apt/lists/*; \
    fi; \
    if ! php -m | grep -qi '^mbstring$'; then \
        apt-get update; \
        apt-get install -y --no-install-recommends libonig-dev $PHPIZE_DEPS; \
        docker-php-ext-install mbstring; \
        apt-get purge -y --auto-remove $PHPIZE_DEPS libonig-dev; \
        rm -rf /var/lib/apt/lists/*; \
    fi

# yt-dlp standalone binary for YouTube downloads and metadata probes.
RUN set -eux; \
    case "$(uname -m)" in \
        x86_64) asset=yt-dlp_linux ;; \
        aarch64|arm64) asset=yt-dlp_linux_aarch64 ;; \
        *) echo "Unsupported architecture: $(uname -m)" >&2; exit 1 ;; \
    esac; \
    curl -fsSL "https://github.com/yt-dlp/yt-dlp/releases/latest/download/$asset" -o /usr/local/bin/yt-dlp; \
    chmod +x /usr/local/bin/yt-dlp

# Deno is the JavaScript runtime yt-dlp uses to solve YouTube's player challenges.
COPY --from=denoland/deno:bin-2.9.8 /deno /usr/local/bin/deno

WORKDIR /app

COPY --from=vendor /build/vendor /app/vendor
COPY bin /app/bin
COPY public /app/public
COPY src /app/src
COPY docker-entrypoint.sh /app/docker-entrypoint.sh
RUN chmod +x /app/docker-entrypoint.sh /app/bin/worker.php

ENV SONGGRAB_DATA=/data
ENV SONGGRAB_OUTPUT=/output

EXPOSE 8080

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD curl -fsS http://127.0.0.1:8080/api/health >/dev/null || exit 1

ENTRYPOINT ["/app/docker-entrypoint.sh"]
