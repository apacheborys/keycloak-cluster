<?php

declare(strict_types=1);

namespace App\User;

use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\Yii3KeycloakBridge\Export\ExportableUserSourceInterface;
use Override;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;

/**
 * The users `keycloak:users:export` reads, on yiisoft/db: the bridge README's example. Only App\User\User rows are
 * exported; the flow commands' in-memory users have no store.
 */
final readonly class UserSource implements ExportableUserSourceInterface
{
    public function __construct(private ConnectionInterface $db) {}

    #[Override]
    public function pending(string $className): iterable
    {
        if ($className !== User::class) {
            return;
        }

        $rows = new Query($this->db)->from('users')->where(['keycloak_id' => null])->orderBy('id')->each();
        foreach ($rows as $row) {
            /** @var array<string, mixed> $row */
            yield User::fromRow($row);
        }
    }

    #[Override]
    public function passwordHash(KeycloakUserInterface $user): ?string
    {
        return $user instanceof User ? $user->passwordHash : null;
    }

    #[Override]
    public function markExported(KeycloakUserInterface $user, string $keycloakId): void
    {
        $this->db->createCommand()
            ->update('users', ['keycloak_id' => $keycloakId], ['id' => $user->getId()])
            ->execute();
    }
}
