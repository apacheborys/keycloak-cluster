# TASK-057. Event delivery: repository skeleton, gates, transport SPI contract

| | |
|---|---|
| Status | Done 2026-12-26 — keycloak-event-delivery PR #1, merged by the owner |
| Epic | [EPIC-008](../epics/EPIC-008-keycloak-event-webhooks.md) |
| Design | [TDD-004](../../architecture/tdd/TDD-004-event-delivery-extension.md) §4.1, §4.4, §4.11, rollout step 1 |
| Repos | `keycloak-event-delivery` |
| Size | S |

## Scope

- **Build.** A Maven multi-module build (Java 17) with a parent POM holding the legacy-hash extension's gates:
  - Spotless with google-java-format AOSP;
  - SpotBugs with Find Security Bugs, where any finding fails;
  - a JaCoCo floor (line 0.90, branch 0.80) that only goes up;
  - the enforcer (pinned plugins, Java 17, Maven 3.9);
  - reproducible jars.
- **Wrapper and CI.** Maven wrapper 3.9.9, script only, so no binary jar is committed. The CI file pins its
  actions by SHA, runs on manual dispatch only, and has the Keycloak matrix line that `scripts/ci-local.sh` reads.
- **`core` module: the SPI contract of TDD-004 §4.4:**
  - `EventDeliveryTransportSpi` (`event-delivery-transport`, not internal), `DeliveryTransport` and
    `DeliveryTransportFactory`;
  - a sealed `DeliveryResult` (`Delivered`, `Retry` with an optional non-negative hint, `Dead`), matched to its
    message by id rather than by position;
  - `OutboxMessage`, with the 16 KiB payload bound, `RealmDeliverySettings` and `OperatorPolicy`;
  - `toString` never prints a payload or a setting value.
- **Not included.** The cloud transport modules are added with TASK-064 and TASK-065 rather than as empty
  modules. The dependency vulnerability scan comes with them, since the core has no third-party code to scan.

## Checks done

- Local CI (`scripts/ci-local.sh`) is green on Keycloak 26.0.5 and 26.8.4: 18 tests, 0 SpotBugs findings, the
  coverage floor met.
- In Keycloak 26.0.5 and 26.8.4 (throwaway Postgres stand), with the core jar and a settings-tab probe:
  1. **The jar loads** without errors. Server info lists an SPI only once it has a provider, so the listing is
     checked with the `http` transport (TASK-060).
  2. **Component secret.** The Admin API and partial export return it masked (`**********`). A full
     `kc.sh export` writes it **in clear**. So the README tells operators to store a vault reference
     (`${vault.<key>}`); an export then holds only the reference. This answers the question left open in
     TDD-004 §4.5.
  3. **Metrics.** With `metrics-enabled`, counters registered in Micrometer's global registry appear on the
     management port's `/metrics`. A gauge showed `NaN`, because Micrometer holds the observed object by a weak
     reference. The extension must keep a strong reference to what its gauges observe.

## Review (five roles)

- **Prototyper:** the skeleton builds and its contract is exercised. The probes answered the two questions
  TDD-004 left open.
- **Builder:** the results carry the message id, so a transport that reorders or drops results cannot settle the
  wrong row; a message without a result counts as a retry. The value types reject invalid input at construction.
- **Sweeper:**
  - one shared argument check replaced three copies;
  - there are no empty modules and no placeholder code beyond the contract the TDD fixes;
  - the wrapper has no binary jar.
- **Grower:** the README states the modules, the build and the design links. Operators get the secret-export
  advice before the first release.
- **Maintainer:**
  - the plain-text secret in full exports is documented, with the vault as the remedy;
  - the gauge pitfall is recorded for TASK-059;
  - actions are pinned and the workflow token is read-only;
  - found in review and fixed: `mvnw` downloaded Maven without checking it. It now verifies
    `distributionSha256Sum`, which was taken from a download matching Maven Central's published SHA-512;
  - the throwaway stands are stopped, with their volumes left for the owner.
