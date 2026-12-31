"""The stand's events as the console shows them: one record per Keycloak change, joined by event id (TDD-008 §4.2).

Pure code: the poller feeds it rows, and it answers with what changed, for the page.
"""

from __future__ import annotations

import re
from collections import OrderedDict
from dataclasses import dataclass, field

MAX_EVENTS = 500

# Admin events about users: the resource types keycloak-event-delivery turns into user events.
USER_RESOURCE_TYPES = frozenset({"USER", "REALM_ROLE_MAPPING", "CLIENT_ROLE_MAPPING", "GROUP_MEMBERSHIP"})
_USER_PATH = re.compile(r"^users/([0-9a-fA-F-]{36})(?:/|$)")

# User events that are logins, not changes: shown, but no app copy is expected to follow them.
LOGIN_TYPES = frozenset({"LOGIN", "LOGIN_ERROR", "LOGOUT", "CODE_TO_TOKEN", "CLIENT_LOGIN", "REFRESH_TOKEN"})


def user_of_path(resource_path: str | None) -> str | None:
    """The user id in an admin event's resource path ("users/<id>/role-mappings/realm"), if any."""
    match = _USER_PATH.match(resource_path or "")
    return match.group(1) if match else None


@dataclass
class AppState:
    """What one app did with one event."""

    received: int = 0  # received_count: above 1, repeats were dropped
    seen_ms: int | None = None  # when the console first saw the receipt
    copy_source: str | None = None
    copy_seen_ms: int | None = None

    def to_json(self, event_ms: int, own: bool = False) -> dict:
        return {
            "received": self.received,
            # The app that made the change gets its own event too: the page marks it.
            "own": own,
            "receivedAfterMs": None if self.seen_ms is None else max(0, self.seen_ms - event_ms),
            # The copy's time is whole seconds, so a write in the same second as the event shows as 0.
            "copySource": self.copy_source,
            "copyAfterMs": None if self.copy_seen_ms is None else max(0, self.copy_seen_ms - event_ms),
        }


@dataclass
class Event:
    id: str
    origin: str  # "admin" or "user"
    keycloak_type: str  # "UPDATE USER", "UPDATE_PASSWORD", ...
    user_id: str | None
    at_ms: int
    app_type: str | None = None  # the type the apps stored: "user.updated", ...
    # Per destination name: status, attempts, lastError, while its row is in the outbox. None once all have left.
    outbox: dict[str, dict] | None = None
    author: str | None = None  # the client an admin change was made with
    author_app: str | None = None  # the app whose client that is
    apps: dict[str, AppState] = field(default_factory=dict)

    @property
    def is_login(self) -> bool:
        return self.origin == "user" and self.keycloak_type in LOGIN_TYPES

    def to_json(self) -> dict:
        return {
            "id": self.id,
            "origin": self.origin,
            "keycloakType": self.keycloak_type,
            "appType": self.app_type,
            "userId": self.user_id,
            "atMs": self.at_ms,
            "login": self.is_login,
            "outbox": self.outbox,
            "author": self.author,
            "authorApp": self.author_app,
            "apps": {
                name: state.to_json(self.at_ms, own=name == self.author_app)
                for name, state in sorted(self.apps.items())
            },
        }


@dataclass
class Copy:
    username: str
    deleted: bool
    source: str
    updated_at_ms: int

    def to_json(self, user_id: str) -> dict:
        return {
            "userId": user_id,
            "username": self.username,
            "deleted": self.deleted,
            "source": self.source,
            "updatedAtMs": self.updated_at_ms,
        }


