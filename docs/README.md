# Documentation

This directory contains implementation-oriented documentation for the local stack and for the two demo libraries used in this repository:

- `apacheborys/keycloak-php-client`
- `apacheborys/symfony-keycloak-bundle`

The goal is to show realistic integration patterns, not only isolated API calls.

## Project work

- [The stack](./stack.md) — versions that work together, and the rules operators keep
- [Roadmap](./roadmap.md) — order of work and review log
- [Architecture](./architecture/README.md) — ADRs, technical design docs, glossary
- [Backlog](./backlog/README.md) — epics, tasks, Definition of Done

## The stand

- [Running the stand](./stand/running.md)
- [Checks and flows](./stand/checks.md)
- [Permissions the bridge needs](./stand/permissions.md)
- [Failover and load runs](./stand/operations.md)

## Documentation map

- [Use Case 1: Migrating Existing Symfony Users to Keycloak](./use-cases/01-migrating-existing-users-to-keycloak.md)
- [Use Case 2: Delegating Authentication and Authorization to Keycloak](./use-cases/02-delegating-authentication-to-keycloak.md)
- [Use Case 3: Local Registration with Keycloak as Source of Truth](./use-cases/03-local-registration-with-keycloak-source-of-truth.md)
- [Use Case 4: JWT Identification for Protected Symfony Resources](./use-cases/04-jwt-identification-and-authorization.md)
- [Use Case 5: Custom User Mapper for Advanced Domain Mapping](./use-cases/05-custom-user-mapper.md)
- [Use Case 6: Role Lifecycle Automation and JWT Role Verification](./use-cases/06-role-management-lifecycle.md)
- [Use Case 7: Operating Without Persisted Keycloak Id](./use-cases/07-local-id-fallback-without-persisted-keycloak-id.md)
- [Use Case 8: JWT issuer, audience and requesting client](./use-cases/08-jwt-issuer-audience-azp.md)

## Quick validation

`make demo` from the project root takes a fresh clone to a green stand. What it checks and how to run each flow
alone: [Checks and flows](./stand/checks.md); the library behaviour the flows rely on:
[What the stand shows about the libraries](./stand/checks.md#what-the-stand-shows-about-the-libraries).

## Design principles used in examples

- Symfony app code should prefer `KeycloakServiceInterface` and related public service interfaces.
- When a library behavior gap is under validation, this demo may explicitly use other public interfaces such as `KeycloakHttpClientInterface`, but keeps that usage isolated in flow services and documents why it exists.
- Flow inputs are validated with `symfony/validator` before any Keycloak network call.
- Functional flows clean up test users and fixture records by default.
- For repeatable integration tests, fixture state is persisted in PostgreSQL with Doctrine ORM and cleaned after each run.
