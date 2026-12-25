#!/bin/sh
set -eu
umask 027

mkdir -p /app/var/data /app/var/log /app/var/cache

if [ "${APP_ENV:-prod}" = "prod" ]; then
  php bin/console cache:clear --no-warmup --env=prod
  php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
fi

exec "$@"
