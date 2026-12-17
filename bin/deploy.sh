#!/usr/bin/env bash
# Production deploy step, run on the server from ~/tally after the tag is
# checked out. Builds and (re)starts the stack, then migrates and caches config.
set -euo pipefail

COMPOSE="docker compose -f docker-compose.yml -f docker-compose.prod.yml"

# --pull so a redeploy picks up base-image security patches (e.g. PHP 8.5.12)
$COMPOSE build --pull
# vendor/node_modules are anonymous volumes; without -V the containers keep the
# previous image's packages and a new composer dependency never lands.
$COMPOSE up -d --renew-anon-volumes

# The app container may still be running its boot entrypoint; retry until the
# migrate command lands, then warm the framework caches for production.
for _ in $(seq 1 15); do
    $COMPOSE exec -T app php artisan migrate --force && break || sleep 4
done

# bootstrap/cache is bind-mounted, so its package manifest outlives the image.
$COMPOSE exec -T app php artisan package:discover
$COMPOSE exec -T app php artisan optimize

docker image prune -f
