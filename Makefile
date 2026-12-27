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
# Legacy password hash provider (ADR 0011): a pinned release, checked against a checksum kept here, never one
# downloaded next to the jar. `make extension-local` builds EXTENSION_SRC instead, for unreleased changes.
EXTENSION_VERSION ?= 0.1.0
EXTENSION_SHA256 ?= 819b720bc6c33127cf95935ba56ad57dd8f603ac81352098ce7eacc432259c6b
EXTENSION_SRC ?= ../standalone-keycloak-password-hashprovider-extension
EXTENSION_URL = https://github.com/apacheborys/keycloak-legacy-password-hash-provider-extension/releases/download/v$(EXTENSION_VERSION)/keycloak-legacy-hash-$(EXTENSION_VERSION).jar
EXTENSION_JAR = extensions/keycloak-legacy-hash.jar
# Event delivery extension (TDD-004): built from EVENTS_SRC until release 0.1.0 is pinned here like the legacy-hash jar.
EVENTS_SRC ?= ../keycloak-event-delivery
EVENTS_JAR = extensions/keycloak-event-delivery.jar
EVENTS_SQS_JAR = extensions/keycloak-event-delivery-aws-sqs.jar
EVENTS_PUBSUB_JAR = extensions/keycloak-event-delivery-gcp-pubsub.jar
COMPOSE_EVENTS = docker compose -f docker-compose.yml -f docker-compose.events.yml

.PHONY: help demo up wait bootstrap migrate suite jwt-policy legacy-hash extension extension-local events-extension events-up events-e2e events-bootstrap events-flow events-fitness events-vectors-check test lint e2e demo-sf8 up-sf8 suite-sf8

help: ## List the targets
	@grep -hE '^[a-z0-9-]+:.*## ' $(MAKEFILE_LIST) | awk -F':.*## ' '{ printf "  make %-12s %s\n", $$1, $$2 }'

demo: .env up wait bootstrap migrate suite jwt-policy legacy-hash ## Fresh clone to a green stand: up, wait, bootstrap, migrate, suites
	@echo "Demo stand is green."

.env:
	cp .env.example .env
	@echo "Created .env from .env.example (demo credentials; edit it for anything beyond local use)."

up: .env extension ## Build and start the stand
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

legacy-hash: ## Legacy password hashes: every id and alias logs in and is re-hashed; admin console self-test
	python3 scripts/test-legacy-hash.py

extension: ## Get the pinned legacy-hash provider (EXTENSION_VERSION), checked against EXTENSION_SHA256
	@rm -f extensions/extension-password-hashprovider-*.jar
	@if [ -f extensions/.local-build ]; then \
	  echo "extensions/: locally built provider in use (rm extensions/.local-build to return to $(EXTENSION_VERSION))"; exit 0; \
	fi; \
	if [ -f $(EXTENSION_JAR) ] && echo "$(EXTENSION_SHA256)  $(EXTENSION_JAR)" | shasum -a 256 -c --status; then exit 0; fi; \
	tmp=$$(mktemp) || exit 1; \
	curl -fsSL "$(EXTENSION_URL)" -o "$$tmp" || { rm -f "$$tmp"; echo "download failed: $(EXTENSION_URL)" >&2; exit 1; }; \
	echo "$(EXTENSION_SHA256)  $$tmp" | shasum -a 256 -c --status \
	  || { rm -f "$$tmp"; echo "checksum mismatch for $(EXTENSION_URL)" >&2; exit 1; }; \
	mv "$$tmp" $(EXTENSION_JAR) && chmod 644 $(EXTENSION_JAR) && echo "extensions/: keycloak-legacy-hash $(EXTENSION_VERSION)"

extension-local: ## Build the provider from EXTENSION_SRC (unreleased changes), install it, restart Keycloak
	docker run --rm -v "$(abspath $(EXTENSION_SRC)):/w" -w /w -v keycloak-ci-m2:/root/.m2 maven:3-eclipse-temurin-17 \
	  mvn -B -q -ntp -DskipTests package
	@rm -f extensions/extension-password-hashprovider-*.jar
	cp "$$(ls -t "$(EXTENSION_SRC)"/target/keycloak-legacy-hash-*.jar | head -n1)" $(EXTENSION_JAR)
	touch extensions/.local-build
	docker compose restart keycloak-1 keycloak-2
	$(MAKE) wait

