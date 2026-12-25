FROM node:26-alpine@sha256:5f34ae846dc28d3666d2929d94301a3cf79ca946c36f467525ee869dfb171e33 AS assets
WORKDIR /app
COPY package.json package-lock.json webpack.config.js ./
COPY assets ./assets
RUN npm ci --ignore-scripts
RUN npm run build

FROM php:8.6-cli@sha256:a0db6ef9e38b73a8f87ea30c1797bbb7425f4213488c98d43a25d989916b0a50 AS php-cli-base
WORKDIR /app
RUN apt-get update && apt-get install -y --no-install-recommends \
    git \
    libicu-dev \
    libsqlite3-dev \
    libzip-dev \
    pkg-config \
    sqlite3 \
    unzip \
    && docker-php-ext-install pdo pdo_sqlite intl \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e /usr/bin/composer /usr/bin/composer

FROM php-cli-base AS vendor
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-scripts

FROM php-cli-base AS test
RUN apt-get update && apt-get install -y --no-install-recommends libonig-dev \
    && docker-php-ext-install mbstring && rm -rf /var/lib/apt/lists/*
ENV APP_ENV=test
COPY composer.json composer.lock symfony.lock ./
RUN composer install --prefer-dist --no-interaction --no-scripts
COPY . .
COPY --from=assets /app/public/build ./public/build
RUN mkdir -p /app/var/data /app/var/log /app/var/cache
CMD ["php", "bin/phpunit"]

FROM php:8.6-apache@sha256:2d32fba858407e43fb6693f2c90054dede2f4277c74380910c4482f4091491ac AS app

ENV APP_ENV=prod
ENV APACHE_DOCUMENT_ROOT=/app/public
WORKDIR /app

RUN apt-get update && apt-get install -y --no-install-recommends \
    libicu-dev \
    libzip-dev \
    libsqlite3-dev \
    pkg-config \
    unzip \
    sqlite3 \
    && docker-php-ext-install pdo pdo_sqlite intl \
    && a2enmod rewrite headers \
    && sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}/!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && rm -rf /var/lib/apt/lists/*

# Drop build tools and apply Debian security updates to the runtime.
ARG SECURITY_REFRESH=manual
RUN apt-get update \
    && apt-get upgrade -y --no-install-recommends \
    && apt-mark manual "$(dpkg-query -W -f='${Package}\n' 'libicu[0-9]*')" libsqlite3-0 \
    && apt-get purge -y --auto-remove $PHPIZE_DEPS libc6-dev libicu-dev libsqlite3-dev libzip-dev \
    && rm -rf /var/lib/apt/lists/*

COPY .env composer.json composer.lock ./
COPY bin/console ./bin/console
COPY config ./config
COPY migrations ./migrations
COPY public/index.php public/.htaccess ./public/
COPY src ./src
COPY templates ./templates
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY --from=vendor /app/vendor ./vendor
COPY --from=assets /app/public/build ./public/build
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh

RUN chmod +x /usr/local/bin/entrypoint.sh \
    && mkdir -p /app/var/data /app/var/log /app/var/cache \
    && chown -R www-data:www-data /app/var

USER www-data
EXPOSE 80

ENTRYPOINT ["entrypoint.sh"]
CMD ["apache2-foreground"]
