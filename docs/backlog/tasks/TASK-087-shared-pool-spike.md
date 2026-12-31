# TASK-087. Spike: several event destinations per realm, and who made a change

| | |
|---|---|
| Status | Done 2026-12-31 — findings below; the design is ADR 0018 and TDD-009 (Accepted 2026-12-31) |
| Epic | [EPIC-012](../epics/EPIC-012-shared-user-pool-on-the-stand.md), first step of M10 |
| Repos | none (throwaway provider and Keycloak containers; no code kept) |
| Size | S |

## Question

1. Can a realm hold a list of delivery destinations, managed in the admin console, on Keycloak 26.0 and 26.8?
2. Can the stand tell which app made a change in Keycloak?

## Setup

- A throwaway provider implementing `UiPageProvider` and `UiPageProviderFactory<ComponentModel>`, with three
  settings (transport, webhook URL, secret) and a validation, built against 26.0.5 and 26.8.4.
- One throwaway Keycloak at a time (`start-dev`, `declarative-ui`, heap 768 MiB, port 18180 on localhost), created
  three destinations over the Admin REST API, then opened the admin console.
- The stand's `admin_event_entity` for question 2.

An earlier attempt ran both Keycloaks at once next to the stand; the Docker VM ran out of memory and the owner had
to restart Docker. One at a time, with a capped heap, is how such checks run from now on.

## Findings

1. **A list of destinations works on both versions:**
   - several components of the type `org.keycloak.services.ui.extend.UiPageProvider` per realm, created and
     listed with `/admin/realms/{realm}/components`;
   - the factory's validation runs on create (400 with its message);
   - a setting marked secret comes back masked (`**********`);
   - the admin console shows a page "Event destinations" under Configure, with a list, a Create button and a menu per row
     (seen in the browser on both versions). The list's first column is the first setting, so a "name"
     setting must come first.
2. **Keycloak records the client of each admin event** (`admin_event_entity.auth_client_id`). On the stand's realm
   `demo` the 4,307 user changes made by the apps all carry `backend`, the one client the four apps share; 620 more
   carry `admin-cli` (the checks). With a client per app the console can name the app that made a change.

## Answer

- Several destinations per realm fit Keycloak's own component model and admin console; no custom UI is needed
  (ADR 0018).
- The tab of 0.2 (`UiTabProvider`, one component, a second one refused) becomes a page of destinations; existing
  settings must carry over (TDD-009 §4.1).
- One client per app on the stand gives the author of each change (TDD-009 §4.3).
