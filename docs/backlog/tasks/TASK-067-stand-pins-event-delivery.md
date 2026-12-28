# TASK-067. The stand runs the released event delivery jars, pinned with checksums

| | |
|---|---|
| Status | Done 2026-12-28 — stand #67 merged |
| Epic | [EPIC-008](../epics/EPIC-008-keycloak-event-webhooks.md) |
| Design | [TDD-004](../../architecture/tdd/TDD-004-event-delivery-extension.md) §4.10 (amended) |
| Repos | `keycloak-cluster` |
| Size | S |

## Scope

- keycloak-event-delivery 0.1.0 was released on 2026-12-27 (release PR #8, tag `v0.1.0`): three jars, each with a
  `.sha256`. Two clean builds gave the same bytes.
- `make events-extension` now works like `make extension` for the legacy-hash jar:
  - it downloads `EVENTS_VERSION` from the GitHub release;
  - it checks each jar against the checksum kept in the Makefile (`EVENTS_SHA256`, `EVENTS_SQS_SHA256`,
    `EVENTS_PUBSUB_SHA256`), never one downloaded next to the jar;
  - it keeps a jar that already matches, and refuses a mismatch without replacing the jar in place.
- `make events-extension-local` builds the three jars from `EVENTS_SRC`, as `make events-extension` did before. It
  leaves `extensions/.events-local-build` (gitignored), so `make events-up` keeps the local jars until the file is
  deleted.
- `make events-vectors-check` compares the client's vector copies with `docs/` of the tag `v$EVENTS_VERSION`, so it
  no longer needs a sibling checkout.
- The stand's event targets no longer need `../keycloak-event-delivery` or a Maven build.
- Docs: README, `docs/stand/running.md`, TDD-004 §4.10.

To move to a new release: set `EVENTS_VERSION` and the three checksums from that release's notes. Then run
`make events-e2e` and `make events-flow`.

## Checks

- `make events-extension`:
  - on a stand with the pre-release jars, it downloads all three;
  - run again, it does nothing;
  - with a wrong `EVENTS_PUBSUB_SHA256`, it fails with "checksum mismatch" and leaves the installed jar alone.
- `make events-extension-local` followed by `make events-extension` keeps the local jars. With the marker deleted,
  `make events-extension` returns to 0.1.0.
- With `clean`, a local build of the `v0.1.0` tree gives the release's three checksums. Without `clean`, the shaded
  jars came out different (see the five-role review).
- Inside `keycloak-1`, the providers' checksums are the release's.
- `make events-e2e` passes 9/9.
- `make events-flow` passes webhook, catch-up, reconcile, SQS and Pub/Sub.
- `make events-vectors-check` matches v0.1.0.
- `make lint` is green.

## Five-role review

- **Prototyper.** Nothing thrown away. The local build stays, for changes not yet released.
- **Builder.**
  - The download goes to a temp file and is checked before it replaces the jar.
  - A failure stops at the first bad jar. Jars that already matched stay, so a rerun converges.
  - Found: without `clean`, a local build reused a stale `target/` and the shaded jars no longer matched the
    release. `events-extension-local` now runs `clean package`.
- **Sweeper.** The pre-release comment and the TDD's "until 0.1.0" line are gone. `EVENTS_SRC` is used only by the
  local build.
- **Grower.** A fresh clone gets event delivery with about 12.7 MB of downloads, and no Maven build or sibling
  repository.
- **Maintainer.**
  - The checksums live in this repository, so a replaced release asset is refused.
  - The tag ruleset still has the admin bypass (recorded earlier). The checksums cover the jars but not the
    vectors check, which reads the tag. That check only compares test data.
