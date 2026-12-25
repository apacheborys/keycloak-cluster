# One command per job, no GitHub Actions minutes needed. `make help` lists the targets.
# COMPOSE_PROJECT_NAME is honoured, so `COMPOSE_PROJECT_NAME=fresh make demo` runs on empty volumes.

# macOS ships GNU make 3.81, which ignores .SHELLFLAGS: every recipe below stops on errors explicitly.
SHELL := bash
.DEFAULT_GOAL := help

LIBRARIES ?= keycloak-php-client symfony-keycloak-bundle
REPO ?=
CLIENT ?=
WAIT_SECONDS ?= 300
SYMFONY8_PORT ?= 8008
export SYMFONY8_PORT

.PHONY: help demo up wait bootstrap migrate suite jwt-policy test e2e demo-sf8 up-sf8 suite-sf8

help: ## List the targets
	@grep -hE '^[a-z0-9-]+:.*## ' $(MAKEFILE_LIST) | awk -F':.*## ' '{ printf "  make %-12s %s\n", $$1, $$2 }'

demo: .env up wait bootstrap migrate suite jwt-policy ## Fresh clone to a green stand: up, wait, bootstrap, migrate, suites
	@echo "Demo stand is green."

.env:
	cp .env.example .env
	@echo "Created .env from .env.example (demo credentials; edit it for anything beyond local use)."

up: .env ## Build and start the stand
	docker compose up -d --build

wait: ## Wait until both Keycloak nodes and nginx answer
	@for url in http://localhost:8081/realms/master http://localhost:8082/realms/master http://localhost:8080/realms/master; do \
	  deadline=$$(( $$(date +%s) + $(WAIT_SECONDS) )); \
	  until curl -sf -o /dev/null "$$url"; do \
	    (( $$(date +%s) < deadline )) || { echo "timeout waiting for $$url" >&2; exit 1; }; \
	    sleep 3; \
	  done; \
	  echo "ready: $$url"; \
	done

bootstrap: ## Create or reconcile the Keycloak client and service account
	./scripts/bootstrap-keycloak.sh

migrate: ## Run the Symfony database migrations
	docker compose exec -T symfony php bin/console doctrine:migrations:migrate --no-interaction

suite: ## Advanced suite (bootstrap, identifier, keys, JWT policy, flows)
	@# cache.app lives in symfony/var, shared by every compose project of this checkout: a token or keys cached
	@# from another project's Keycloak would be rejected here (401).
	docker compose exec -T symfony php bin/console cache:pool:clear cache.app --quiet
	docker compose exec -T symfony composer run keycloak:advanced-suite

jwt-policy: ## JWT issuer/audience policy checks in isolation (Python unittest)
	python3 scripts/test-jwt-policy-demo.py

test: ## Library CI locally: PHP 8.4/8.5/8.6, or Maven per Keycloak version for the extension (REPO=<name> for one)
	@for repo in $(or $(REPO),$(LIBRARIES)); do ./scripts/ci-local.sh "../$$repo" || exit 1; done

demo-sf8: .env up wait bootstrap up-sf8 suite-sf8 ## The same demo on the Symfony 8 app (./symfony8, port 8008 or SYMFONY8_PORT; ADR 0010)
	@echo "Symfony 8 demo is green."

up-sf8: .env ## Build and start the Symfony 8 app, create its database, run its migrations
	docker compose --profile sf8 up -d --build symfony8
	@# The init script runs only on a new Postgres volume; it is idempotent, so run it for older volumes too.
	docker compose exec -T postgres bash /docker-entrypoint-initdb.d/02-symfony-db.sh
	@# The container installs vendor/ on first start, then serves on $(SYMFONY8_PORT).
	@deadline=$$(( $$(date +%s) + $(WAIT_SECONDS) )); \
	until curl -s -o /dev/null http://localhost:$(SYMFONY8_PORT)/; do \
	  (( $$(date +%s) < deadline )) || { echo "timeout waiting for the Symfony 8 app" >&2; exit 1; }; \
	  sleep 3; \
	done; echo "ready: http://localhost:$(SYMFONY8_PORT)"
	docker compose exec -T symfony8 php bin/console doctrine:migrations:migrate --no-interaction

suite-sf8: ## Advanced suite on the Symfony 8 app
	docker compose exec -T symfony8 php bin/console cache:pool:clear cache.app --quiet
	docker compose exec -T symfony8 composer run keycloak:advanced-suite

e2e: ## Client e2e against the running stand (CLIENT=<path>, default ../keycloak-php-client)
	./scripts/e2e-local.sh $(CLIENT)
