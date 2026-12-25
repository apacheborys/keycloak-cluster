# Use Case 1: Migrating Existing Symfony Users to Keycloak

## When this is useful

Use this pattern when you already have a production Symfony application with local users and you want to move authentication to Keycloak without forcing users to immediately reset passwords.

Users keep their passwords: you move the hash the application already stores, and Keycloak checks the first login
against it, then re-hashes the password into its own algorithm (ADR 0011).

The provider ids are `php-argon2`, `php-bcrypt`, `symfony-message-digest`, `symfony-pbkdf2` and `md5`. The ids of the
old 0.0.1 jar (`argon`, `argon2i`, `argon2id`, `bcrypt`) are aliases of the first two. After the first login, the user's
credential uses Keycloak's own algorithm and no longer needs the provider.

What you need:

1. **The provider.** Install [keycloak-legacy-hash](https://github.com/apacheborys/keycloak-legacy-password-hash-provider-extension)
   on every Keycloak node (a jar in `/opt/keycloak/providers`, then restart). To check it, open the admin console:
   **Server info → Provider info → password-hashing**. Each id must show `self-test: OK`.
2. **The libraries.** Client 0.5+ and bundle 0.5+. The bundle's `PasswordHashExporter` turns a Symfony user's stored
   hash into a `PasswordDto`. It follows your `security.password_hashers`, so you do not pick an algorithm.
3. **Hashes within the provider's limits.** A crafted hash must not make a login expensive, so a hash over a limit
   does not verify: argon2 memory 256 MiB, bcrypt cost 15, PBKDF2 and digest iterations 1,000,000 by default.
   Check the costs your application used. If they are higher, raise the limit with a single-dash option such as
   `--spi-password-hashing-php-bcrypt-max-cost=16`. The extension README lists all limits.
4. **A fallback.** A user whose hash cannot be exported (plaintext, a custom hasher, no hash) is created without a
   password and sets one in Keycloak.

## Sequence diagram

```mermaid
sequenceDiagram
    participant DB as Symfony DB (legacy users)
    participant Job as Migration Job (Symfony Command)
    participant TX as DB Transaction (per user)
    participant Mapper as Local User Mapper
    participant KS as KeycloakServiceInterface
    participant KC as Keycloak

    DB->>Job: Read users in batches
    loop for each legacy user
        Job->>TX: begin transaction
        Job->>Mapper: Convert DB row to KeycloakUserInterface
        Mapper-->>Job: LocalUser
        Job->>Job: PasswordHashExporter::export(user)
        Job->>KS: createUser(localUser, passwordDto)
        KS->>KC: Admin API calls (create user + assign roles)
        KC-->>KS: Created user payload
        KS-->>Job: Keycloak user id
        Job->>TX: Mark user as migrated + commit
    end
```

## Recommended implementation steps

1. Create a migration command that reads users in deterministic batches (`id > :lastId`, fixed batch size).
2. Process each user in an isolated transaction (transaction per user) to avoid rolling back the whole batch.
3. Map each local user to a class implementing `KeycloakUserInterface`.
4. Build the `PasswordDto` with `PasswordHashExporter::export($user)`. The user class implements
   `PasswordAuthenticatedUserInterface`; for a salt, it implements `LegacyPasswordAuthenticatedUserInterface`.
5. Call `KeycloakServiceInterface::createUser()`.
6. Persist migration status (`migrated_at`, `keycloak_user_id`, `migration_error`) in your local DB.
7. Make command idempotent: skip rows already marked as migrated.
8. Run in dry-run mode first, then run in production windows.

## Example: migration command service

```php
<?php

declare(strict_types=1);

namespace App\Migration;

use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;
use Apacheborys\SymfonyKeycloakBridgeBundle\Password\PasswordHashExporter;
use Apacheborys\SymfonyKeycloakBridgeBundle\Password\UnsupportedPasswordHasher;
use App\Entity\LegacyUser;
use App\Keycloak\LocalUser;
use App\Repository\LegacyUserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class LegacyUsersToKeycloakMigrator
{
    public function __construct(
        private LegacyUserRepository $legacyUserRepository,
        private KeycloakServiceInterface $keycloakService,
        private PasswordHashExporter $passwordHashExporter,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
    ) {
    }

    public function migrateBatch(int $limit = 100): int
    {
        $processed = 0;

        foreach ($this->legacyUserRepository->findNotMigrated($limit) as $legacyUser) {
            try {
                $migrated = $this->entityManager->wrapInTransaction(function () use ($legacyUser): bool {
                    $localUser = new LocalUser(
                        username: $legacyUser->getUsername(),
                        email: $legacyUser->getEmail(),
                        firstName: $legacyUser->getFirstName(),
                        lastName: $legacyUser->getLastName(),
                        enabled: $legacyUser->isEnabled(),
                        emailVerified: $legacyUser->isEmailVerified(),
                        roles: $legacyUser->getRoles(),
                    );

                    $passwordDto = $this->buildPasswordDto($legacyUser);
                    $created = $this->keycloakService->createUser($localUser, $passwordDto);

                    $legacyUser->markMigrated($created->getKeycloakId());
                    $this->legacyUserRepository->save($legacyUser, true);

                    return true;
                });

                if ($migrated) {
                    $processed++;
                }
            } catch (Throwable $exception) {
                $legacyUser->markMigrationFailed($exception->getMessage());
                $this->legacyUserRepository->save($legacyUser, true);

                $this->logger->warning('Legacy user migration failed.', [
                    'legacy_user_id' => $legacyUser->getId(),
                    'username' => $legacyUser->getUsername(),
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return $processed;
    }

    private function buildPasswordDto(LegacyUser $legacyUser): PasswordDto
    {
        try {
            // Reads the hasher Symfony resolved for this user: native/auto/bcrypt/argon2, pbkdf2, sha512 and
            // other digests, migrate_from sources.
            return $this->passwordHashExporter->export($legacyUser);
        } catch (UnsupportedPasswordHasher $exception) {
            // Plaintext, a custom hasher, no hash: create without a password, the user sets one in Keycloak.
            $this->logger->notice('Password not exported.', ['reason' => $exception->getMessage()]);

            return new PasswordDto(plainPassword: bin2hex(random_bytes(32)));
        }
    }
}
```

## Practical notes

- In current bundle/client versions, `LocalUser::getId()` is your stable local identifier, while `getKeycloakId()` is the external Keycloak UUID returned after provisioning.
- The random password of a user without an exportable hash is never shown to anyone. Send such users a
  password-reset email, or add the `UPDATE_PASSWORD` required action; bulk migration with this built in is step 3b.
- Unsalted `md5` is weak: plan a forced password rotation for such users.
- If you build the `PasswordDto` yourself, use the client's named constructors (`fromPhpHash`, `symfonyMessageDigest`,
  `symfonyPbkdf2`, `md5`). They pick the id and reject a malformed hash at once.
