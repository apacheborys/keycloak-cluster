# Working agreement for this project

This repository is the demo stand for a family of sibling repositories in `../`: `keycloak-php-client`,
`keycloak-bridge-core`, `symfony-keycloak-bundle`, `laravel-keycloak-bridge`, `keycloak-psr15-middleware`,
`yii3-keycloak-bridge`, `standalone-keycloak-password-hashprovider-extension` (GitHub:
`keycloak-legacy-password-hash-provider-extension`) and `keycloak-event-delivery`. `docs/stack.md` lists them with
their versions.

- The plan of record is `docs/roadmap.md`. Read it before starting work, follow its order,
  tick its checkboxes and add to its review log as work lands. Do not drop items silently:
  defer them in the roadmap with a reason.
- Decisions and designs: `docs/architecture/` (ADRs, TDDs, glossary); delivery: `docs/backlog/`
  (epics, tasks, Definition of Done). Follow the flashlight rule (ADR 0001): document only what
  the current work touches. Apply the practices cited in `docs/architecture/README.md`
  (books in `~/Documents/books`). Never self-approve a Proposed ADR.
- If `docs/security-embargo/` exists locally, read its README first: it is never committed and
  constrains the order of releases.
- Review every piece of work with the `product-lifecycle-5-roles` skill, covering all five
  roles (Prototyper, Builder, Sweeper, Grower, Maintainer), before reporting it as done.
  Fix the findings or record them as deferred in the roadmap review log.
- Fresh stand: `make demo` (up, wait, bootstrap, migrate, advanced suite, JWT policy checks); `make e2e` runs the
  client e2e against it. For empty volumes without touching the stand's data use another project name:
  `docker compose stop && COMPOSE_PROJECT_NAME=<name> make demo`.
- GitHub Actions minutes are exhausted: CI runs locally. Before any push or release run
  `make test REPO=<repo>` (= `./scripts/ci-local.sh ../<repo>`) (the library's ci.yml on PHP 8.4, 8.5 and 8.6 in Docker) and
  push only what must be published — every push, tags included, starts a workflow.
- Quick library checks during work run inside the PHP image (no local PHP):
  `docker run --rm -v "$PWD/../<repo>:/w" -w /w keycloak-cluster-symfony vendor/bin/phpunit`.
