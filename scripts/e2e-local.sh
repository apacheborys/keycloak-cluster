#!/usr/bin/env bash
# Client e2e against the running stand, from the client's working tree (like ci-local.sh: a fresh copy is
# installed inside the container, so the checkout's own vendor/ and lock file are never used or changed).
# The container joins keycloak-1's network namespace, so the stand is reached at localhost:8080 and the
# issuer matches the one the stand publishes.
#
# Usage: ./scripts/e2e-local.sh [path-to-keycloak-php-client]
set -euo pipefail
cd "$(dirname "$0")/.."

repo="${1:-../keycloak-php-client}"
keycloak="$(docker compose ps -q keycloak-1)"
[ -n "$keycloak" ] || { echo "error: the stand is not running (docker compose up -d)" >&2; exit 1; }

# Read single values; .env is not valid shell, so it is never sourced. Passed by name, not on the command line.
KEYCLOAK_E2E_ADMIN_USERNAME="$(grep -E '^KC_BOOTSTRAP_ADMIN_USERNAME=' .env | head -n1 | cut -d= -f2-)"
KEYCLOAK_E2E_ADMIN_PASSWORD="$(grep -E '^KC_BOOTSTRAP_ADMIN_PASSWORD=' .env | head -n1 | cut -d= -f2-)"
export KEYCLOAK_E2E_ADMIN_USERNAME KEYCLOAK_E2E_ADMIN_PASSWORD

(cd "$repo" && git ls-files -z --cached --others --exclude-standard \
    | xargs -0 sh -c 'for f; do [ -e "$f" ] && [ "$f" != composer.lock ] && printf "%s\0" "$f"; done' sh \
    | COPYFILE_DISABLE=1 tar --no-mac-metadata --no-xattrs --null -T - -cf -) \
| docker run --rm -i --network "container:$keycloak" \
    -e KEYCLOAK_E2E_BASE_URL=http://localhost:8080 -e KEYCLOAK_E2E_ADMIN_USERNAME -e KEYCLOAK_E2E_ADMIN_PASSWORD \
    -e COMPOSER_HOME=/composer -v keycloak-ci-composer-cache:/composer keycloak-cluster-symfony sh -c '
        set -e
        mkdir /w && tar -xf - -C /w && cd /w
        composer install --no-interaction --prefer-dist --no-progress -q
        vendor/bin/phpunit --testsuite e2e'
