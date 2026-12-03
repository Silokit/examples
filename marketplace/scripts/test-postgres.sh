#!/usr/bin/env bash
# Runs the example against PostgreSQL 16 in throwaway Docker containers. Code is streamed in with tar
# (Docker Desktop on Linux shares only the home directory). Expects the SDK checkouts at ../../sdk/php
# and `COMPOSER=composer.local.json composer install` already run.
set -euo pipefail
cd "$(dirname "$0")/../../.."

image=silokit-php-test
network=silokit-test
db=silokit-pg

docker network inspect "$network" >/dev/null 2>&1 || docker network create "$network" >/dev/null
if ! docker container inspect "$db" >/dev/null 2>&1; then
  docker run -d --name "$db" --network "$network" -e POSTGRES_USER=silokit_ci -e POSTGRES_PASSWORD=silokit_ci postgres:16 >/dev/null
fi
docker start "$db" >/dev/null
until docker exec "$db" pg_isready -U silokit_ci >/dev/null 2>&1; do sleep 1; done

if ! docker image inspect "$image" >/dev/null 2>&1; then
  docker build -t "$image" - <<'DOCKERFILE'
FROM php:8.3-cli
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev git \
 && docker-php-ext-install pdo_pgsql bcmath && rm -rf /var/lib/apt/lists/*
DOCKERFILE
fi

tar -c --exclude=".phpunit.cache" --exclude=".git" examples/marketplace sdk/php/module-core sdk/php/module-core-contracts sdk/php/module-security sdk/php/module-ecommerce \
  | docker run -i --rm --network "$network" \
  -e MARKETPLACE_TEST_PG_DSN="pgsql:host=${db};port=5432;dbname=postgres" \
  -e MARKETPLACE_TEST_PG_USER=silokit_ci -e MARKETPLACE_TEST_PG_PASSWORD=silokit_ci \
  "$image" sh -c 'mkdir -p /src && tar -x -C /src && cd /src/examples/marketplace && php vendor/bin/phpunit --do-not-cache-result "$@"' -- "$@"
