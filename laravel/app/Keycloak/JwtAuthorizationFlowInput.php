<?php

declare(strict_types=1);

namespace App\Keycloak;

use App\Keycloak\Validation\InputValidator;
use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;

final readonly class JwtAuthorizationFlowInput
{
    public function __construct(
        private KeycloakUserInterface $localUser,
        private PasswordDto $passwordDto,
        private string $plainPasswordForLogin,
        private string $refreshRealm,
        private string $refreshClientId,
        private string $refreshClientSecret,
    ) {
    }

    public function getLocalUser(): KeycloakUserInterface
    {
        return $this->localUser;
    }

    public function getPasswordDto(): PasswordDto
    {
        return $this->passwordDto;
    }

    public function getPlainPasswordForLogin(): string
    {
        return $this->plainPasswordForLogin;
    }

    public function getRefreshRealm(): string
    {
        return $this->refreshRealm;
    }

    public function getRefreshClientId(): string
    {
        return $this->refreshClientId;
    }

    public function getRefreshClientSecret(): string
    {
        return $this->refreshClientSecret;
    }

    /**
     * @return list<array{0: string, 1: mixed, 2: array<string, string>}>
     */
    public function checks(): array
    {
        return [
            ...InputValidator::userShape($this->localUser, 'localUser'),
            ...InputValidator::notBlank('plainPasswordForLogin', $this->plainPasswordForLogin, 'Plain password for login must not be blank.'),
            ...InputValidator::notBlank('refreshRealm', $this->refreshRealm, 'Refresh realm must not be blank.'),
            ...InputValidator::notBlank('refreshClientId', $this->refreshClientId, 'Refresh client id must not be blank.'),
            ...InputValidator::notBlank('refreshClientSecret', $this->refreshClientSecret, 'Refresh client secret must not be blank.'),
        ];
    }
}
