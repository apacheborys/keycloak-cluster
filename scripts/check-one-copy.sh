#!/usr/bin/env bash
# One copy of the logic (TDD-005 §6.2, TDD-006 §4.5): no bridge declares a class, interface, trait or enum that
# keycloak-bridge-core declares. Reads the installed copies, so run it after the apps' composer install
# (make up, make up-laravel, make up-yii3); a missing directory fails the check.
#
# Usage: check-one-copy.sh [laravel] [yii3] — the Symfony bundle always, and the bridges of the apps named
# (yii3: the Yii3 bridge and the PSR-15 middleware it installs).
#
# The core is every installed copy: the Symfony app's (core 0.1) and, once installed, the Yii3 app's (core 0.2),
# so a class that moved into a newer core is found in a bridge still on the older one (post-M7 audit).
# `known` lists the copies the roadmap records, as bridge-directory:Name. They are printed, not failed, and an
# entry goes when its bridge moves to the core that has them.
set -euo pipefail

cores=("${CORE_SRC:-symfony/vendor/apacheborys/keycloak-bridge-core/src}")
newer_core=yii3/vendor/apacheborys/keycloak-bridge-core/src
[ -z "${CORE_SRC:-}" ] && [ -d "$newer_core" ] && cores+=("$newer_core")
bridges=("${BUNDLE_SRC:-symfony/vendor/apacheborys/symfony-keycloak-bundle/src}")
laravel_src=${LARAVEL_BRIDGE_SRC:-laravel/vendor/apacheborys/laravel-keycloak-bridge/src}
for app in "$@"; do
  case "$app" in
    laravel) bridges+=("$laravel_src") ;;
    yii3)
      bridges+=("${YII3_BRIDGE_SRC:-yii3/vendor/apacheborys/yii3-keycloak-bridge/src}")
      bridges+=("${PSR15_SRC:-yii3/vendor/apacheborys/keycloak-psr15-middleware/src}")
      ;;
    *) echo "one copy: unknown app $app (laravel, yii3)" >&2; exit 2 ;;
  esac
done
# laravel-keycloak-bridge 0.1 keeps the configuration that core 0.2 took over (TASK-080); its 0.2 drops it.
known=("$laravel_src:BridgeConfig" "$laravel_src:ConfigReader")

declared() {
  grep -rhoE '^(final |abstract |readonly )*(class|interface|trait|enum) [A-Za-z0-9_]+' --include='*.php' "$@" \
    | awk '{ print $NF }' | sort -u
}

for dir in "${cores[@]}" "${bridges[@]}"; do
  [ -d "$dir" ] || { echo "one copy: $dir is missing (install the app first)" >&2; exit 1; }
done

core_names=$(declared "${cores[@]}")
[ -n "$core_names" ] || { echo "one copy: no declarations found in ${cores[*]}" >&2; exit 1; }
status=0
for bridge in "${bridges[@]}"; do
  copies=$(comm -12 <(echo "$core_names") <(declared "$bridge"))
  [ -n "$copies" ] || continue
  while read -r name; do
    if grep -qxF "$bridge:$name" <<< "$(printf '%s\n' "${known[@]+"${known[@]}"}")"; then
      echo "one copy: known copy in $bridge: $name (roadmap: the bridge moves to the newer core)"
    else
      echo "one copy: $bridge declares what keycloak-bridge-core declares: $name" >&2
      status=1
    fi
  done <<< "$copies"
done
[ "$status" -eq 0 ] && echo "one copy: $(echo "$core_names" | wc -l | tr -d ' ') core declarations (${#cores[@]} core copies), no other copy in the bridges"
exit "$status"
