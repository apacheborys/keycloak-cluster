<?php

declare(strict_types=1);

namespace App\Keycloak\Validation;

use RuntimeException;

/**
 * A flow input failed validation: each violation reads "path: message", as the Symfony app renders them.
 */
final class InputValidationFailed extends RuntimeException
{
    /**
     * @param list<string> $violations
     */
    public function __construct(string $inputClass, private readonly array $violations)
    {
        parent::__construct(sprintf('Object(%s) is invalid: %s', $inputClass, implode(' ', $violations)));
    }

    /**
     * @return list<string>
     */
    public function getViolations(): array
    {
        return $this->violations;
    }
}
