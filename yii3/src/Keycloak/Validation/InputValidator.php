<?php

declare(strict_types=1);

namespace App\Keycloak\Validation;

use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Yiisoft\Validator\Rule\Email;
use Yiisoft\Validator\ValidatorInterface;

/**
 * The Symfony app's input constraints (NotBlank, Email, KeycloakUserShape, NullKeycloakId), with the same property
 * paths and messages: `required` (not blank), `email` (yiisoft/validator's rule) and `prohibited` (empty), `accepted` (Laravel's: yes, on, 1, true), checked
 * in order with the first failure reported, as the Laravel app's `bail`.
 */
final readonly class InputValidator
{
    public function __construct(private ValidatorInterface $validator) {}

    /**
     * @param list<array{0: string, 1: mixed, 2: array<string, string>}> $checks property path, value, rule => message
     *
     * @throws InputValidationFailed
     */
    public function validate(object $input, array $checks): void
    {
        $violations = [];
        foreach ($checks as [$path, $value, $ruleMessages]) {
            foreach ($ruleMessages as $rule => $message) {
                if (!$this->passes($rule, $value)) {
                    $violations[] = ($path !== '' ? $path . ': ' : '') . $message;
                    break;
                }
            }
        }

        if ($violations !== []) {
            throw new InputValidationFailed($input::class, $violations);
        }
    }

    private function passes(string $rule, mixed $value): bool
    {
        $empty = $value === null || $value === [] || (is_string($value) && trim($value) === '');

        return match ($rule) {
            'required' => !$empty,
            'prohibited' => $empty,
            'accepted' => in_array($value, ['yes', 'on', 1, '1', true, 'true'], true),
            'email' => $this->validator->validate($value, [new Email()])->isValid(),
            default => throw new \LogicException(sprintf('Unknown input rule "%s".', $rule)),
        };
    }

    /**
     * KeycloakUserShape: id, username and email present, a valid email, no blank role, a keycloakId not blank when set.
     *
     * @return list<array{0: string, 1: mixed, 2: array<string, string>}>
     */
    public static function userShape(KeycloakUserInterface $user, string $path): array
    {
        $checks = [
            [$path . '.id', $user->getId(), ['required' => 'Local user id must not be blank.']],
            [$path . '.username', $user->getUsername(), ['required' => 'Username must not be blank.']],
            [$path . '.email', $user->getEmail(), [
                'required' => 'Email must not be blank.',
                'email' => 'Email must be a valid email address.',
            ]],
        ];
        foreach (array_values($user->getRoles()) as $index => $role) {
            $checks[] = [sprintf('%s.roles[%d]', $path, $index), $role, ['required' => 'Role names must not be blank.']];
        }
        if ($user->getKeycloakId() !== null) {
            $checks[] = [$path . '.keycloakId', $user->getKeycloakId(), [
                'required' => 'Keycloak id must not be blank when provided.',
            ]];
        }

        return $checks;
    }

    /**
     * NullKeycloakId: a fixture user for the fallback flow must not carry a Keycloak id yet.
     *
     * @return list<array{0: string, 1: mixed, 2: array<string, string>}>
     */
    public static function nullKeycloakId(KeycloakUserInterface $user, string $path, string $label): array
    {
        return [[$path . '.keycloakId', $user->getKeycloakId(), [
            'prohibited' => sprintf('%s fixture user must keep keycloakId=null for fallback testing.', $label),
        ]]];
    }

    /**
     * @return list<array{0: string, 1: mixed, 2: array<string, string>}>
     */
    public static function notBlank(string $path, mixed $value, string $message): array
    {
        return [[$path, $value, ['required' => $message]]];
    }
}