- For large datasets, keep transaction scope per user (or per very small chunk) and avoid one transaction for the whole batch.
- Keep migration logs and error reasons per user.
- Start from a subset of users first (internal accounts, QA cohort).
- Store a migration checkpoint (for example, last processed id) so restarts are predictable.
- Add retry policy with backoff for temporary Keycloak/network errors.
- In this demo environment:
  - `composer keycloak:password-export-flow` moves users with the hashes of the stand's `security.yaml` hashers;
  - `make legacy-hash` checks every provider id;
  - one user per id:

```bash
docker compose exec symfony php bin/console keycloak:create-user-with-hashed-password \
  username email@example.com StrongPass123 symfony-message-digest
```

## Upgrading from extension 0.0.1 and client 0.4

- **The provider.** Replace `extension-password-hashprovider-0.0.1.jar` with `keycloak-legacy-hash-0.1.0.jar` on
  every node. Users already imported with `bcrypt`, `argon` or `md5` keep logging in: these ids are aliases of
  `php-bcrypt` and `php-argon2`, and `md5` is unchanged. The TYPO3 bcrypt pre-hash of 0.0.1 is gone.
- **The client (0.5).** `HashAlgorithm::BCRYPT` and `ARGON` still work but are deprecated: use
  `PasswordDto::fromPhpHash($hash)`. A salt is now sent base64-encoded, as Keycloak expects; users imported with a
  salt by 0.4 could not log in, so import them again.
- **The bundle (0.5).** It requires client 0.5, and adds `PasswordHashExporter`.

## Best-practice additions for this project

- Prefer `KeycloakServiceInterface` as the only integration boundary from Symfony app code.
- Keep migration idempotent by storing external Keycloak id and migration status in local DB.
- Separate functional verification from production migration: run flow commands in staging before running migration on real users.
- Keep cleanup and rollback strategy explicit for partial failures.

## Potential future improvements (libraries / extension)

- Bulk migration command with checkpoints, a dry-run report and `UPDATE_PASSWORD` for users without an exportable
  hash (roadmap step 3b).
- Count of users still on a legacy hash per realm, to know when the provider can be removed (step 3b backlog).
- Retry with backoff for 429/5xx/network errors during bulk runs.
