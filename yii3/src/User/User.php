<?php

declare(strict_types=1);

namespace App\User;

use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use DateTimeImmutable;
use DateTimeInterface;
use Override;

/**
 * A row of the app's `users` table, as the Laravel app's User model: username and e-mail are the e-mail, the names
 * come from `name`. The bridge reads `id` for the identifier attribute (TASK-079).
 */
final readonly class User implements KeycloakUserInterface
{
    public function __construct(
        public int $id,
        public string $name,
        public string $email,
        public string $passwordHash,
        public ?string $keycloakId,
        public DateTimeImmutable $createdAt,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (string) $row['name'],
            (string) $row['email'],
            (string) $row['password'],
            is_string($row['keycloak_id'] ?? null) ? $row['keycloak_id'] : null,
            new DateTimeImmutable((string) $row['created_at']),
        );
    }

    #[Override]
    public function getId(): int
    {
        return $this->id;
    }

    #[Override]
    public function getKeycloakId(): ?string
    {
        return $this->keycloakId;
    }

    #[Override]
    public function getUsername(): string
    {
        return $this->email;
    }

    #[Override]
    public function getEmail(): string
    {
        return $this->email;
    }

    #[Override]
    public function isEmailVerified(): bool
    {
        return false;
    }

    #[Override]
    public function getFirstName(): string
    {
        return explode(' ', trim($this->name), 2)[0];
    }

    #[Override]
    public function getLastName(): string
    {
        return explode(' ', trim($this->name), 2)[1] ?? '';
    }

    /**
     * @return list<string>
     */
    #[Override]
    public function getRoles(): array
    {
        return [];
    }

    #[Override]
    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    #[Override]
    public function isEnabled(): bool
    {
        return true;
    }
}
