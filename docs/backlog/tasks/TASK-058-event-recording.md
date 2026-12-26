# TASK-058. Event delivery: recording (settings, envelope, listener, outbox)

| | |
|---|---|
| Status | Done 2026-12-26 — keycloak-event-delivery PR #2, merged by the owner |
| Epic | [EPIC-008](../epics/EPIC-008-keycloak-event-webhooks.md) |
| Design | [TDD-004](../../architecture/tdd/TDD-004-event-delivery-extension.md) §4.2, §4.5, §4.6, rollout step 2; [ADR 0013](../../architecture/adr/0013-outbox-row-in-its-own-transaction-after-commit.md); [ADR 0015](../../architecture/adr/0015-catch-up-through-keycloak-stored-events.md) (event id) |
| Repos | `keycloak-event-delivery` |
| Size | M |

## Scope

- **Realm settings.** One component per realm, provider id `Event delivery` (the console shows the id as the
  tab title):
  - fields `enabled`, `transport` (the installed transports), `events` (envelope types; empty means all), then
    each transport's own fields, built at start from the installed transport factories;
  - saving validates through the chosen transport and its operator policy: the values of the options the
    transport declares in `getConfigMetadata()`, read from `spi-event-delivery-transport-<id>-*`; a second
    component in a realm is refused;
  - on Keycloak before 26.8, which has no global listeners, enabling delivery adds `event-delivery` to the
    realm's event listeners.
- **Envelope v1.** The mapping table of TDD-004 §4.6, with Keycloak's event id as the envelope id (ADR 0015).
  `changes` holds field names from `updated_*` details only; the 16 KiB bound drops `changes`. JSON schema in
  `docs/envelope-v1.json`.
- **Listener** `event-delivery`, global on 26.8. Unmapped types return before the realm is read. Any error is
  logged and never reaches the request.
- **Outbox.** `EVD_OUTBOX` from the extension's Liquibase changelog. The row is written after commit, in its
  own transaction, with native SQL:
  - on PostgreSQL, `statement_timeout` and `lock_timeout` set for the transaction (`outbox-timeout-ms`,
    default 200);
  - elsewhere, the JPA query timeout hint.
  A failure is logged at ERROR (id and type, never the payload) and counted.
- **Metrics** `event_delivery_recorded_total` and `event_delivery_record_failures_total` per realm.
- **README:** install, realm settings in the console and over REST, what is recorded, the option, uninstall.

## Checks done

On a throwaway Keycloak with PostgreSQL 17, one jar built against 26.0.5, on 26.0.5 and on 26.8.4, with a
throwaway probe transport (there is no real transport before TASK-060):

- The changelog creates the table at start.
- **Settings over REST:**
  - enabled without a transport: 400 naming the installed transports;
  - a value the transport rejects: 400 with its reason;
  - a second component: 400.
  - On 26.0.5 a transport's message with `{}` first gave 500, because Keycloak formats the message with
    `MessageFormat`. Fixed: the message is passed as a parameter, and a unit test covers braces.
- **Listener registration:** on 26.0.5 enabling delivery added `event-delivery` to the realm's listeners; on
  26.8.4 they stayed untouched and events still arrived (global listener).
- **Mapping.** One run of admin create, update, reset password, realm role, group add and remove, a self-service
  profile change, and create plus delete of a second user gave nine rows on both versions, each with the type
  of the table. The login was not recorded. `UPDATE_PROFILE` gave `changes: ["email","firstName"]` and no
  values.
- **Event ids.** Every row's id equals the id Keycloak stored for the same event: admin events
  (`ADMIN_EVENT_ENTITY`) and user events (`EVENT_ENTITY`), on both versions. This settles the open point of
  ADR 0015 for admin events.
- **Broken table** (renamed, 26.0.5): admin user create still returned 201; the log had ERROR "relation
  "evd_outbox" does not exist" with the event id.
- **Locked table** (`ACCESS EXCLUSIVE` held for 6 s, 26.0.5): admin user create returned 201 in 242 ms against
  a 31–38 ms baseline, with ERROR "canceling statement due to statement timeout".
- **Metrics:** `event_delivery_recorded_total{realm="ev"}` and `event_delivery_record_failures_total` on the
  management port.
- **Console multi-select:** the 26.8.4 console joins some multi-value fields with `##` (read in its code); the
  settings parser splits on it. A click-through of the tab was not done: a password-manager extension in the
  browser blocked automation on the sign-in page. The tab itself was checked in TASK-056.
- **Keycloak 26.8.4 build:** `getEntities()` is deprecated for removal and `Config.Scope.getPropertyNames()`
  deprecated, which fails the `-Werror` build. `getEntities()` is still required on 26.0, so the warning is
  suppressed there with a comment. The policy no longer lists a scope's names: it reads the options each
  transport declares. Re-checked on 26.8.4: a rejected value gives 400, a valid one 204, and events are recorded.
- **Not checked live:** a rolled-back change. Failed admin operations fire no event (TASK-055), so there is no
  rolled-back event to observe; the unit tests cover the rollback path.

## Moved

- **Stand profile, bootstrap and the broken-table test in `make events-e2e`** move to TASK-060. Delivery can
  only be enabled with an installed transport, and the first one, `http`, comes with TASK-060. The checks above
  were run by hand on a throwaway stand.

## Review (five roles)

- **Prototyper.** The probe transport and the hand-run stand are throwaway and not committed. Not done: the
  stand profile (moved to TASK-060) and a click-through of the tab (browser automation blocked; the tab was
  checked in TASK-056).
- **Builder.** Mapping, settings, listener and writer are separate units, 103 tests on both Keycloak lanes. Any
  error in the listener is caught, also a `create` before `postInit`. Found and fixed: a transport's message with
  braces gave 500 (`MessageFormat`). Deferred to the TASK-063 flow: a live `UPDATE_CREDENTIAL` with
  `credential_type=password` (unit-tested only).
- **Sweeper.** No settings cache of its own (Keycloak's realm cache), no JPA entity until one is needed, and a
  test-only accessor removed. Left as is: Hibernate logs its own ERROR next to ours when the insert fails; only the
  operator's log configuration can silence it.
- **Grower.** Errors name the installed transports; on 26.0 the listener is enabled for the operator; the README
  covers install, REST settings and uninstall. The outbox depth gauge comes with TASK-059.
- **Maintainer.** Constant SQL with parameters only; logs carry ids and types, never payloads; the changeSet is
  immutable and its names fit Oracle's 30 characters. Two points for TASK-059: until the dispatcher exists, rows
  of an enabled realm only accumulate (no release before it); and the timeout bounds the statement, not the wait
  for a pooled connection, which the fitness runs should measure.
