# syntax=docker/dockerfile:1
# Djassa Online - image PHP-FPM de production.
#
# Une seule image contient les 5 microservices Laravel sous /var/www/services/<service>.
# Les conteneurs web (php-fpm) et CLI (workers artisan) partagent cette image :
# l'entrypoint ne prépare le pool FPM qu'en mode web, les workers sont exec directement.
#
# Aucun secret dans l'image : les .env / .env.docker des services ne sont JAMAIS copiés
# (COPY explicites item par item), et les variables viennent de l'environnement compose.
ARG PHP_VERSION=8.4
ARG SERVICE_LIST="auth-subscription-service catalog-boutique-service escrow-payment-service notification-chat-service troc-engine-service"

FROM php:${PHP_VERSION}-fpm-alpine AS base

ARG SERVICE_LIST

# libpq : runtime de pdo_pgsql ; fcgi : cgi-fcgi pour le healthcheck FastCGI réel.
RUN apk add --no-cache libpq fcgi \
 && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS postgresql-dev \
 && docker-php-ext-install -j"$(nproc)" pdo_pgsql bcmath pcntl \
 && apk del .build-deps

RUN addgroup -g 10001 -S app \
 && adduser -u 10001 -S -G app -h /var/www app

# ---------------------------------------------------------------------------
# Stage Composer : vendor installé --no-dev, un service après l'autre.
# ---------------------------------------------------------------------------
FROM base AS vendor

ARG SERVICE_LIST

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
RUN apk add --no-cache unzip

# auth-subscription-service
COPY services/auth-subscription-service/app /var/www/services/auth-subscription-service/app
COPY services/auth-subscription-service/bootstrap /var/www/services/auth-subscription-service/bootstrap
COPY services/auth-subscription-service/config /var/www/services/auth-subscription-service/config
COPY services/auth-subscription-service/database /var/www/services/auth-subscription-service/database
COPY services/auth-subscription-service/routes /var/www/services/auth-subscription-service/routes
COPY services/auth-subscription-service/public/index.php /var/www/services/auth-subscription-service/public/index.php
COPY services/auth-subscription-service/artisan services/auth-subscription-service/composer.json services/auth-subscription-service/composer.lock /var/www/services/auth-subscription-service/

# catalog-boutique-service
COPY services/catalog-boutique-service/app /var/www/services/catalog-boutique-service/app
COPY services/catalog-boutique-service/bootstrap /var/www/services/catalog-boutique-service/bootstrap
COPY services/catalog-boutique-service/config /var/www/services/catalog-boutique-service/config
COPY services/catalog-boutique-service/database /var/www/services/catalog-boutique-service/database
COPY services/catalog-boutique-service/routes /var/www/services/catalog-boutique-service/routes
COPY services/catalog-boutique-service/public/index.php /var/www/services/catalog-boutique-service/public/index.php
COPY services/catalog-boutique-service/artisan services/catalog-boutique-service/composer.json services/catalog-boutique-service/composer.lock /var/www/services/catalog-boutique-service/

# escrow-payment-service
COPY services/escrow-payment-service/app /var/www/services/escrow-payment-service/app
COPY services/escrow-payment-service/bootstrap /var/www/services/escrow-payment-service/bootstrap
COPY services/escrow-payment-service/config /var/www/services/escrow-payment-service/config
COPY services/escrow-payment-service/database /var/www/services/escrow-payment-service/database
COPY services/escrow-payment-service/routes /var/www/services/escrow-payment-service/routes
COPY services/escrow-payment-service/public/index.php /var/www/services/escrow-payment-service/public/index.php
COPY services/escrow-payment-service/artisan services/escrow-payment-service/composer.json services/escrow-payment-service/composer.lock /var/www/services/escrow-payment-service/

# notification-chat-service
COPY services/notification-chat-service/app /var/www/services/notification-chat-service/app
COPY services/notification-chat-service/bootstrap /var/www/services/notification-chat-service/bootstrap
COPY services/notification-chat-service/config /var/www/services/notification-chat-service/config
COPY services/notification-chat-service/database /var/www/services/notification-chat-service/database
COPY services/notification-chat-service/routes /var/www/services/notification-chat-service/routes
COPY services/notification-chat-service/public/index.php /var/www/services/notification-chat-service/public/index.php
COPY services/notification-chat-service/artisan services/notification-chat-service/composer.json services/notification-chat-service/composer.lock /var/www/services/notification-chat-service/

# troc-engine-service
COPY services/troc-engine-service/app /var/www/services/troc-engine-service/app
COPY services/troc-engine-service/bootstrap /var/www/services/troc-engine-service/bootstrap
COPY services/troc-engine-service/config /var/www/services/troc-engine-service/config
COPY services/troc-engine-service/database /var/www/services/troc-engine-service/database
COPY services/troc-engine-service/routes /var/www/services/troc-engine-service/routes
COPY services/troc-engine-service/public/index.php /var/www/services/troc-engine-service/public/index.php
COPY services/troc-engine-service/artisan services/troc-engine-service/composer.json services/troc-engine-service/composer.lock /var/www/services/troc-engine-service/

# --no-scripts : package:discover est construit au démarrage par Laravel (env disponible),
# jamais figé dans l'image. --no-dev : pas de phpunit/mockery/collision en production.
RUN set -eux; \
    for s in $SERVICE_LIST; do \
      cd "/var/www/services/$s"; \
      composer install --no-dev --no-interaction --no-progress --prefer-dist \
        --no-scripts --optimize-autoloader; \
    done

# ---------------------------------------------------------------------------
# Stage runtime : code + vendor, utilisateur non-root, FPM sur 9000.
# ---------------------------------------------------------------------------
FROM base AS runtime

ARG SERVICE_LIST

# Réglages PHP / opcache / pool FPM et scripts d'entrée : dans le stage runtime
# pour qu'une modification de ces fichiers n'invalide pas le vendor Composer.
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-djassa-php.ini
COPY docker/php/opcache.ini /usr/local/etc/php/conf.d/zz-djassa-opcache.ini
COPY docker/php/www.conf /usr/local/etc/php-fpm.d/www.conf
COPY docker/php/health.php /var/www/health.php
COPY docker/php/healthcheck.sh /usr/local/bin/djassa-healthcheck
COPY docker/php/entrypoint.sh /usr/local/bin/djassa-entrypoint

COPY --from=vendor /var/www/services /var/www/services

RUN chmod 0755 /usr/local/bin/djassa-entrypoint /usr/local/bin/djassa-healthcheck \
 && set -eux; \
    chown app:app /var/www; \
    for s in /var/www/services/*; do \
      rm -f "$s/bootstrap/cache/"*.php; \
      mkdir -p \
        "$s/bootstrap/cache" \
        "$s/storage/app/private" \
        "$s/storage/app/public" \
        "$s/storage/framework/cache/data" \
        "$s/storage/framework/sessions" \
        "$s/storage/framework/views" \
        "$s/storage/logs"; \
      chown -R app:app "$s/storage" "$s/bootstrap/cache"; \
    done

USER app
WORKDIR /var/www
EXPOSE 9000

HEALTHCHECK --interval=15s --timeout=5s --start-period=20s --retries=3 \
  CMD ["/usr/local/bin/djassa-healthcheck"]

ENTRYPOINT ["/usr/local/bin/djassa-entrypoint"]
CMD ["php-fpm", "--nodaemonize"]
