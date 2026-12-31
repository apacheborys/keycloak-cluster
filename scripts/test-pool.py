#!/usr/bin/env python3
"""One pool of users, many apps (TDD-009 §4.4, TASK-089): a change made by one app reaches every app.

The Laravel app creates a pool user, the Yii3 app changes it, the Symfony 8 app deletes it; each with its own
Keycloak client (`keycloak:pool`). After each step all four apps' local copies must follow, through their
destinations (the Symfony app's is the realm's tab). Keycloak's admin event names the app that made the change.

Run after `make pool` (the apps, their clients and the destinations).
"""

import secrets
import subprocess
import sys
import time

from eventstand import COMPOSE, ROOT, env, psql

APPS = {
    "symfony": ["symfony", "php", "bin/console"],
    "symfony8": ["symfony8", "php", "bin/console"],
    "laravel": ["laravel", "php", "artisan"],
    "yii3": ["yii3", "./yii"],
}
TIMEOUT = 30


def databases():
    e = env()
    return {
        "symfony": e.get("POSTGRES_DB_SYM", "symfony"),
        "symfony8": e.get("POSTGRES_DB_SYM8", "symfony8"),
        "laravel": e.get("POSTGRES_DB_LARAVEL", "laravel"),
        "yii3": e.get("POSTGRES_DB_YII3", "yii3"),
    }


def query(database, sql):
    e = env()
    command = [*COMPOSE, "exec", "-T", "postgres", "psql", "-U", e["POSTGRES_USER"], "-d", database, "-At", "-c", sql]
    return subprocess.run(command, cwd=ROOT, check=True, capture_output=True, text=True).stdout.strip()


def pool(app, action, name):
    result = subprocess.run(
        [*COMPOSE, "exec", "-T", *APPS[app], "keycloak:pool", action, name],
        cwd=ROOT,
        check=False,
        capture_output=True,
        text=True,
    )
    print(f"  {app}: {result.stdout.strip() or result.stderr.strip()}")
    if result.returncode != 0:
        sys.exit(f"keycloak:pool {action} failed in {app}")
    return result.stdout.split("(", 1)[1].split(")", 1)[0]


def author(user_id):
    return psql(
        "SELECT c.client_id FROM admin_event_entity a JOIN client c ON c.id = a.auth_client_id"
        f" WHERE a.resource_path = 'users/{user_id}' ORDER BY a.admin_event_time DESC LIMIT 1"
    ).stdout.strip()


def follow(step, user_id, condition):
    """Waits until every app's copy satisfies condition(row); returns the seconds each app took."""
    dbs = databases()
    started = time.monotonic()
    took = {}
    while len(took) < len(dbs) and time.monotonic() - started < TIMEOUT:
        for app, database in dbs.items():
            if app in took:
                continue
            sql = f"SELECT first_name, last_name, deleted FROM keycloak_user_copies WHERE keycloak_id = '{user_id}'"
            row = query(database, sql)
            if row and condition(*row.split("|")):
                took[app] = round(time.monotonic() - started, 1)
        time.sleep(0.3)
    missing = sorted(set(dbs) - set(took))
    print(f"  copies after {step}: " + ", ".join(f"{app} {took[app]} s" for app in sorted(took)))
    if missing:
        sys.exit(f"no copy followed the {step} within {TIMEOUT} s in: {', '.join(missing)}")


def main():
    e = env()
    name = f"maria.garcia{secrets.randbelow(1000)}"
    failures = []

    print("create, by the Laravel app")
    user_id = pool("laravel", "create", name)
    follow("create", user_id, lambda first, last, deleted: (first, last, deleted) == ("Maria", "Garcia", "f"))
    failures += [] if author(user_id) == e.get("KEYCLOAK_LARAVEL_CLIENT_ID", "backend-laravel") else ["create author"]

    print("update, by the Yii3 app")
    pool("yii3", "update", name)
    follow("update", user_id, lambda first, last, deleted: last != "Garcia" and deleted == "f")
    failures += [] if author(user_id) == e.get("KEYCLOAK_YII3_CLIENT_ID", "backend-yii3") else ["update author"]

    print("delete, by the Symfony 8 app")
    pool("symfony8", "delete", name)
    follow("delete", user_id, lambda first, last, deleted: deleted == "t")
    failures += [] if author(user_id) == e.get("KEYCLOAK_SYMFONY8_CLIENT_ID", "backend-symfony8") else ["delete author"]

    if failures:
        sys.exit("Keycloak did not name the app that made the change: " + ", ".join(failures))
    print("One pool, four apps: each change reached every app, and Keycloak named the app that made it.")


if __name__ == "__main__":
    main()
