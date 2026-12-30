<?php

declare(strict_types=1);

namespace App\Keycloak;

use App\Keycloak\Validation\InputValidator;

final readonly class RoleManagementFlowInput
{
    /**
     * @param list<string> $updatedRoles
     */
    public function __construct(
        private LocalUser $localUser,
        private string $plainPassword,
        private array $updatedRoles,
    ) {
    }

    public function getLocalUser(): LocalUser
    {
        return $this->localUser;
    }

    public function getPlainPassword(): string
    {
        return $this->plainPassword;
    }

    /**
     * @return list<string>
     */
    public function getUpdatedRoles(): array
    {
        return $this->updatedRoles;
    }

    /**
     * @return list<array{0: string, 1: mixed, 2: array<string, string>}>
     */
    public function checks(): array
    {
        return [
            ...InputValidator::userShape($this->localUser, 'localUser'),
            ...InputValidator::notBlank('plainPassword', $this->plainPassword, 'Plain password must not be blank.'),
            ...array_merge(...array_map(
                static fn (int $i, mixed $role): array => InputValidator::notBlank(
                    sprintf('updatedRoles[%d]', $i),
                    $role,
                    'Updated role names must not be blank.',
                ),
                array_keys(array_values($this->updatedRoles)),
                array_values($this->updatedRoles),
            )),
        ];
    }
}
