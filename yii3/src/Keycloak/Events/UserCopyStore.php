<?php

declare(strict_types=1);

namespace App\Keycloak\Events;

use Apacheborys\KeycloakPhpClient\Entity\KeycloakUser;
use Apacheborys\KeycloakPhpClient\Event\KeycloakEvent;
use Yiisoft\Db\Connection\ConnectionInterface as Connection;

/**
 * The demo's local copy of Keycloak users, kept up to date from Keycloak events (TASK-063), and a log of every
 * event received with how often it arrived. Plain SQL: the copy is a projection, not a domain entity.
 */
final readonly class UserCopyStore
{
    public function __construct(private Connection $connection) {}

    /** Counts the event; the core drops repeats, so every count stays 1 unless its dedupe store was cleared. */
    public function recordEvent(KeycloakEvent $event): void
    {
        $this->connection->createCommand(
            'INSERT INTO keycloak_received_events (realm, event_id, type, user_id, occurred_at, received_count)
             VALUES (:realm, :id, :type, :user, :occurred, 1)
             ON CONFLICT (realm, event_id) DO UPDATE SET received_count = keycloak_received_events.received_count + 1',
            [
                'realm' => $event->getRealm(),
                'id' => $event->getId(),
                'type' => $event->getType(),
                'user' => $event->getUserId(),
                'occurred' => $event->getOccurredAt()->format('Y-m-d H:i:s.uP'),
            ],
        )->execute();
    }

    public function save(string $realm, KeycloakUser $user, string $source): void
    {
        $this->connection->createCommand(
            'INSERT INTO keycloak_user_copies
                (keycloak_id, realm, username, email, first_name, last_name, email_verified, enabled, deleted,
                 source, updated_at)
             VALUES (:id, :realm, :username, :email, :first, :last, :verified, :enabled, FALSE, :source, NOW())
             ON CONFLICT (keycloak_id) DO UPDATE SET realm = EXCLUDED.realm, username = EXCLUDED.username,
                email = EXCLUDED.email, first_name = EXCLUDED.first_name, last_name = EXCLUDED.last_name,
                email_verified = EXCLUDED.email_verified, enabled = EXCLUDED.enabled, deleted = FALSE,
                source = EXCLUDED.source, updated_at = NOW()',
            [
                'id' => $user->getKeycloakId(),
                'realm' => $realm,
                'username' => $user->getUsername(),
                'email' => $user->getEmail(),
                'first' => $user->getFirstName(),
                'last' => $user->getLastName(),
                'verified' => $user->isEmailVerified() ? 'true' : 'false',
                'enabled' => $user->isEnabled() ? 'true' : 'false',
                'source' => $source,
            ],
        )->execute();
    }

    public function markDeleted(string $realm, string $userId, string $source): void
    {
        $this->connection->createCommand(
            "INSERT INTO keycloak_user_copies (keycloak_id, realm, username, email, first_name, last_name,
                email_verified, enabled, deleted, source, updated_at)
             VALUES (:id, :realm, '', '', '', '', FALSE, FALSE, TRUE, :source, NOW())
             ON CONFLICT (keycloak_id) DO UPDATE SET deleted = TRUE, source = EXCLUDED.source, updated_at = NOW()",
            ['id' => $userId, 'realm' => $realm, 'source' => $source],
        )->execute();
    }

    /**
     * @return array{username: string, email: string, first_name: string, deleted: bool, source: string}|null
     */
    public function find(string $userId): ?array
    {
        $row = $this->connection->createCommand(
            'SELECT username, email, first_name, deleted, source FROM keycloak_user_copies WHERE keycloak_id = :id',
            ['id' => $userId],
        )->queryOne();
        if ($row === null) {
            return null;
        }

        return [
            'username' => (string) $row['username'],
            'email' => (string) $row['email'],
            'first_name' => (string) $row['first_name'],
            'deleted' => (bool) $row['deleted'],
            'source' => (string) $row['source'],
        ];
    }

    /**
     * @return list<array{type: string, received_count: int}> the events received for a user, oldest first
     */
    public function eventsFor(string $realm, string $userId): array
    {
        $rows = $this->connection->createCommand(
            'SELECT type, received_count FROM keycloak_received_events WHERE realm = :realm AND user_id = :user
             ORDER BY occurred_at, event_id',
            ['realm' => $realm, 'user' => $userId],
        )->queryAll();

        return array_map(
            static fn(array $row): array => [
                'type' => (string) $row['type'],
                'received_count' => (int) $row['received_count'],
            ],
            $rows,
        );
    }

    /**
     * @return iterable<string>
     */
    public function activeIds(string $realm): iterable
    {
        foreach ($this->connection->createCommand(
            'SELECT keycloak_id FROM keycloak_user_copies WHERE realm = :realm AND deleted = FALSE',
            ['realm' => $realm],
        )->query() as $row) {
            yield (string) $row['keycloak_id'];
        }
    }

    /**
     * How many times the event arrived (0: never), for keycloak:events:webhook-check.
     */
    public function receivedCount(string $realm, string $eventId): int
    {
        $row = $this->connection->createCommand(
            'SELECT received_count FROM keycloak_received_events WHERE realm = :realm AND event_id = :id',
            ['realm' => $realm, 'id' => $eventId],
        )->queryOne();

        return $row === null ? 0 : (int) $row['received_count'];
    }

    /**
     * Removes what a check recorded for a user that exists only in the check.
     */
    public function forget(string $realm, string $userId): void
    {
        $this->connection->createCommand(
            'DELETE FROM keycloak_received_events WHERE realm = :realm AND user_id = :user',
            ['realm' => $realm, 'user' => $userId],
        )->execute();
        $this->connection->createCommand(
            'DELETE FROM keycloak_user_copies WHERE realm = :realm AND keycloak_id = CAST(:user AS UUID)',
            ['realm' => $realm, 'user' => $userId],
        )->execute();
    }

    /**
     * @return array{copies: int, deleted: int, events: list<array{type: string, events: int, deliveries: int,
     *     last: string}>}
     */
    public function summary(string $realm): array
    {
        $copies = $this->connection->createCommand(
            'SELECT COUNT(*) FILTER (WHERE NOT deleted) AS active, COUNT(*) FILTER (WHERE deleted) AS deleted
             FROM keycloak_user_copies WHERE realm = :realm',
            ['realm' => $realm],
        )->queryOne();
        $events = $this->connection->createCommand(
            "SELECT type, COUNT(*) AS events, SUM(received_count) AS deliveries,
                    TO_CHAR(MAX(occurred_at) AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS last
             FROM keycloak_received_events WHERE realm = :realm GROUP BY type ORDER BY type",
            ['realm' => $realm],
        )->queryAll();

        return [
            'copies' => (int) ($copies['active'] ?? 0),
            'deleted' => (int) ($copies['deleted'] ?? 0),
            'events' => array_map(static fn (array $row): array => [
                'type' => (string) $row['type'],
                'events' => (int) $row['events'],
                'deliveries' => (int) $row['deliveries'],
                'last' => (string) $row['last'],
            ], $events),
        ];
    }
}
