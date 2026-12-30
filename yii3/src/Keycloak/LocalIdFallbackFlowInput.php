<?php

declare(strict_types=1);

namespace App\Keycloak;

use App\Keycloak\Validation\InputValidator;
use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;

final readonly class LocalIdFallbackFlowInput
{
    public function __construct(
        private FixtureUser $initialUser,
        private FixtureUser $updatedUser,
        private PasswordDto $passwordDto,
        private string $plainPasswordForLogin,
    ) {
    }

    public function getInitialUser(): FixtureUser
    {
        return $this->initialUser;
    }

    public function getUpdatedUser(): FixtureUser
    {
        return $this->updatedUser;
    }

    public function getPasswordDto(): PasswordDto
    {
        return $this->passwordDto;
    }

    public function getPlainPasswordForLogin(): string
    {
        return $this->plainPasswordForLogin;
    }

    /**
     * @return list<array{0: string, 1: mixed, 2: array<string, string>}>
     */
    public function checks(): array
    {
        return [
            ...InputValidator::userShape($this->initialUser, 'initialUser'),
            ...InputValidator::nullKeycloakId($this->initialUser, 'initialUser', 'Initial'),
            ...InputValidator::userShape($this->updatedUser, 'updatedUser'),
            ...InputValidator::nullKeycloakId($this->updatedUser, 'updatedUser', 'Updated'),
            ...InputValidator::notBlank('plainPasswordForLogin', $this->plainPasswordForLogin, 'Plain password for login must not be blank.'),
            ['updatedUser.id', $this->initialUser->getId() === $this->updatedUser->getId(), [
                'accepted' => 'Fallback flow requires the same stable local id before and after update.',
            ]],
        ];
    }
}
