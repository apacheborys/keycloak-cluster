# One command per job, no GitHub Actions minutes needed. `make help` lists the targets.
# COMPOSE_PROJECT_NAME is honoured, so `COMPOSE_PROJECT_NAME=fresh make demo` runs on empty volumes.

# macOS ships GNU make 3.81, which ignores .SHELLFLAGS: every recipe below stops on errors explicitly.
SHELL := bash
.DEFAULT_GOAL := help

LIBRARIES ?= keycloak-php-client symfony-keycloak-bundle
REPO ?=
CLIENT ?=
WAIT_SECONDS ?= 300

.PHONY: help demo up wait bootstrap migrate suite jwt-policy test e2e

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

test: ## Library CI locally on PHP 8.4/8.5/8.6 (REPO=<name> for one library)
	@for repo in $(or $(REPO),$(LIBRARIES)); do ./scripts/ci-local.sh "../$$repo" || exit 1; done

e2e: ## Client e2e against the running stand (CLIENT=<path>, default ../keycloak-php-client)
	./scripts/e2e-local.sh $(CLIENT)
