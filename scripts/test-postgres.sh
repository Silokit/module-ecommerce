#!/usr/bin/env bash
# Runs the full suite, PostgreSQL integration tests included, in throwaway Docker containers.
# Code is streamed in with tar rather than bind-mounted: Docker Desktop on Linux only shares the home
# directory by default. Needs the sibling ../module-core-contracts checkout and .contracts (README).
set -euo pipefail
cd "$(dirname "$0")/../.."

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

tar -c --exclude=".phpunit.cache" module-ecommerce module-core module-core-contracts | docker run -i --rm --network "$network" \
  -e SILOKIT_TEST_PG_DSN="pgsql:host=${db};port=5432;dbname=postgres" \
  -e SILOKIT_TEST_PG_USER=silokit_ci -e SILOKIT_TEST_PG_PASSWORD=silokit_ci -e SILOKIT_REQUIRE_PG=1 \
  -e GIT_CONFIG_COUNT=1 -e GIT_CONFIG_KEY_0=safe.directory -e GIT_CONFIG_VALUE_0='*' \
  "$image" sh -c 'mkdir -p /src && tar -x -C /src && cd /src/module-ecommerce && php vendor/bin/phpunit --do-not-cache-result "$@"' -- "$@"