class Book:
    """The last MAX_EVENTS events and each app's copies. Each apply_* returns the messages for the page."""

    def __init__(self, max_events: int = MAX_EVENTS, clients: dict[str, str] | None = None) -> None:
        self._events: OrderedDict[str, Event] = OrderedDict()
        self._max = max_events
        self._clients = clients or {}  # client id -> app
        self.copies: dict[str, dict[str, Copy]] = {}
        self.outbox_counts: dict[str, int] = {}

    # Keycloak ------------------------------------------------------------------------------------------------

    def apply_admin_events(self, rows: list[dict]) -> list[dict]:
        """Rows: id, time (ms), operation, resource_type, resource_path, author (a client id, or None)."""
        out = []
        for row in rows:
            if row["id"] in self._events or row["resource_type"] not in USER_RESOURCE_TYPES:
                continue
            user = user_of_path(row["resource_path"])
            if user is None:
                continue
            kind = f"{row['operation']} {row['resource_type']}"
            author = row.get("author")
            event = Event(
                row["id"], "admin", kind, user, row["time"], author=author, author_app=self._clients.get(author)
            )
            out.append(self._add(event))
        return out

    def apply_user_events(self, rows: list[dict]) -> list[dict]:
        """Rows: id, time (ms), type, user_id."""
        out = []
        for row in rows:
            if row["id"] in self._events:
                continue
            out.append(self._add(Event(row["id"], "user", row["type"], row["user_id"], row["time"])))
        return out

    def apply_outbox(
        self, rows: list[dict], counts: dict[str, dict[str, int]], names: dict[str, str] | None = None
    ) -> list[dict]:
        """Rows: the outbox rows still there (event_id, destination_id, status, attempts, last_error); counts: each
        destination's rows by status; names: destination id -> name. A row that left was delivered."""
        out = []
        names = names or {}
        present: dict[str, dict[str, dict]] = {}
        for row in rows:
            name = names.get(row["destination_id"] or "", row["destination_id"] or "no destination")
            present.setdefault(row["event_id"], {})[name] = {
                "status": row["status"],
                "attempts": row["attempts"],
                "lastError": row["last_error"],
            }
        for event in self._events.values():
            state = present.get(event.id)
            if state != event.outbox:
                event.outbox = state
                out.append(self._message(event))
        totals: dict[str, int] = {}
        for by_status in counts.values():
            for status, n in by_status.items():
                totals[status] = totals.get(status, 0) + n
        if totals != self.outbox_counts:
            self.outbox_counts = totals
            out.append({"kind": "outbox", "counts": self.outbox_counts})
        return out

    # Apps ----------------------------------------------------------------------------------------------------

    def apply_received(self, app: str, rows: list[dict], now_ms: int | None) -> list[dict]:
        """Rows: event_id, type, received_count. now_ms is None on the first read, when the receipt time is unknown."""
        out = []
        for row in rows:
            event = self._events.get(row["event_id"])
            if event is None:
                continue
            state = event.apps.setdefault(app, AppState())
            changed = False
            if event.app_type is None:
                event.app_type = row["type"]
                changed = True
            if row["received_count"] != state.received:
                if state.seen_ms is None:
                    state.seen_ms = now_ms
                state.received = row["received_count"]
                changed = True
            if changed:
                out.append(self._message(event))
        return out

    def apply_copies(self, app: str, rows: list[dict]) -> list[dict]:
        """Rows: keycloak_id, username, deleted, source, updated_at (ms; the table keeps whole seconds).

        A copy written since the last poll is put on the user's newest event this app received whose type is
        the copy's source. A reconcile write has no event: it shows as a copy change only.
        """
        out = []
        counted = False
        copies = self.copies.setdefault(app, {})
        for row in rows:
            user = str(row["keycloak_id"])
            new = Copy(row["username"], bool(row["deleted"]), row["source"], row["updated_at"])
            if copies.get(user) == new:
                continue
            first_copy = self.username(user) is None
            copies[user] = new
            if first_copy:
                # The user's earlier events went out without a username: send them again with it.
                out += [self._message(e) for e in self._events.values() if e.user_id == user]
            out.append({"kind": "copy", "app": app, "copy": new.to_json(user)})
            counted = True
            event = self._event_for_copy(app, user, new.source)
            if event is not None:
                state = event.apps[app]
                state.copy_source = new.source
                state.copy_seen_ms = new.updated_at_ms
                out.append(self._message(event))
        if counted:
            out.append({"kind": "copies", "counts": self.copy_counts()})
        return out

    def copy_counts(self) -> dict[str, int]:
        """Each app's copies of users that are not deleted."""
        return {app: sum(not c.deleted for c in copies.values()) for app, copies in self.copies.items()}

    # Reading -------------------------------------------------------------------------------------------------

    def snapshot(self) -> dict:
        return {
            "kind": "snapshot",
            "events": [self._json(event) for event in self._events.values()],
            "outbox": self.outbox_counts,
            "copies": self.copy_counts(),
        }

    def search(self, query: str, limit: int = 20) -> dict:
        """Users whose id starts with the query or whose username contains it: their copies and their events."""
        q = query.strip().lower()
        if len(q) < 2:
            return {"users": [], "events": []}
        users: dict[str, dict] = {}
        for app, copies in sorted(self.copies.items()):
            for user, copy in copies.items():
                if user.lower().startswith(q) or q in copy.username.lower():
                    entry = users.setdefault(user, {"userId": user, "username": copy.username, "apps": {}})
                    entry["apps"][app] = copy.to_json(user)
        # The most recently written first: the user someone just changed is usually the one they look for.
        found = sorted(users.values(), key=lambda u: -max(c["updatedAtMs"] for c in u["apps"].values()))[:limit]
        ids = {u["userId"] for u in found} | ({query.strip()} if len(q) == 36 else set())
        events = [self._json(e) for e in self._events.values() if e.user_id in ids]
        return {"users": found, "events": events}

    def _event_for_copy(self, app: str, user: str, source: str) -> Event | None:
        for event in reversed(self._events.values()):
            state = event.apps.get(app)
            if event.user_id == user and event.app_type == source and state is not None and state.received > 0:
                return None if state.copy_source is not None else event
        return None

    def username(self, user_id: str | None) -> str | None:
        for copies in self.copies.values():
            copy = copies.get(user_id or "")
            if copy is not None:
                return copy.username
        return None

    def _json(self, event: Event) -> dict:
        return event.to_json() | {"username": self.username(event.user_id)}

    def _message(self, event: Event) -> dict:
        return {"kind": "event", "event": self._json(event)}

    def _add(self, event: Event) -> dict:
        # Keep Keycloak's order, newest last. Events mostly come in order; a late commit is put in its place.
        newest = next(reversed(self._events.values()), None)
        self._events[event.id] = event
        if newest is not None and event.at_ms < newest.at_ms:
            self._events = OrderedDict(sorted(self._events.items(), key=lambda item: item[1].at_ms))
        while len(self._events) > self._max:
            self._events.popitem(last=False)
        return self._message(event)
