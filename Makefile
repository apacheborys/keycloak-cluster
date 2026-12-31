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
LARAVEL_PORT ?= 8009
export LARAVEL_PORT
YII3_PORT ?= 8010
export YII3_PORT
# Legacy password hash provider (ADR 0011): a pinned release, checked against a checksum kept here, never one
# downloaded next to the jar. `make extension-local` builds EXTENSION_SRC instead, for unreleased changes.
EXTENSION_VERSION ?= 0.1.0
EXTENSION_SHA256 ?= 819b720bc6c33127cf95935ba56ad57dd8f603ac81352098ce7eacc432259c6b
EXTENSION_SRC ?= ../standalone-keycloak-password-hashprovider-extension
EXTENSION_URL = https://github.com/apacheborys/keycloak-legacy-password-hash-provider-extension/releases/download/v$(EXTENSION_VERSION)/keycloak-legacy-hash-$(EXTENSION_VERSION).jar
EXTENSION_JAR = extensions/keycloak-legacy-hash.jar
# Event delivery extension (TDD-004): the pinned release, each jar checked against a checksum kept here.
# `make events-extension-local` builds EVENTS_SRC instead, for unreleased changes.
EVENTS_VERSION ?= 0.3.0
EVENTS_SHA256 ?= 7188c85d21a90efcf9a32898cf30d9e01982a97804553a3150d97e7292e0aa83
EVENTS_SQS_SHA256 ?= 27a0c004084251c1d1392069b1f647ec1e21271da7a9790166479f6c0a800fe3
EVENTS_PUBSUB_SHA256 ?= b781e9df290609aec5d6cca3f51fd59e1c86f760141efd5b3a78f3a1cb72c96c
EVENTS_URL = https://github.com/apacheborys/keycloak-event-delivery/releases/download/v$(EVENTS_VERSION)
EVENTS_SRC ?= ../keycloak-event-delivery
EVENTS_JAR = extensions/keycloak-event-delivery.jar
EVENTS_SQS_JAR = extensions/keycloak-event-delivery-aws-sqs.jar
EVENTS_PUBSUB_JAR = extensions/keycloak-event-delivery-gcp-pubsub.jar
COMPOSE_EVENTS = docker compose -f docker-compose.yml -f docker-compose.events.yml

.PHONY: help demo up wait bootstrap pool pool-check migrate suite jwt-policy legacy-hash extension extension-local events-extension events-extension-local events-up events-e2e events-bootstrap events-flow events-fitness events-vectors-check test lint e2e demo-sf8 up-sf8 suite-sf8 demo-laravel up-laravel suite-laravel events-flow-laravel demo-yii3 up-yii3 suite-yii3 events-flow-yii3 catch-up-schedule catch-up-schedule-laravel catch-up-schedule-yii3 console console-test console-check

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

bootstrap: ## Create or reconcile the Keycloak clients and service accounts: the shared one and one per app
	./scripts/bootstrap-keycloak.sh
	./scripts/bootstrap-app-clients.sh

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

