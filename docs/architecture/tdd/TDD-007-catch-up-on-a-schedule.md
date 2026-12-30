# TDD-007. Catch-up on a schedule, in the background

| | |
|---|---|
| Status | Accepted 2026-12-30 by the owner, with the recommendations of §9 |
| Epic | [EPIC-010](../../backlog/epics/EPIC-010-catch-up-on-a-schedule.md) (milestone M8) |
| Decision | [ADR 0015](../adr/0015-catch-up-through-keycloak-stored-events.md) (Accepted: catch-up through Keycloak's stored events); [ADR 0013](../adr/0013-outbox-row-in-its-own-transaction-after-commit.md) (the reconcile is part of the contract); [ADR 0016](../adr/0016-shared-bridge-core-for-framework-adapters.md) (logic in the core, the bridges adapt) |
| Builds on | [TDD-004](TDD-004-event-delivery-extension.md) §4.9 (the catch-up and reconcile commands); [TDD-006](TDD-006-psr15-middleware-psr16-and-yii3.md) §4.6 (the core's shared assembly) |
| Repos | `keycloak-bridge-core`, `symfony-keycloak-bundle`, `laravel-keycloak-bridge`, `yii3-keycloak-bridge`, `keycloak-cluster` |
| Author / date | Claude, 2026-12-30 |

## 1. Problem

The owner asked on 2026-12-30 for a job that runs in the background, for example every 10 minutes, takes every
event since the previous run, and applies what push missed through the same handlers as the webhook.

The command exists in all three bridges (`keycloak:events:catch-up`, TDD-004 §4.9). Four things are missing to run
it unattended:

1. **No schedule.** The stand calls catch-up only from its event-flow checks. The docs say "for example every
   5 minutes", with no recipe for any framework.
2. **No guard against overlapping runs.** No bridge takes a lock.
   - The dedupe in `KeycloakEventHandler` checks the id and writes it after dispatch. Two runs at once can dispatch
     the same event twice. This is harmless, because handlers are idempotent, but it is noise.
   - The slower run can save an older cursor. The next run then re-reads those pages.
   - On several hosts with the same cron entry, this happens on every run.
3. **No health signal.** Nothing records when catch-up last succeeded. A dead scheduler, or a cursor lost with a
   cleared cache (every run then fails, as designed), goes unnoticed. Once Keycloak's stored events expire
   (7 days suggested in ADR 0015), only the full reconcile can recover.
4. **The safety net is not scheduled.** A transaction longer than the 60-second overlap, or an expired event,
   needs the reconcile. Nothing runs it.

## 2. Goals and non-goals

Goals:
- A documented, tested way to run catch-up on a schedule in Symfony, Laravel and Yii3.
- At most one run per realm at a time, across hosts, when the app gives a shared lock store.
- An exit code for monitoring: has catch-up succeeded within the expected time?
- The same for the reconcile, on a slower schedule.
- The stand runs it in the background and proves it.

Non-goals:
- A scheduler of our own. Each framework has one, or cron does the job.
- Exactly-once delivery. The contract stays at least once with idempotent handlers (TDD-004).
- Keycloak 26.0, which lacks the events API (ADR 0015). There the scheduled reconcile is the only option.
- The outbox for the app's writes to Keycloak (roadmap Step 6, deferred).

## 3. Current state

- `EventsCatchUp::run(realm, from, maxPages)` in the core reads pages, hands each event to `KeycloakEventHandler`,
  and saves the cursor after each page through `CatchUpCursorStoreInterface`. The default store is a PSR-6 pool
  (`CacheCatchUpCursorStore`).
- `EventsReconciler` walks every user and dispatches `KeycloakUserReconciled`, and `KeycloakUserMissing` through
  an optional `LocalUserIteratorInterface`.
- Each bridge has its own console command around them. Without a stored cursor, catch-up fails and asks for
  `--since` or `--from-start`.

## 4. Target design

### 4.1 Lock (core, adapted by each bridge)

```php
namespace Apacheborys\KeycloakBridgeCore\Events;

interface JobLockInterface
{
    /** Takes the lock for $name without waiting; null when another run holds it. */
    public function acquire(string $name, int $ttlSeconds): ?JobLeaseInterface;
}

interface JobLeaseInterface
{
    /** Releases only this lease: after its TTL expired, another run's lock stays. */
    public function release(): void;
}
```

- The lease, not the name, releases the lock. A run that outlived its TTL must not release the lock that the next
  run took. Symfony Lock, Laravel's cache locks and `yiisoft/mutex` all keep an owner token for this.

- The core takes it optionally in `EventsCatchUp` and `EventsReconciler`, through `BridgeServices`. With no lock,
  they behave as today.
- Names: `keycloak_bridge.catch_up.<sha256(realm)>` and `keycloak_bridge.reconcile.<sha256(realm)>`.
- A busy lock is not an error. The command says that another run is in progress, logs it at INFO, and exits 0, so
  that a scheduler does not alert.
- The TTL defaults to 15 minutes, and is configurable. It covers a crashed run that never released. A run longer
  than the TTL loses the lock, and an overlap is possible again. That overlap is harmless (§1), and `--max-pages`
  bounds a run.
- Adapters:
  - **Symfony:** `symfony/lock` `LockFactory`, when the app has one (`lock` service). It is a suggestion, not a
    requirement.
  - **Laravel:** `Cache::store(cache_store)->lock()`. The database, file, Redis, Memcached and DynamoDB stores
    support it. The array store locks only within one process; `keycloak:check` already warns about such a store.
  - **Yii3:** `yiisoft/mutex` `MutexFactoryInterface`, when bound. Also a suggestion.
- Without an adapter, the catch-up and reconcile commands print a warning on each run that overlapping runs are not
  prevented. `keycloak:check` (Laravel, Yii3) says the same; the bundle has no such command.

### 4.2 Last run (core)

```php
interface JobStatusStoreInterface
{
    public function recordSuccess(string $job, string $realm, DateTimeImmutable $at, array $counts): void;
    public function recordFailure(string $job, string $realm, DateTimeImmutable $at, string $error): void;
    public function last(string $job, string $realm): ?JobStatus;
}
```

- The default store is the same cache pool as the cursor (`CacheJobStatusStore`). Keys:
  `keycloak_bridge.status.<job>.<sha256(realm)>`.
- A run records success even when there was nothing new. Counts: dispatched, duplicates, pages; for the reconcile,
  users and missing.
- A failure records the exception class and its message, cut to 500 characters. The message comes from the client
  and holds no response body and no personal data, as the logs already rely on.
- `CatchUpCursorStoreInterface` does not change, so custom cursor stores keep working.

### 4.3 Status command (each bridge)

`keycloak:events:status [--realm=] [--max-age=30m] [--job=catch-up|reconcile]`

- It prints the last success and the last failure of each job.
- It exits 1 when the last success is older than `--max-age`, or there is none; otherwise 0. A monitor (cron with
  mail, a Kubernetes probe, a Nagios check) runs it.
- The default `--max-age` for catch-up is 30 minutes: three missed runs at 10 minutes.

### 4.4 Schedule recipes (each bridge's README)

- **Symfony:** `symfony/scheduler` with a `RecurringMessage::every('10 minutes', …)` that runs the command, or
  cron. The reconcile runs daily.
- **Laravel:** `Schedule::command('keycloak:events:catch-up')->everyTenMinutes()->onOneServer()`, and the reconcile
  `->daily()`. `onOneServer()` uses the same cache lock as §4.1. Laravel's `withoutOverlapping()` is not needed,
  because the command takes the lock itself.
- **Yii3:** cron (`*/10 * * * * ./yii keycloak:events:catch-up`).
- **All:** the first deploy runs `--since=now` once, and the status command is wired into monitoring.

The bridges do not register a schedule themselves. The app owns its scheduler, and an auto-registered job would run
before the first `--since`.

### 4.5 Stand

- Each app gets a background runner, `CATCH_UP_INTERVAL` seconds apart (600 by default):
  - Symfony apps: a `scheduler` service running `messenger:consume scheduler_keycloak`;
  - Laravel: `schedule:work`;
  - Yii3: a shell loop around the command, as cron would run it.
- A new check, `scripts/test-catch-up-schedule.py`, runs for each app with a short interval:
  1. push delivery off;
  2. changes in Keycloak (profile, email, role, delete);
  3. wait for one scheduled run;
  4. each change reached the local copy exactly once;
  5. two runs started together: one dispatches, the other reports a run in progress;
  6. `keycloak:events:status` exits 0, then 1 once the runner is stopped past `--max-age`.
- The stand's apps get `symfony/lock` and `yiisoft/mutex`, on its PostgreSQL or file store.

## 5. Test plan (test pyramid)

- **Unit (core):**
  - `EventsCatchUp` and `EventsReconciler` with a busy lock dispatch nothing and save nothing;
  - the lease is released when the run throws, and a stale lease does not release a newer lock;
  - success and failure are recorded with their counts;
  - the cache status store round-trips and ignores a malformed value.
- **Unit (each bridge):**
  - the lock adapter;
  - the status command's exit codes;
  - the commands warn without a lock; `keycloak:check` warns about a process-local store.
- **Stand:** §4.5, for all three apps.
- **Mutation testing** stays at the current floors.

## 6. Fitness functions

- `check-one-copy.sh`: the lock, the status store and the run logic live only in the core.
- App parity (`test-app-parity.py`) gains `keycloak:events:status`, so the three apps answer the same.

## 7. Rollout

| Package | Release | Why |
|---|---|---|
| keycloak-bridge-core | 0.3.0 | new interfaces and optional constructor arguments (additive) |
| symfony-keycloak-bundle | 0.8.0 | needs core 0.3, so it drops core 0.1 and client 0.8. The 0.7 aliases of the old event class names go, as the CHANGELOG announced |
| laravel-keycloak-bridge | 0.3.0 | lock adapter, status command |
| yii3-keycloak-bridge | 0.2.0 | lock adapter, status command |

Then the stand moves to them, and runs its checks on a fresh clone.

## 8. Risks

| Risk | Mitigation |
|---|---|
| A lock store that is not shared across hosts gives a false sense of safety | `keycloak:check` (Laravel, Yii3) warns about process-local stores; the READMEs say the lock must be shared |
| A stuck lock blocks catch-up until its TTL | The TTL bounds it; the status command alerts once runs stop succeeding |
| The status lives in a cache that is cleared | Then the status command exits 1 at once, which is the right alarm: the cursor went with it |
| The bundle 0.8 drops the 0.7 aliases | Announced since 0.7.0; the upgrade notes say what to rename |

## 9. Decisions (the owner, 2026-12-30: the recommendations below)

1. **A lock interface in the core with framework adapters (recommended)**, or locks only in the schedule recipes
   (`onOneServer()`, cron with `flock`)? Recipes alone leave a manual run free to overlap a scheduled one, and
   `flock` works on one host only.
2. **A separate `keycloak:events:status` command (recommended)**, or a `--max-age` option on `keycloak:check`?
   `keycloak:check` also calls Keycloak, a monitor should not depend on Keycloak being up to report a dead
   scheduler, and the bundle has no `keycloak:check`.
3. **Recipes only, no schedule registered by the bridges (recommended)**, or an opt-in
   `events.catch_up.schedule` setting in the Laravel bridge, which can register a schedule safely?
4. **Bundle 0.8.0 drops the 0.7 aliases at the same time (recommended)**, or a 0.7.x line that keeps them? Keeping
   them means a second bundle release line on core 0.3.

## 10. Review (five roles, 2026-12-30)

- **Prototyper.** The quick paths (cron with `flock`, a stand-only loop) are kept as the alternatives of §9 Q1 and
  Q3. Nothing is built before the owner decides.
- **Builder.** Found: a lock released by name could free a lock that the next run took after the TTL expired. Fixed
  here: `acquire()` returns a lease that releases only itself (§4.1).
- **Sweeper.** No scheduler of our own and no new cursor interface. The run logic, the lock use and the status stay
  in the core, and each bridge adds one adapter and one command.
- **Grower.** A forgotten first `--since` shows up at once: the status command exits 1 when there was never a
  successful run. The recipes are the path a developer copies.
- **Maintainer.** The status command reads only the cache, so it works while Keycloak is down. Failure messages are
  cut and hold no response body. The bundle 0.8.0 breaking change was announced in 0.7.0 and goes with upgrade
  notes.

## 11. As built (TASK-082, 2026-12-30)

What the code does where it differs from §4, with the reason:

1. **A `JobRunner` in the core instead of lock and status arguments on `EventsCatchUp` and `EventsReconciler`.**
   The runner takes the lock, reads nothing itself, runs the job as a closure, records the outcome and releases the
   lease in `finally`. The two services stay unchanged, and the bridges call one method: `run(job, realm, fn)`. The
   catch-up's closure reads the cursor under the lock, so two runs never start from the same cursor.
2. **Lock keys `keycloak_bridge.lock.<job>.<sha256(realm)>`**, apart from the cursor and status keys, because
   Laravel's cache lock shares the store with them.
3. **`JobReport` in the core**: the status command's lines, `--max-age` parsing (`90`, `90s`, `30m`, `2h`, `7d`) and
   the exit code. The three commands are the same and only print it.
4. **yiisoft/mutex takes no TTL.** A file mutex goes with its process; Redis keeps its own. The Yii3 adapter passes
   only the name.
5. **Bundle 0.8.0 uses `lock.factory` when the app has one** (`symfony/lock` with `framework.lock`; Symfony 8 sets
   it when the package is installed, Symfony 7.4 needs it set), and also drops `symfony/event-dispatcher` from its
   requirements: only the removed `EventDispatcherSink` used it.
6. **keycloak-psr15-middleware 0.1.3** accepts core 0.3, which the Yii3 bridge 0.2.0 needs.
7. **The stand's own `keycloak:events:status` is renamed `keycloak:events:copies`.** The stand apps had a demo
   command under that name (local copies, events received, the cursor); the bridges' command now owns the name.
8. **The stand's runners are opt-in** (compose profile `schedule`). The other flows check that the copies change
   only through the path they test, and a runner every 10 minutes would break that at random.
   `scripts/test-catch-up-schedule.py` starts them with a 5-second interval (Laravel's scheduler: every 10 s).
   Item 5 of §4.5 uses `keycloak:events:hold-lock`, a stand command that holds the lock through the bridge's own
   runner, instead of two runs started together, which would overlap only by chance.
9. **Locks on the stand:** a PostgreSQL advisory lock (Symfony), Laravel's file cache lock, and Yii3's file mutex in
   `runtime/`. The advisory lock and the file mutex go with a killed process. Laravel's cache lock stays until its
   TTL, so a runner stopped in the middle of a run blocks the catch-up for `lock_ttl` seconds, as §8 says. The
   stand sets 60 s, and the check waits for the lock first.

