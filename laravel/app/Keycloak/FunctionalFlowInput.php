<?php

declare(strict_types=1);

namespace App\Keycloak;

use App\Keycloak\Validation\InputValidator;
use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;

final readonly class FunctionalFlowInput
{
    public function __construct(
        private LocalUser $localUser,
        private PasswordDto $passwordDto,
        private string $plainPasswordForLogin,
    ) {
    }

    public function getLocalUser(): LocalUser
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

    /**
     * @return list<array{0: string, 1: mixed, 2: array<string, string>}>
     */
    public function checks(): array
    {
        return [
            ...InputValidator::userShape($this->localUser, 'localUser'),
            ...InputValidator::notBlank('plainPasswordForLogin', $this->plainPasswordForLogin, 'Plain password for login must not be blank.'),
        ];
    }
}
