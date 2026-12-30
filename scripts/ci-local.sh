#!/usr/bin/env bash
# Runs a library's CI workflow locally, in Docker, for every PHP version of the matrix.
# Use it instead of GitHub Actions minutes.
#
#   ./scripts/ci-local.sh ../keycloak-php-client
#   PHP_VERSIONS="8.6" ./scripts/ci-local.sh ../symfony-keycloak-bundle
#
# Checks the working tree as it is (committed, staged, unstaged and untracked files, minus what
# .gitignore excludes), like a checkout of the commit you are about to push. Each version runs in a
# throwaway container; the host repository and its vendor/ are not touched. Steps mirror
# .github/workflows/ci.yml of the libraries: composer install, consumer install (when
# .github/consumer exists), code style, phpstan, rector (dry-run), phpunit with deprecations.
# If ci.yml has a `symfony: ['7.4', '8.2']` matrix, every PHP version runs once per Symfony line, with every
# symfony/* constraint of composer.json pinned to it (SYMFONY_VERSIONS="8.2" to pick lines).
#
# A Maven project (pom.xml, the Java extension) runs `mvn verify` in maven:3-eclipse-temurin-17 once per
# Keycloak version of its ci.yml matrix (`keycloak: ['26.0.5', '26.8.4']`, KEYCLOAK_VERSIONS to pick), with
# -Dkeycloak.version set; ~/.m2 lives in the keycloak-ci-m2 volume. Then osv-scanner checks the libraries
# shaded into the built jars (TDD-004 §4.11): a known vulnerability fails the run.
set -euo pipefail

repo="${1:?usage: $0 <path-to-library> }"
repo="$(cd "$repo" && pwd)"
workflow="$repo/.github/workflows/ci.yml"
# The PHP versions of ci.yml's matrix (`php: ['8.4', '8.5']`), else all three; PHP_VERSIONS="8.4" picks.
php_matrix="$(sed -nE "s/^ *php: *\[([^]]*)\].*/\1/p" "$workflow" 2>/dev/null | tr -d "'" | tr ',' ' ' | head -n1 || true)"
php_matrix="$(echo "$php_matrix" | xargs)"
versions="${PHP_VERSIONS:-${php_matrix:-8.4 8.5 8.6}}"
symfony_matrix="$(sed -nE "s/^ *symfony: *\[(.*)\].*/\1/p" "$workflow" 2>/dev/null | tr -d "'" | tr ',' ' ' | head -n1 || true)"
symfony_versions="${SYMFONY_VERSIONS:-$symfony_matrix}"

