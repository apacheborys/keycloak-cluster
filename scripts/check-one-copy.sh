#!/usr/bin/env bash
# One copy of the logic (TDD-005 §6.2, TDD-006 §4.5): no bridge declares a class, interface, trait or enum that
# keycloak-bridge-core declares. Reads the installed copies, so run it after the apps' composer install
# (make up, make up-laravel, make up-yii3); a missing directory fails the check.
#
# Usage: check-one-copy.sh [laravel] [yii3] — the Symfony bundle always, and the bridges of the apps named
# (yii3: the Yii3 bridge and the PSR-15 middleware it installs).
set -euo pipefail

core=${CORE_SRC:-symfony/vendor/apacheborys/keycloak-bridge-core/src}
bridges=("${BUNDLE_SRC:-symfony/vendor/apacheborys/symfony-keycloak-bundle/src}")
for app in "$@"; do
  case "$app" in
    laravel) bridges+=("${LARAVEL_BRIDGE_SRC:-laravel/vendor/apacheborys/laravel-keycloak-bridge/src}") ;;
    yii3)
      bridges+=("${YII3_BRIDGE_SRC:-yii3/vendor/apacheborys/yii3-keycloak-bridge/src}")
      bridges+=("${PSR15_SRC:-yii3/vendor/apacheborys/keycloak-psr15-middleware/src}")
      ;;
    *) echo "one copy: unknown app $app (laravel, yii3)" >&2; exit 2 ;;
  esac
done

declared() {
  grep -rhoE '^(final |abstract |readonly )*(class|interface|trait|enum) [A-Za-z0-9_]+' --include='*.php' "$1" \
    | awk '{ print $NF }' | sort -u
}

for dir in "$core" "${bridges[@]}"; do
  [ -d "$dir" ] || { echo "one copy: $dir is missing (install the app first)" >&2; exit 1; }
done

core_names=$(declared "$core")
[ -n "$core_names" ] || { echo "one copy: no declarations found in $core" >&2; exit 1; }
status=0
for bridge in "${bridges[@]}"; do
  copies=$(comm -12 <(echo "$core_names") <(declared "$bridge"))
  if [ -n "$copies" ]; then
    echo "one copy: $bridge declares what keycloak-bridge-core declares:" >&2
    while read -r name; do echo "  $name" >&2; done <<< "$copies"
    status=1
  fi
done
[ "$status" -eq 0 ] && echo "one copy: $(echo "$core_names" | wc -l | tr -d ' ') core declarations, none in the bridges"
exit "$status"
