<?php

declare(strict_types=1);

namespace App\Keycloak\Fixture;

use App\Models\KeycloakFlowFixtureUser;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Stores the fixture users of a flow run in the app's database, and removes them by run id.
 */
final class FixtureUserStore
{
    public function ensureSchema(): void
    {
        if (!Schema::hasTable('keycloak_flow_fixture_users')) {
            throw new RuntimeException(
                'Fixture table "keycloak_flow_fixture_users" does not exist. '
                . 'Run "php artisan migrate --force".'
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
        $model = KeycloakFlowFixtureUser::query()->create([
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
            'roles' => $roles,
        ]);

        return new FlowFixtureUserRecord(
            id: (string) $model->id,
            runId: (string) $model->run_id,
            scenario: (string) $model->scenario,
            username: (string) $model->username,
            email: (string) $model->email,
            plainPassword: (string) $model->plain_password,
            firstName: (string) $model->first_name,
            lastName: (string) $model->last_name,
            emailVerified: (bool) $model->email_verified,
            enabled: (bool) $model->enabled,
            roles: array_values((array) $model->roles),
        );
    }

    public function cleanupByRunId(string $runId): int
    {
        return KeycloakFlowFixtureUser::query()->where('run_id', $runId)->delete();
    }
}
