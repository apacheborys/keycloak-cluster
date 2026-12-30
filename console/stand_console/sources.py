"""Reads the stand's tables (TDD-008 §4.2), as the read-only role `stand_console`.

The role is granted only the columns below (console/grants.sql), so `representation`, `details_json` and
`payload` cannot be read even by mistake.
"""

from __future__ import annotations

import contextlib
import logging
import time

import psycopg
from psycopg.rows import dict_row

log = logging.getLogger(__name__)

# The window read again on each poll: late commits and repeats show, and a restart fills the page again.
WINDOW_MS = 15 * 60 * 1000
ROW_LIMIT = 1000

REALM_ID = "SELECT id FROM realm WHERE name = %s"

ADMIN_EVENTS = """
SELECT id, admin_event_time AS time, operation_type AS operation, resource_type, resource_path
FROM admin_event_entity
WHERE realm_id = %s AND admin_event_time > %s
ORDER BY admin_event_time
LIMIT %s
"""

USER_EVENTS = """
SELECT id, event_time AS time, type, user_id
FROM event_entity
WHERE realm_id = %s AND event_time > %s
ORDER BY event_time
LIMIT %s
"""

OUTBOX_ROWS = """
SELECT id, status, attempts, last_error
FROM evd_outbox
WHERE realm_id = %s AND created_at > %s
ORDER BY created_at
LIMIT %s
"""

DELIVERY = "SELECT name, value FROM stand_console.delivery WHERE realm = %s"

OUTBOX_COUNTS = "SELECT status, count(*) AS n FROM evd_outbox WHERE realm_id = %s GROUP BY status"

RECEIVED = """
SELECT event_id, type, received_count
FROM keycloak_received_events
WHERE realm = %s AND occurred_at > to_timestamp(%s / 1000.0)
ORDER BY occurred_at DESC
LIMIT %s
"""

COPIES = """
SELECT keycloak_id, username, deleted, source, (extract(epoch FROM updated_at) * 1000)::bigint AS updated_at
FROM keycloak_user_copies
WHERE realm = %s AND updated_at > to_timestamp(%s / 1000.0)
ORDER BY updated_at
LIMIT %s
"""


def now_ms() -> int:
    return int(time.time() * 1000)


class Database:
    """One connection, opened on first use and opened again after a failure."""

    def __init__(self, conninfo: str, name: str) -> None:
        self._conninfo = conninfo
        self.name = name
        self._conn: psycopg.Connection | None = None
        self.up = False

    def query(self, sql: str, params: tuple) -> list[dict] | None:
        """The rows, or None when the database cannot be read now (it is down, or a table does not exist yet)."""
        try:
            if self._conn is None or self._conn.closed:
                self._conn = psycopg.connect(self._conninfo, autocommit=True, connect_timeout=3, row_factory=dict_row)
            with self._conn.cursor() as cur:
                cur.execute(sql, params)
                rows = cur.fetchall()
        except psycopg.errors.UndefinedTable:
            # The app has not been migrated yet: not an outage.
            self.up = True
            return None
        except psycopg.Error as e:
            if self.up or self._conn is None:
                log.warning("%s: %s", self.name, str(e).splitlines()[0] if str(e) else type(e).__name__)
            self.up = False
            self.close()
            return None
        self.up = True
        return rows

    def close(self) -> None:
        if self._conn is not None:
            with contextlib.suppress(psycopg.Error):
                self._conn.close()
        self._conn = None


class KeycloakSource:
    def __init__(self, db: Database, realm: str) -> None:
        self.db = db
        self.realm = realm
        self._realm_id: str | None = None

    def realm_id(self) -> str | None:
        if self._realm_id is None:
            rows = self.db.query(REALM_ID, (self.realm,))
            self._realm_id = rows[0]["id"] if rows else None
        return self._realm_id

    def admin_events(self, since_ms: int) -> list[dict]:
        return self._read(ADMIN_EVENTS, since_ms)

    def user_events(self, since_ms: int) -> list[dict]:
        return self._read(USER_EVENTS, since_ms)

    def outbox(self, since_ms: int) -> tuple[list[dict], dict[str, int]] | None:
        realm = self.realm_id()
        if realm is None:
            return None
        rows = self.db.query(OUTBOX_ROWS, (realm, since_ms, ROW_LIMIT))
        counts = self.db.query(OUTBOX_COUNTS, (realm,))
        if rows is None or counts is None:
            return None
        return rows, {row["status"]: row["n"] for row in counts}

    def delivery(self) -> dict | None:
        """The realm's delivery settings: enabled, transport and its target. None if they cannot be read."""
        rows = self.db.query(DELIVERY, (self.realm,))
        if rows is None:
            return None
        settings = {row["name"]: row["value"] for row in rows}
        transport = settings.get("transport")
        targets = {"http": "http.url", "aws-sqs": "aws-sqs.queueUrl", "gcp-pubsub": "gcp-pubsub.topic"}
        target = targets.get(transport or "")
        return {
            "enabled": settings.get("enabled") == "true",
            "transport": transport,
            "target": settings.get(target) if target else None,
        }

    def _read(self, sql: str, since_ms: int) -> list[dict]:
        realm = self.realm_id()
        if realm is None:
            return []
        return self.db.query(sql, (realm, since_ms, ROW_LIMIT)) or []


class AppSource:
    def __init__(self, name: str, db: Database, realm: str) -> None:
        self.name = name
        self.db = db
        self.realm = realm

    def received(self, since_ms: int) -> list[dict]:
        """The newest receipts first, so that a burst over the limit keeps the newest."""
        return self.db.query(RECEIVED, (self.realm, since_ms, ROW_LIMIT)) or []

    def copies(self, since_ms: int, limit: int = ROW_LIMIT) -> list[dict]:
        return self.db.query(COPIES, (self.realm, since_ms, limit)) or []
