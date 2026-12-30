<?php

declare(strict_types=1);

namespace App\Keycloak\Fixture;

use RuntimeException;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Stores the fixture users of a flow run in the app's database, and removes them by run id.
 */
final readonly class FixtureUserStore
{
    private const TABLE = 'keycloak_flow_fixture_users';

    public function __construct(private ConnectionInterface $db) {}

    public function ensureSchema(): void
    {
        if ($this->db->getTableSchema(self::TABLE, true) === null) {
            throw new RuntimeException(
                'Fixture table "keycloak_flow_fixture_users" does not exist. '
                . 'Run "./yii stand:schema".'
            );
        }
    }

    /**
     * @param list<string> $roles
     */
    public function createFixtureUser(
        string $id,
        string $runId,
        string $scenario,
        string $username,
        string $email,
        string $plainPassword,
        string $firstName,
        string $lastName,
        bool $emailVerified,
        bool $enabled,
        array $roles,
    ): FlowFixtureUserRecord {
        $this->db->createCommand()->insert(self::TABLE, [
            'id' => $id,
            'run_id' => $runId,
            'scenario' => $scenario,
            'username' => $username,
            'email' => $email,
            'plain_password' => $plainPassword,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email_verified' => $emailVerified,
            'enabled' => $enabled,
            'roles' => json_encode($roles, JSON_THROW_ON_ERROR),
        ])->execute();

        return new FlowFixtureUserRecord(
            id: $id,
            runId: $runId,
            scenario: $scenario,
            username: $username,
            email: $email,
            plainPassword: $plainPassword,
            firstName: $firstName,
            lastName: $lastName,
            emailVerified: $emailVerified,
            enabled: $enabled,
            roles: $roles,
        );
    }

    public function cleanupByRunId(string $runId): int
    {
        return $this->db->createCommand()->delete(self::TABLE, ['run_id' => $runId])->execute();
    }
}
