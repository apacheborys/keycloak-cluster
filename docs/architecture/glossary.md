# Glossary (ubiquitous language)

Terms used in the documents we touch (flashlight rule). Code, docs and conversations use these
words with exactly these meanings (LDDD ch. 2). Add a term when a document starts using it.

| Term | Meaning | In code |
|------|---------|---------|
| Local user | The application's own user record (e.g. Symfony entity) | `KeycloakUserInterface` implementations |
| Local id | Stable id of the local user, independent of Keycloak | `KeycloakUserInterface::getId()` |
| Callsign | Per-application prefix that namespaces local ids inside a shared realm | bundle `callsign` config |
| Identifier attribute | Keycloak user-profile attribute holding `callsign.<local id>`; default name `external-user-id` | `EnsureUserIdentifierAttributeDto` |
| Identifier claim | JWT claim carrying the identifier attribute; default `external_user_id` | protocol mapper `oidc-usermodel-attribute-mapper` |
| Ensure | Idempotent create-or-reconcile of the identifier attribute (and its mapper) | `ensureUserIdentifierAttribute()` |
| Bootstrap | Running ensure for every configured user entity | bundle `KeycloakBootstrapper` and `keycloak:bootstrap` command |
| Declared field | A user-profile field the application explicitly asks for; it is written and reconciled | non-null DTO argument |
| Realm-owned field | A field the application does not declare; left as the realm has it (ADR 0002) | `null` DTO argument |
| Requirement | Whether Keycloak demands the attribute from a user: undeclared, optional, or required with roles/scopes | `AttributeRequirement` (planned, TDD-001) |
| Lock-out | A user cannot get a token because Keycloak demands profile data first (`VERIFY_PROFILE`, "Account is not fully set up") | — |
| Reconcile | Read the current Keycloak state, compare with the declaration, write only the difference | `reconcileAttribute()` (planned) |
| Legacy hash | A password hash made by the application before the migration (PHP, Symfony, MD5), imported into Keycloak as is | `PasswordDto` with a hash |
| Algorithm id | The `algorithm` of a Keycloak password credential; selects the `PasswordHashProvider` that verifies it | `HashAlgorithm` (client), provider factory id (extension) |
| Alias | An old algorithm id kept so that credentials imported earlier still verify; resolves to a canonical id (ADR 0011) | alias factories in the extension |
| Verify-only provider | A `PasswordHashProvider` that verifies but never encodes; Keycloak re-hashes into its own algorithm at the first login | `LegacyHashProvider` |
| Re-hash | Keycloak replacing a verified credential with one in the realm's algorithm | — |
