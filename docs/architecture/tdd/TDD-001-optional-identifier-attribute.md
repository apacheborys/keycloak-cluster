# TDD-001. Optional identifier attribute and single reconciliation path

| | |
|---|---|
| Status | Implemented 2026-12-24 — client 0.2.0, bundle 0.2.0, stand on 0.2 (EPIC-001 closed) |
| Epic | [EPIC-001](../../backlog/epics/EPIC-001-identifier-attribute-must-not-lock-out-users.md) |
| Decisions | [0002](../adr/0002-realm-owns-undeclared-user-profile-configuration.md), [0003](../adr/0003-identifier-attribute-optional-unless-declared.md), [0004](../adr/0004-client-owns-user-profile-attribute-reconciliation.md), [0005](../adr/0005-release-identifier-requirement-change-as-0-2-0.md), [0006](../adr/0006-prove-keycloak-semantics-with-e2e.md) |
| Repos | `keycloak-php-client`, `symfony-keycloak-bundle`, `keycloak-cluster` |
| Author / date | Claude, 2026-12-24 |

## 1. Problem

`KeycloakUserIdentifierAttributeService::buildIdentifierAttribute()` hardcodes
`required: {roles: [admin, user]}`. Every user without `external-user-id` then fails the
password grant ("Account is not fully set up"). The bundle can override `required` only through
a second reconciliation path (`KeycloakBootstrapper::synchronizeRequiredConfiguration()`);
client-only consumers cannot override it at all.

## 2. Goals and non-goals

Goals
- Undeclared requirement: create optional, never touch an existing attribute's rule.
- Declared requirement (`optional` / `required(roles, scopes)`): written on create, reconciled
  on existing attributes, no write when equal.
- One read and at most one write per ensure call, all in the client.
- Bundle keeps its config keys and their meaning.

Non-goals (flashlight rule)
- CI for e2e (roadmap step 2), realm/least-privilege changes (step 2), the attribute fields
  `selector` and `group` — unchanged. Permissions are out of scope of this TDD.

## 3. Current state

```
Bundle KeycloakBootstrapper::ensureAttribute()
 ├─ client ensureUserIdentifierAttribute(dto)
 │    ├─ GET users/profile
 │    ├─ missing → POST attribute { required: [admin,user] }   ← hardcoded
 │    └─ exists  → reconcileValidators() → PUT if validators differ
 └─ if config.required !== null
      ├─ GET users/profile                                      ← second read
      └─ PUT attribute { required: config }                     ← second owner
```

## 4. Target design

### 4.1 Client API

New value object `Apacheborys\KeycloakPhpClient\ValueObject\AttributeRequirement`:

```php
final readonly class AttributeRequirement
{
    public static function optional(): self;                         // no `required` key
    public static function required(AttributeRequiredDto $rule): self; // roles/scopes or always
    public function getRule(): ?AttributeRequiredDto;                // null for optional
}
```

`EnsureUserIdentifierAttributeDto` gets a new trailing constructor argument (named arguments
are the project style, so position does not break callers):

```php
private ?AttributeRequirement $requirement = null,  // null = undeclared (ADR 0002)
public function getRequirement(): ?AttributeRequirement;
public function hasDeclaredRequirement(): bool;
```

`AttributeDto` gets `withRequired(?AttributeRequiredDto $required): self`, like
`withGroup()` / `withSelector()`.

Why a value object instead of `?AttributeRequiredDto` + `bool`: three states (undeclared,
optional, required-with-rule) cannot be expressed by one nullable without overloading `null`;
two parameters allow the invalid combination "reconcile but no rule meaning". The VO makes the
invalid state unrepresentable.

### 4.2 Client algorithm

```
ensureUserIdentifierAttribute(realm, dto):
  profile = GET users/profile                                    (1 read)
  if attribute missing:
     if !createIfMissing → LogicException (unchanged)
     POST buildIdentifierAttribute(dto)
         required = dto.requirement?.getRule()   // undeclared or optional → no key
  else:
     reconcileAttribute(realm, dto, existing)                      (≤ 1 write)
  mapper handling (unchanged)

reconcileAttribute(realm, dto, existing):
  updated = existing
  if dto.hasDeclaredValidators: updated = apply validators (unchanged logic)
  if dto.hasDeclaredRequirement:
       updated = updated.withRequired(dto.requirement.getRule())
  if updated.toArray() === existing.toArray(): return              (0 writes)
  PUT updated
  debug log: realm, attribute_name, changed fields (names only, no values)
```

`reconcileValidators()` becomes `reconcileAttribute()`; the validator part is moved without
behavior change.