image_for() {
    # Bump the suffix whenever the Dockerfile below changes, so that cached images are rebuilt.
    local version="$1" image="keycloak-ci-php:$1-3"
    if ! docker image inspect "$image" >/dev/null 2>&1; then
        echo "Building $image ..." >&2
        docker build -q -t "$image" - >/dev/null <<EOF
FROM php:${version}-cli
COPY --from=composer:2.11 /usr/bin/composer /usr/local/bin/composer
RUN apt-get update \\
 && apt-get install -y --no-install-recommends git unzip libzip-dev libonig-dev libicu-dev \\
 && docker-php-ext-install mbstring intl zip \\
 && { pecl install pcov && docker-php-ext-enable pcov || echo "no pcov for PHP ${version}: coverage is skipped there"; } \\
 && rm -rf /var/lib/apt/lists/*
EOF
    fi
    echo "$image"
}

# Files a fresh checkout plus the local changes would contain.
working_tree_tar() {
    (cd "$repo" && git ls-files -z --cached --others --exclude-standard \
        | xargs -0 sh -c 'for f; do if [ -e "$f" ]; then printf "%s\0" "$f"; fi; done' sh \
        | COPYFILE_DISABLE=1 tar --no-mac-metadata --no-xattrs --null -T - -cf -)
}

if [ -f "$repo/pom.xml" ]; then
    keycloak_matrix="$(sed -nE "s/^ *keycloak: *\[(.*)\].*/\1/p" "$workflow" 2>/dev/null | tr -d "'" | tr ',' ' ' | head -n1 || true)"
    keycloak_versions="${KEYCLOAK_VERSIONS:-$keycloak_matrix}"
    declare -a results=()
    status=0
    jars="$(mktemp -d)"
    trap 'rm -rf "$jars"' EXIT
    for kc in ${keycloak_versions:-default}; do
        [ "$kc" = default ] && kc=""
        lane="Java 17${kc:+, Keycloak $kc}"
        echo "=== $lane: $(basename "$repo")"
        if working_tree_tar | docker run --rm -i -e KC="$kc" -v keycloak-ci-m2:/root/.m2 -v "$jars:/jars" \
            maven:3-eclipse-temurin-17 sh -c 'set -e; mkdir /w && tar -xf - -C /w && cd /w
                mvn -B -ntp verify ${KC:+-Dkeycloak.version=$KC}
                find . -maxdepth 3 -path "./*/target/*.jar" ! -name "original-*" -exec cp {} /jars/ \;'; then
            results+=("$lane: OK")
        else
            results+=("$lane: FAILED")
            status=1
        fi
    done
    echo "=== Shaded libraries: osv-scanner"
    if docker run --rm -v "$jars:/jars:ro" ghcr.io/google/osv-scanner:v2.3.1 \
        scan source --experimental-plugins=java/archive -r /jars; then
        results+=("Shaded libraries (osv-scanner): OK")
    else
        results+=("Shaded libraries (osv-scanner): FAILED")
        status=1
    fi
    printf '\n=== %s\n' "$(basename "$repo")"
    printf '%s\n' "${results[@]}"
    exit "$status"
fi

# The steps run inside the container: expanded there, not here.
# shellcheck disable=SC2016
steps='
set -e
mkdir /w && tar -xf - -C /w && cd /w
step() { printf "\n--- %s\n" "$1"; }
# Anonymous GitHub API calls are rate-limited (403), and without a token Composer will not fall back
# to cloning. In this throwaway copy, read VCS repositories with git over https ("no-api").
cp composer.json /tmp/composer.json.orig
for f in composer.json .github/consumer/composer.json; do
  [ -f "$f" ] && sed -i "s/\"type\": *\"vcs\",/\"type\": \"vcs\", \"no-api\": true,/" "$f"
done
if [ -n "$SYMFONY_PIN" ]; then
  step "pin Symfony $SYMFONY_PIN"
  sed -i -E "s#\"(symfony/[a-z-]+)\": \"[^\"]+\"#\"\\1\": \"$SYMFONY_PIN.*\"#" composer.json
fi
step "composer install";  composer install --no-interaction --prefer-dist --no-progress -q
if [ -f .github/consumer/composer.json ]; then
  step "install as a dependency"
  composer install --working-dir=.github/consumer --no-interaction --no-scripts --no-plugins --prefer-dist --no-progress -q
fi
# Dependency hygiene (TASK-045) checks the composer.json as committed, without the no-api edit.
if composer run-script --list 2>/dev/null | grep -q "deps:check"; then
  cp /tmp/composer.json.orig composer.json
  step "dependencies"; composer deps:check
fi
# Code style: PHP CS Fixer + PHP_CodeSniffer (cs:check, TASK-042); older branches only have phpcs.
if composer run-script --list 2>/dev/null | grep -q "cs:check"; then
  step "code style"; composer cs:check
else
  step "phpcs";      composer phpcs
fi
step "phpstan"; composer phpstan -- --no-progress
step "rector";  composer rector
step "phpunit"; vendor/bin/phpunit --display-phpunit-deprecations
# Line-coverage floor (TASK-043) where pcov exists; the PHP 8.6 image has no pecl yet.
if composer run-script --list 2>/dev/null | grep -q "test:coverage"; then
  if php -m | grep -qi "^pcov$"; then
    step "coverage floor"; composer test:coverage
  else
    step "coverage floor: skipped, no pcov on this PHP"
  fi
fi
# Mutation testing (TASK-044) once, on the first lane, as ci.yml runs it once.
if [ "$RUN_MUTATION" = 1 ] && composer run-script --list 2>/dev/null | grep -q "test:mutation"; then
  step "mutation testing"; composer test:mutation
fi
'

declare -a results=()
status=0
run_mutation=1
for version in $versions; do
    image="$(image_for "$version")"
    for symfony in ${symfony_versions:-default}; do
        [ "$symfony" = default ] && symfony=""
        lane="PHP $version${symfony:+, Symfony $symfony}"
        echo "=== $lane: $(basename "$repo")"
        if working_tree_tar | docker run --rm -i -e COMPOSER_HOME=/composer -e SYMFONY_PIN="$symfony" \
            -e RUN_MUTATION="$run_mutation" \
            -v keycloak-ci-composer-cache:/composer "$image" sh -c "$steps"; then
            results+=("$lane: OK")
        else
            results+=("$lane: FAILED")
            status=1
        fi
        run_mutation=0
    done
done

printf '\n=== %s\n' "$(basename "$repo")"
printf '%s\n' "${results[@]}"
exit "$status"
