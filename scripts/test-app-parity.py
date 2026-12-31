#!/usr/bin/env python3
"""The stand commands give the same results in the Symfony, Laravel and Yii3 apps (TASK-074, TASK-079).

Run by `make suite-laravel` and `make suite-yii3`. `--apps symfony,laravel,yii3` picks the apps; Symfony comes
first, and the others are compared with it. Each command runs in every app and must succeed in each. Where the
operations are the same, the output must be the same too, once run ids, generated names, keys and times are masked.
What may differ: each app's callsign, the framework's own names in step labels and printed configuration
(jwt-policy:demo), and password-export's scenarios (each app exports the hashes its framework stores: Symfony's
hashers, Laravel's drivers, Yii's PasswordHasher).
"""

import argparse
import difflib
import re
import subprocess
import sys

from eventstand import ROOT

APPS = {
    "symfony": ["symfony", "php", "bin/console"],
    "laravel": ["laravel", "php", "artisan"],
    "yii3": ["yii3", "./yii"],
}

# Lines each app words in its framework's terms; masked before the comparison.
FRAMEWORK_WORDS = [
    (
        r"protected Symfony Security endpoint|protected Laravel guard endpoint|protected Yii3 middleware endpoint",
        "protected endpoint",
    ),
    (r"KeycloakJwtAuthenticator|JwtRequestAuthenticator", "authenticator"),
    (r"client / Symfony|client / Laravel|client / Yii3", "client / app"),
    (r"running firewall|running guard|running middleware", "running app"),
    (r"\b(symfony|laravel|yii3)\.<uuid>", "<callsign>.<uuid>"),  # each app has its own callsign
    (r"\[ERROR\] ", "ERROR "),  # SymfonyStyle's error block; Laravel and Yii3 print the plain word
]

# Command, and whether its output must be the same (False: both must pass; the difference is described above).
# A command with options is a list; a third item is the exit code every app must give, when it is not 0.
COMMANDS = [
    ("keycloak:identifier-attribute:check", True),
    ("keycloak:functional-suite", True),
    ("keycloak:role-management:flow", True),
    ("keycloak:jwt-authorization:flow", True),
    ("keycloak:authenticator-failure:flow", True),
    ("keycloak:custom-mapper:flow", True),
    ("keycloak:local-id-fallback:flow", True),
    ("keycloak:password-export:flow", False),
    ("keycloak:jwt-policy:demo", False),
    ("keycloak:events:webhook-check", True),
    # The bridges' job status (TDD-007): a realm that never had a run reports it, and exits 1, in the same words.
    # The success path is scripts/test-catch-up-schedule.py's, per app.
    (["keycloak:events:status", "--realm=parity-never-run"], True, 1),
    (["keycloak:events:status", "--job=refresh"], True, 2),
]


def normalise(text):
    text = re.sub(r"\x1b\[[0-9;]*m", "", text)
    text = re.sub(r"^\[\d{4}-\d\d-\d\d [^\]]*\] .*$", "", text, flags=re.MULTILINE)  # log lines
    text = re.sub(r"[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}", "<uuid>", text)
    text = re.sub(r"\b[a-z]+\.[a-z]+\d{4}\b", "<person>", text)  # App\Stand\Person: anna.kowalska4821
    text = re.sub(r"\b[0-9a-f]{8,32}\b", "<hex>", text)
    text = re.sub(r"\d{14}", "<stamp>", text)
    text = re.sub(r"expires_in=\d+", "expires_in=N", text)
    text = re.sub(r"after \d+\.\d s", "after N s", text)
    for pattern, replacement in FRAMEWORK_WORDS:
        text = re.sub(pattern, replacement, text)
    # SymfonyStyle wraps blocks at the terminal width; compare words, line by line of the joined text.
    lines = [line.strip(" -=") for line in text.splitlines()]
    return [" ".join(line.split()) for line in lines if line]


def run(app, command):
    result = subprocess.run(
        ["docker", "compose", "exec", "-T", *APPS[app], *command],
        cwd=ROOT,
        check=False,
        capture_output=True,
        text=True,
    )
    return result.returncode, result.stdout + result.stderr


def main():
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--apps", default="symfony,laravel", help="comma-separated, from: " + ", ".join(APPS))
    apps = parser.parse_args().apps.split(",")
    if apps[0] != "symfony" or len(apps) < 2 or any(app not in APPS for app in apps):
        parser.error("--apps starts with symfony and names at least one more of: " + ", ".join(APPS))
    failed = []
    for entry in COMMANDS:
        argv = [entry[0]] if isinstance(entry[0], str) else entry[0]
        command, same_output, expected = " ".join(argv), entry[1], entry[2] if len(entry) > 2 else 0
        results = {app: run(app, argv) for app in apps}
        codes = {app: code for app, (code, _) in results.items()}
        if any(code != expected for code in codes.values()):
            failed.append(command)
            print(f"FAIL {command}: exit codes {codes}, expected {expected}")
            for app, (code, output) in results.items():
                if code != expected:
                    print(f"--- {app}\n{output[-2000:]}")
            continue
        if same_output:
            diff = [
                line
                for app in apps[1:]
                for line in difflib.unified_diff(
                    normalise(results["symfony"][1]),
                    normalise(results[app][1]),
                    "symfony",
                    app,
                    n=0,
                    lineterm="",
                )
            ]
            if diff:
                failed.append(command)
                print(f"FAIL {command}: the outputs differ\n" + "\n".join(diff))
                continue
        print(f"OK   {command}" + ("" if same_output else " (all pass; output differs by design)"))
    if failed:
        print(f"\n{len(failed)} of {len(COMMANDS)} commands differ: {', '.join(failed)}")
        return 1
    print(f"\nAll {len(COMMANDS)} commands give the same results in {', '.join(apps)}.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
