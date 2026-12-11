# syntax=docker/dockerfile:1

# ---------- Base commune ----------
FROM dunglas/frankenphp:1-php8.3 AS base

RUN install-php-extensions gd intl opcache pdo_pgsql redis zip

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-guichet.ini"
COPY --chmod=755 docker/entrypoint.sh /usr/local/bin/guichet-entrypoint
COPY docker/Caddyfile /etc/frankenphp/Caddyfile

# Le TLS est terminé en amont (répartiteur de charge) : HTTP simple dans le conteneur.
ENV SERVER_NAME=:8080 \
    COMPOSER_ALLOW_SUPERUSER=1 \
    MERCURE_PUBLISHER_JWT_ALG=HS256 \
    MERCURE_SUBSCRIBER_JWT_ALG=HS256

WORKDIR /app
EXPOSE 8080
HEALTHCHECK --interval=5s --timeout=3s --start-period=30s --retries=10 \
    CMD curl -fsS http://localhost:8080/sante || exit 1

ENTRYPOINT ["guichet-entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]

# ---------- Développement et tests ----------
FROM base AS dev

ENV APP_ENV=dev
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-interaction --no-progress --no-scripts --prefer-dist
COPY . .
# Fichiers publics des bundles (interface Swagger de l'API) copiés dans public/bundles.
RUN composer dump-autoload && bin/console cache:warmup && bin/console assets:install public

# ---------- Production ----------
FROM base AS prod

ENV APP_ENV=prod APP_DEBUG=0
COPY docker/php-prod.ini "$PHP_INI_DIR/conf.d/zzz-prod.ini"
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-scripts --prefer-dist
COPY . .
RUN composer dump-autoload --no-dev --classmap-authoritative \
    && bin/console cache:warmup \
    && bin/console assets:install public \
    && rm -rf tests benchmarks \
    && chown -R www-data:www-data var /data /config
USER www-data
