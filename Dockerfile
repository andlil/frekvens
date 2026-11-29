# syntax=docker/dockerfile:1

# --- Bygg: hämta PHP-beroenden ------------------------------------------
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader --no-scripts

# --- Körning ------------------------------------------------------------
FROM php:8.3-cli-alpine

# pcntl behövs för att containern ska stängas snyggt vid SIGTERM.
# (Tidszon hanteras av PHP:s inbyggda tidszonsdatabas, ingen tzdata behövs.)
RUN docker-php-ext-install pcntl \
 && printf "memory_limit=\${PHP_MEMORY_LIMIT}\ndate.timezone=\${TZ}\n" > /usr/local/etc/php/conf.d/frekvens.ini

WORKDIR /app
COPY --from=vendor /app/vendor ./vendor
COPY bin ./bin
COPY src ./src
COPY public ./public

ENV TZ=Europe/Stockholm \
    PHP_MEMORY_LIMIT=64M \
    HTTP_PORT=8080 \
    MQTT_HOST=localhost \
    MQTT_PORT=1883 \
    MQTT_TOPIC=grid/frequency \
    RETENTION_HOURS=24

USER www-data
EXPOSE 8080

HEALTHCHECK --interval=30s --timeout=3s --start-period=5s \
  CMD wget -qO- "http://127.0.0.1:${HTTP_PORT}/healthz" >/dev/null || exit 1

CMD ["php", "bin/server.php"]
