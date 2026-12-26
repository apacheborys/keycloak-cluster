# TASK-046. Stand: lint for scripts and the Dockerfile, and a drift check between the two apps

| | |
|---|---|
| Status | In review — keycloak-cluster PR (this branch) |
| Epic | EPIC-007, item 7 |
| Repos | keycloak-cluster |
| Size | S |

## What

- **`make lint`** runs pinned linter images, with each version set in the `Makefile`:
  - shellcheck v0.12.0 on `scripts/*.sh`, `symfony-entrypoint.sh` and `postgres-init/*.sh`;
  - hadolint v2.17.0 on `symfony.Dockerfile`, with `.hadolint.yaml`;
  - ruff 0.17.8, lint and format, on `scripts/*.py`, with `ruff.toml`. It targets Python 3.9, because the scripts
    run on the host's python3 (3.9.6 on macOS);
  - `scripts/check-app-drift.sh`: `src`, `tests`, `bin`, `public` and `migrations` must be identical in `symfony/`
    and `symfony8/` (ADR 0010). Config is not compared, because each Symfony version has its own recipes.
- Every exception is written down with its reason:
  - hadolint `DL3008` and `DL3070` (package pins in a local development image);
  - an inline `SC2086` ignore for `$PHPIZE_DEPS`;
  - two inline `SC2016` ignores (strings expanded elsewhere, not by this shell).

## Found and fixed

- **`bootstrap-keycloak.sh`:** `grep -q` ran inside pipes under `pipefail` (SC2337). `grep -q` exits on the first
  match, the writer upstream may then get SIGPIPE, and the condition reads as false. Bootstrap could then re-add a
  scope or keep a role it meant to remove. It now uses `grep -x … >/dev/null`, which reads all its input.
- **`symfony.Dockerfile`:**
  - `SHELL` with `pipefail`, and `curl -fsS`. A failed installer download now fails the build instead of producing a
    broken image.
- **Python scripts:**
  - the `check` argument of `subprocess.run` is explicit;
  - lambdas became functions;
  - imports are sorted, the files are formatted, and both are executable to match their shebang.
- **Shell scripts:**
  - the probe times `watch-keycloak-cluster.sh` never used are read into `_`.
- **Removed:** `symfony8/src/Migrations/.gitignore`, an empty placeholder. Migrations live in `migrations/`.

## Checks

- `make lint` is green.
- The image was rebuilt. `make bootstrap`, `suite`, `jwt-policy` (15 tests), `legacy-hash` and `suite-sf8` are
  green.

## Review (five roles)

- **Builder:**
  - one command, with exceptions and their reasons;
  - the `pipefail` race in bootstrap is fixed;
  - no findings.
- **Sweeper:**
  - the empty placeholder is gone, and lambdas and unused variables are cleaned up;
  - no findings.
- **Grower:**
  - the drift check catches a change made to one app only;
  - no findings.
- **Maintainer:**
  - linter versions are pinned;
  - a failed download now fails the image build.
- **Deferred:**
  - `make lint` stays out of `make demo`, so the demo does not need the linter images; the Definition of Done
    requires it instead;
  - the composer and symfony-cli installers are piped from `curl` without a checksum (development image only;
    item 9).