**Amendment 2026-12-24 (found in TASK-004).** The update path merges the passed attribute with the
stored one, and a `null` rule means "keep the realm's rule" there (client docs, "What an update
replaces"). `withRequired(null)` alone therefore cannot make an attribute optional. Mechanism added,
backward compatible: `UpdateUserProfileAttributeDto` takes `?AttributeRequirement $requirement`
(default `null` = old behavior) and `UserProfileDto::withUpdatedAttribute()` applies it after the
merge — `optional()` removes the rule, `required()` replaces it keeping unknown fields.
`reconcileAttribute()` passes the declared requirement. Change detection compares roles and scopes
only (unknown fields are kept by the merge, so they never call for a write). ADR 0004's decision is
unchanged; flagged to the owner.

### 4.3 Bundle

`UserEntityAttributeConfig::buildEnsureAttributeDto()` maps the existing `required` config:

| Config `required` | Today | Target DTO `requirement` |
|---|---|---|
| absent / `null` | client default (required admin+user) | `null` (undeclared) |
| `false` | bundle sync removes the rule | `AttributeRequirement::optional()` |
| `true` | bundle sync sets "always" | `AttributeRequirement::required(new AttributeRequiredDto())` |
| `{roles, scopes}` | bundle sync sets the rule | `AttributeRequirement::required(new AttributeRequiredDto(roles, scopes))` |

Removed from `KeycloakBootstrapper`: `synchronizeRequiredConfiguration()`,
`requiredRulesAreEqual()`, `findAttribute()`, the `KeycloakHttpClientInterface` dependency if
nothing else uses it (check in TASK-007). `hasRequiredConfiguration()` stays only if
`requiresBootstrapSync()` still needs it.

### 4.4 Sequence after the change

```
Bundle KeycloakBootstrapper::ensureAttribute()
 └─ client ensureUserIdentifierAttribute(dto{requirement})
      ├─ GET users/profile
      ├─ missing → POST attribute { required only if declared required }
      └─ exists  → reconcileAttribute() → one PUT if validators or requirement differ
```

## 5. Test plan (test pyramid)

| Level | Repo | Cases | Task |
|---|---|---|---|
| Unit | client | `AttributeRequirement`: optional has no rule; required keeps rule; `AttributeDto::withRequired` set/replace/remove keeps `extra` | TASK-002 |
| Unit | client | create payload: undeclared → no `required`; optional → no `required`; required(roles) → exact rule | TASK-003 |
| Unit | client | existing attribute: undeclared → no write; optional removes rule; required sets/changes rule; validators + requirement changed together → exactly one PUT; equal → zero writes | TASK-004 |
| Unit | bundle | config mapping table 4.3 (4 rows); bootstrapper no longer calls `updateUserProfileAttribute` | TASK-007 |
| E2E | client | user created before ensure still gets a password-grant token; realm locked by a 0.1-style rule is healed by declared optional | TASK-005 |
| Stand | cluster | fresh volume: bootstrap → `admin` password grant 200 → advanced-suite green | TASK-009 |

Existing tests that change: `KeycloakUserIdentifierAttributeServiceTest` (create payload
assertions), bundle `KeycloakBootstrapperTest` and `UserEntityConfigTest` (required sync moves
to the client).

## 6. Fitness functions

| Id | Guards | Scope | Cadence | Where |
|---|---|---|---|---|
| FF-1 | ADR 0003: undeclared requirement creates an optional attribute | atomic | triggered (CI) | client unit |
| FF-2 | ADR 0004: ensure makes 1 read, ≤ 1 write, 0 writes when equal | atomic | triggered (CI) | client unit, counts `TestKeycloakHttpClient::getCalls()` |
| FF-3 | ADR 0003/0006: existing users keep logging in after ensure | holistic | triggered (pre-release, CI after step 2) | client e2e |
| FF-4 | ADR 0003: bootstrap on a fresh stand does not lock out `admin` | holistic | triggered (stand suite) | `keycloak:bootstrap` + check in suite |

As run (2026-12-24): GitHub Actions minutes are exhausted. FF-1/FF-2 run through
`scripts/ci-local.sh` before every push. FF-3 runs by hand against the stand before each release.
FF-4 is `keycloak:identifier-attribute:check` in `advanced-suite`. CI returns in roadmap step 2.

## 7. Rollout

1. Client PR (TASK-002…005) → e2e on stand → release 0.2.0 (TASK-006).
2. Bundle PR (TASK-007) on client `^0.2` → release 0.2.0 (TASK-008).
3. Stand PR (TASK-009): bump both, include the uncommitted baseline stand fixes, drop the
   manual profile edit.

Rollback: consumers stay on `^0.1`; nothing is migrated in Keycloak by the new version.

## 8. Risks

| Risk | Mitigation |
|---|---|
| Consumers relied on the hidden required default | Upgrade note: declare `required` explicitly to keep it |
| `toArray()` equality differs from Keycloak's normalization (key order, empty arrays) → endless PUTs | FF-2 plus an e2e assertion that a second ensure performs no write |
| Removing bundle sync changes behavior for `required: false` users | Mapping table 4.3 keeps semantics; covered by bundle unit tests |

### 8.1 Keycloak behavior, verified 2026-12-24 (TASK-005)

Keycloak 26.0.5, attribute `required: {roles: [admin, user]}`, user without a value:

| Attribute `edit` | User login (password grant / browser) | Admin API create or update of that user |
|---|---|---|
| `[admin, user]` (client ≤ 0.1.0) | blocked: "Account is not fully set up" / forced VERIFY_PROFILE form | rejected: `error-user-attribute-required` |
| `[admin]` (client ≥ 0.1.1) | allowed (the user cannot fill it in, so Keycloak does not ask) | rejected: `error-user-attribute-required` |

So after 0.1.1 the symptom of the 0.1 rule is no longer the login lock-out but the application's
user sync (and any admin edit) failing for users without a value. FF-3 checks both: login and an
admin update. The release notes of 0.2.0 must describe both symptoms.

## 9. Open questions

- None blocking. ADR approvals are tracked in TASK-001.
