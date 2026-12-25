<?php

declare(strict_types=1);

namespace App\Keycloak;

use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use App\Validator\KeycloakUserShape;
use DateTimeImmutable;
use DateTimeInterface;
use Override;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherAwareInterface;
use Symfony\Component\Security\Core\User\LegacyPasswordAuthenticatedUserInterface;

/**
 * The stand's local user. It may carry the hash an application stored for it (with its salt and named hasher), so
 * that the password export flow can move it to Keycloak with the bundle's PasswordHashExporter.
 */
#[KeycloakUserShape]
final class LocalUser implements
    KeycloakUserInterface,
    LegacyPasswordAuthenticatedUserInterface,
    PasswordHasherAwareInterface
{
    /**
     * @param string[] $roles
     */
    public function __construct(
        private string $username,
        private string $email,
        private string $firstName = '',
        private string $lastName = '',
        private bool $enabled = true,
        private bool $emailVerified = false,
        private array $roles = [],
        ?string $id = null,
        ?string $keycloakId = null,
        ?DateTimeImmutable $createdAt = null,
        private ?string $password = null,
        private ?string $salt = null,
        private ?string $passwordHasherName = null,
    ) {
        $this->id = $id ?? bin2hex(random_bytes(16));
        $this->keycloakId = $keycloakId;
        $this->createdAt = $createdAt ?? new DateTimeImmutable();
    }

    private string $id;

    private ?string $keycloakId;

    private DateTimeImmutable $createdAt;

    #[Override]
    public function getId(): string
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
        return $this->username;
    }

    #[Override]
    public function getEmail(): string
    {
        return $this->email;
    }

    #[Override]
    public function isEmailVerified(): bool
    {
        return $this->emailVerified;
    }

    #[Override]
    public function getFirstName(): string
    {
        return $this->firstName;
    }

    #[Override]
    public function getLastName(): string
    {
        return $this->lastName;
    }

    /**
     * @return string[]
     */
    #[Override]
    public function getRoles(): array
    {
        return $this->roles;
    }

    #[Override]
    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    #[Override]
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    #[Override]
    public function getPassword(): ?string
    {
        return $this->password;
    }

    #[Override]
    public function getSalt(): ?string
    {
        return $this->salt;
    }

    #[Override]
    public function getPasswordHasherName(): ?string
    {
        return $this->passwordHasherName;
    }
}
