#!/usr/bin/env bash
# The Symfony 7.4 and 8 apps share their code (ADR 0010): src, tests, bin, public and migrations must stay the same.
# Config differs on purpose (each Symfony version's recipes), so it is not compared.
set -euo pipefail
cd "$(dirname "$0")/.."
status=0
for dir in src tests bin public migrations; do
  if ! diff -r "symfony/$dir" "symfony8/$dir"; then
    echo "symfony/$dir and symfony8/$dir differ: change both apps." >&2
    status=1
  fi
done
exit "$status"
