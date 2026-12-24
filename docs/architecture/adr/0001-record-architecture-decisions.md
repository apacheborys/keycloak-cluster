# 0001. Record architecture decisions, flashlight rule

## Status

Accepted

## Context

The bridge is four repositories maintained in bursts with long pauses. Reasons behind past
choices were not written down (for example why the identifier attribute is created as
required), so each return to the project starts with rediscovery — the Groundhog Day
anti-pattern (FoSA ch. 19). At the same time the roadmap is long; documenting all of it
up front would produce stale documents for work that may change shape.

## Decision

We will record architecturally significant decisions (structure, non-functional
characteristics, dependencies, interfaces incl. library contracts and versioning, construction
techniques — Nygard via FoSA ch. 19) as ADRs in `keycloak-cluster/docs/architecture/adr/`,
one file per decision, in the FoSA format extended with Compliance and Notes.

We will follow the **flashlight rule**: only what the current work touches is described —
ADRs, TDDs, glossary terms, epics and tasks. Existing implicit decisions are recorded
retroactively when we change or depend on them.

We will keep a TDD per code-changing epic and track delivery as epics and tasks in
`docs/backlog/`.

## Consequences

- Decisions and their trade-offs survive the pauses; library repos link here.
- Small, steady documentation cost per epic instead of a large upfront one.
- Gaps are expected outside the lit area; that is intended, not debt.
- Library contributors must look in another repository for decisions; each library README
  links to this index.

## Compliance

Manual, at the end of every epic during the 5-role review: every ADR referenced by the epic
is Accepted or explicitly Superseded, every task links its ADR/TDD, the index in
`docs/architecture/README.md` lists every file in `adr/` and `tdd/`.

## Notes

- Author: Claude (with Borys)
- Created: 2026-12-24
- Approved by / date: Borys, 2026-12-24 (requested ADR/TDD/epic/task structure and the flashlight rule)
- Related: `docs/architecture/README.md`, `CLAUDE.md`