events-extension: ## Get the pinned event delivery jars (EVENTS_VERSION: core, aws-sqs, gcp-pubsub), each checked against its checksum
	@if [ -f extensions/.events-local-build ]; then \
	  echo "extensions/: locally built event delivery in use (rm extensions/.events-local-build to return to $(EVENTS_VERSION))"; exit 0; \
	fi; \
	for spec in "keycloak-event-delivery:$(EVENTS_SHA256):$(EVENTS_JAR)" \
	            "keycloak-event-delivery-aws-sqs:$(EVENTS_SQS_SHA256):$(EVENTS_SQS_JAR)" \
	            "keycloak-event-delivery-gcp-pubsub:$(EVENTS_PUBSUB_SHA256):$(EVENTS_PUBSUB_JAR)"; do \
	  name=$${spec%%:*}; rest=$${spec#*:}; sum=$${rest%%:*}; jar=$${rest#*:}; \
	  if [ -f "$$jar" ] && echo "$$sum  $$jar" | shasum -a 256 -c --status; then continue; fi; \
	  url="$(EVENTS_URL)/$$name-$(EVENTS_VERSION).jar"; \
	  tmp=$$(mktemp) || exit 1; \
	  curl -fsSL "$$url" -o "$$tmp" || { rm -f "$$tmp"; echo "download failed: $$url" >&2; exit 1; }; \
	  echo "$$sum  $$tmp" | shasum -a 256 -c --status \
	    || { rm -f "$$tmp"; echo "checksum mismatch for $$url" >&2; exit 1; }; \
	  mv "$$tmp" "$$jar" && chmod 644 "$$jar" && echo "extensions/: $$name $(EVENTS_VERSION)"; \
	done

events-extension-local: ## Build the event delivery jars from EVENTS_SRC (unreleased changes); events-up then keeps them
	docker run --rm -v "$(abspath $(EVENTS_SRC)):/w" -w /w -v keycloak-ci-m2:/root/.m2 maven:3-eclipse-temurin-17 \
	  mvn -B -q -ntp -DskipTests clean package
	version=$$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' "$(EVENTS_SRC)/pom.xml" | head -n1); \
	cp "$(EVENTS_SRC)/core/target/keycloak-event-delivery-$$version.jar" $(EVENTS_JAR); \
	cp "$(EVENTS_SRC)/transport-aws-sqs/target/keycloak-event-delivery-aws-sqs-$$version.jar" $(EVENTS_SQS_JAR); \
	cp "$(EVENTS_SRC)/transport-gcp-pubsub/target/keycloak-event-delivery-gcp-pubsub-$$version.jar" $(EVENTS_PUBSUB_JAR)
	touch extensions/.events-local-build

events-up: .env extension events-extension ## Start the stand with event delivery: receiver, ElasticMQ, Pub/Sub emulator, stand CA, short lease
	./scripts/events-tls.sh
	$(COMPOSE_EVENTS) up -d --build
	$(MAKE) wait

events-e2e: events-up ## Event delivery on both nodes: policy, signed delivery, retry, dead, node kill, broken table, TLS trust
	python3 scripts/test-events.py

events-bootstrap: ## Demo realm: event storage, the catch-up's reader client, delivery to the Symfony route
	python3 scripts/bootstrap-events.py

events-flow: events-up migrate ## Keycloak changes reach the Symfony app's local copy: webhook contract, webhook, catch-up, reconcile, SQS, Pub/Sub
	docker compose exec -T symfony php bin/console keycloak:events:webhook-check
	python3 scripts/test-events-flow.py
	docker compose exec -T symfony php bin/console keycloak:events:copies

catch-up-schedule: events-up migrate ## The scheduled catch-up in the Symfony app: each change once, an overlapping run skipped, status OK then STALE (TDD-007)
	python3 scripts/test-catch-up-schedule.py

catch-up-schedule-laravel: events-up up-laravel ## The scheduled catch-up in the Laravel app (schedule:work)
	python3 scripts/test-catch-up-schedule.py --app laravel

catch-up-schedule-yii3: events-up up-yii3 ## The scheduled catch-up in the Yii3 app (a loop, as cron)
	python3 scripts/test-catch-up-schedule.py --app yii3

events-fitness: events-up ## Fitness functions (TDD-004 §6): latency with the target down or slow, restart, payloads, bound
	python3 scripts/test-events-fitness.py

events-vectors-check: ## The client's copies of the signature and mapping vectors match the pinned release's (EVENTS_VERSION)
	@for f in signature-vectors.json mapping-vectors.json; do \
	  url="https://raw.githubusercontent.com/apacheborys/keycloak-event-delivery/v$(EVENTS_VERSION)/docs/$$f"; \
	  tmp=$$(mktemp) || exit 1; \
	  curl -fsSL "$$url" -o "$$tmp" || { rm -f "$$tmp"; echo "download failed: $$url" >&2; exit 1; }; \
	  cmp "$$tmp" "../keycloak-php-client/tests/Fixtures/events/$$f" || { rm -f "$$tmp"; exit 1; }; \
	  rm -f "$$tmp"; \
	done; echo "event vectors: the client's copies match keycloak-event-delivery v$(EVENTS_VERSION)"

test: ## Library CI locally: PHP 8.4/8.5/8.6, or Maven per Keycloak version for the extension (REPO=<name> for one)
	@for repo in $(or $(REPO),$(LIBRARIES)); do ./scripts/ci-local.sh "../$$repo" || exit 1; done

# Pinned linter images (TASK-046); raise a version on purpose, then fix what it finds.
SHELLCHECK_IMAGE ?= koalaman/shellcheck:v0.12.0
HADOLINT_IMAGE ?= hadolint/hadolint:v2.17.0
RUFF_IMAGE ?= ghcr.io/astral-sh/ruff:0.17.8

lint: ## Stand checks: shellcheck, hadolint, ruff (lint and format), the drift between symfony/ and symfony8/
	docker run --rm -v "$(CURDIR):/mnt" -w /mnt $(SHELLCHECK_IMAGE) scripts/*.sh symfony-entrypoint.sh postgres-init/*.sh
	docker run --rm -i -v "$(CURDIR)/.hadolint.yaml:/.config/hadolint.yaml:ro" $(HADOLINT_IMAGE) < symfony.Dockerfile
	docker run --rm -i -v "$(CURDIR)/.hadolint.yaml:/.config/hadolint.yaml:ro" $(HADOLINT_IMAGE) < console/Dockerfile
	docker run --rm -v "$(CURDIR):/w" -w /w $(RUFF_IMAGE) check scripts/
	docker run --rm -v "$(CURDIR):/w" -w /w $(RUFF_IMAGE) format --check scripts/
	docker run --rm -v "$(CURDIR):/w" -w /w/console $(RUFF_IMAGE) check .
	docker run --rm -v "$(CURDIR):/w" -w /w/console $(RUFF_IMAGE) format --check .
	./scripts/check-app-drift.sh
	@echo "Stand lint is green."

console: .env ## The stand console (TDD-008): the stand's processes live at http://localhost:8095 (CONSOLE_PORT)
	$(COMPOSE_EVENTS) up -d postgres
	@until $(COMPOSE_EVENTS) exec -T postgres pg_isready -q; do sleep 1; done
	./scripts/console-grants.sh
	$(COMPOSE_EVENTS) --profile console up -d --build stand-console
	@echo "Stand console: http://localhost:$${CONSOLE_PORT:-8095}"

console-test: ## The stand console's unit tests, in its image
	$(COMPOSE_EVENTS) --profile console build stand-console
	$(COMPOSE_EVENTS) --profile console run --rm --no-deps stand-console python3 -m unittest discover -s tests -t . -v

console-check: console ## The stand console against the running stand: an event flow shows on its stream (scripts/test-console.py)
	python3 scripts/test-console.py

pool: events-up bootstrap migrate up-sf8 up-laravel up-yii3 events-bootstrap ## One pool of users, four apps (TDD-009): each app's client, and every app a destination of the realm's events
	python3 scripts/bootstrap-destinations.py
	@echo "Try it: docker compose exec laravel php artisan keycloak:pool create anna.kowalska (then update or delete it from another app)"

pool-check: ## A change by one app reaches all four: Laravel creates, Yii3 updates, Symfony 8 deletes (scripts/test-pool.py)
	python3 scripts/test-pool.py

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

demo-laravel: .env up wait bootstrap migrate up-laravel suite-laravel ## The Laravel app on laravel-keycloak-bridge (./laravel, port 8009 or LARAVEL_PORT; TASK-073)
	@echo "Laravel demo is green."

up-laravel: .env ## Build and start the Laravel app, create its database, run its migrations
	docker compose --profile laravel up -d --build laravel
	@# The init script runs only on a new Postgres volume; it is idempotent, so run it for older volumes too.
	docker compose exec -T postgres bash /docker-entrypoint-initdb.d/02-symfony-db.sh
	@# The container installs vendor/ on first start, then serves on $(LARAVEL_PORT).
	@deadline=$$(( $$(date +%s) + $(WAIT_SECONDS) )); \
	until curl -s -o /dev/null http://localhost:$(LARAVEL_PORT)/up; do \
	  (( $$(date +%s) < deadline )) || { echo "timeout waiting for the Laravel app" >&2; exit 1; }; \
	  sleep 3; \
	done; echo "ready: http://localhost:$(LARAVEL_PORT)"
	docker compose exec -T laravel php artisan migrate --force

suite-laravel: ## Laravel app: its advanced suite, bootstrap, export and first login, JWT answers and command results equal to the Symfony app's, one copy of the logic
	./scripts/check-one-copy.sh laravel
	docker compose exec -T laravel composer run keycloak:advanced-suite
	python3 scripts/test-laravel.py
	python3 scripts/test-app-parity.py

events-flow-laravel: events-up up-laravel ## Keycloak changes reach the Laravel app: webhook contract, webhook, catch-up, reconcile, SQS, Pub/Sub
	docker compose exec -T laravel php artisan keycloak:events:webhook-check
	python3 scripts/test-events-flow.py --app laravel
	docker compose exec -T laravel php artisan keycloak:events:copies

demo-yii3: .env up wait bootstrap migrate up-yii3 suite-yii3 ## The Yii3 app on yii3-keycloak-bridge (./yii3, port 8010 or YII3_PORT; TASK-079)
	@echo "Yii3 demo is green."

up-yii3: .env ## Build and start the Yii3 app, create its database and tables
	docker compose --profile yii3 up -d --build yii3
	docker compose exec -T postgres bash /docker-entrypoint-initdb.d/02-symfony-db.sh
	@# The container installs vendor/ on first start, then serves on $(YII3_PORT).
	@deadline=$$(( $$(date +%s) + $(WAIT_SECONDS) )); \
	until curl -s -o /dev/null http://localhost:$(YII3_PORT)/; do \
	  (( $$(date +%s) < deadline )) || { echo "timeout waiting for the Yii3 app" >&2; exit 1; }; \
	  sleep 3; \
	done; echo "ready: http://localhost:$(YII3_PORT)"
	docker compose exec -T yii3 ./yii stand:schema

suite-yii3: ## Yii3 app: its advanced suite, bootstrap, export and first login, JWT answers, the outage, command results equal to the Symfony app's
	./scripts/check-one-copy.sh yii3
	docker compose exec -T yii3 composer run keycloak:advanced-suite
	python3 scripts/test-yii3.py
	python3 scripts/test-app-parity.py --apps symfony,yii3

events-flow-yii3: events-up up-yii3 ## Keycloak changes reach the Yii3 app: webhook contract, webhook, catch-up, reconcile, SQS, Pub/Sub
	docker compose exec -T yii3 ./yii keycloak:events:webhook-check
	python3 scripts/test-events-flow.py --app yii3
	docker compose exec -T yii3 ./yii keycloak:events:copies