events-extension: ## Build the event delivery jars (core, aws-sqs, gcp-pubsub) from EVENTS_SRC into extensions/ (no release yet)
	docker run --rm -v "$(abspath $(EVENTS_SRC)):/w" -w /w -v keycloak-ci-m2:/root/.m2 maven:3-eclipse-temurin-17 \
	  mvn -B -q -ntp -DskipTests package
	version=$$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' "$(EVENTS_SRC)/pom.xml" | head -n1); \
	cp "$(EVENTS_SRC)/core/target/keycloak-event-delivery-$$version.jar" $(EVENTS_JAR); \
	cp "$(EVENTS_SRC)/transport-aws-sqs/target/keycloak-event-delivery-aws-sqs-$$version.jar" $(EVENTS_SQS_JAR); \
	cp "$(EVENTS_SRC)/transport-gcp-pubsub/target/keycloak-event-delivery-gcp-pubsub-$$version.jar" $(EVENTS_PUBSUB_JAR)

events-up: .env extension events-extension ## Start the stand with event delivery: receiver, ElasticMQ, Pub/Sub emulator, stand CA, short lease
	./scripts/events-tls.sh
	$(COMPOSE_EVENTS) up -d --build
	$(MAKE) wait

events-e2e: events-up ## Event delivery on both nodes: policy, signed delivery, retry, dead, node kill, broken table, TLS trust
	python3 scripts/test-events.py

events-bootstrap: ## Demo realm: event storage, the catch-up's reader client, delivery to the Symfony route
	python3 scripts/bootstrap-events.py

events-flow: events-up migrate ## Keycloak changes reach the Symfony app's local copy: webhook, catch-up, reconcile, SQS, Pub/Sub
	python3 scripts/test-events-flow.py

events-fitness: events-up ## Fitness functions (TDD-004 §6): latency with the target down or slow, restart, payloads, bound
	python3 scripts/test-events-fitness.py

events-vectors-check: ## The client's copies of the extension's signature and mapping vectors are unchanged
	@for f in signature-vectors.json mapping-vectors.json; do \
	  cmp "$(EVENTS_SRC)/docs/$$f" "../keycloak-php-client/tests/Fixtures/events/$$f" || exit 1; \
	done; echo "event vectors: the client's copies match $(EVENTS_SRC)"

test: ## Library CI locally: PHP 8.4/8.5/8.6, or Maven per Keycloak version for the extension (REPO=<name> for one)
	@for repo in $(or $(REPO),$(LIBRARIES)); do ./scripts/ci-local.sh "../$$repo" || exit 1; done

# Pinned linter images (TASK-046); raise a version on purpose, then fix what it finds.
SHELLCHECK_IMAGE ?= koalaman/shellcheck:v0.12.0
HADOLINT_IMAGE ?= hadolint/hadolint:v2.17.0
RUFF_IMAGE ?= ghcr.io/astral-sh/ruff:0.17.8

lint: ## Stand checks: shellcheck, hadolint, ruff (lint and format), the drift between symfony/ and symfony8/
	docker run --rm -v "$(CURDIR):/mnt" -w /mnt $(SHELLCHECK_IMAGE) scripts/*.sh symfony-entrypoint.sh postgres-init/*.sh
	docker run --rm -i -v "$(CURDIR)/.hadolint.yaml:/.config/hadolint.yaml:ro" $(HADOLINT_IMAGE) < symfony.Dockerfile
	docker run --rm -v "$(CURDIR):/w" -w /w $(RUFF_IMAGE) check scripts/
	docker run --rm -v "$(CURDIR):/w" -w /w $(RUFF_IMAGE) format --check scripts/
	./scripts/check-app-drift.sh
	@echo "Stand lint is green."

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
