<?php

declare(strict_types=1);

namespace App\Keycloak\Validation;

use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Illuminate\Contracts\Validation\Factory;

/**
 * The Symfony app's input constraints (NotBlank, Email, KeycloakUserShape, NullKeycloakId) on Laravel's validator,
 * with the same property paths and messages.
 */
final readonly class InputValidator
{
    public function __construct(private Factory $validation)
    {
    }

    /**
     * @param list<array{0: string, 1: mixed, 2: array<string, string>}> $checks property path, value, rule => message
     *
     * @throws InputValidationFailed
     */
    public function validate(object $input, array $checks): void
    {
        $data = [];
        $rules = [];
        $messages = [];
        $paths = [];
        foreach ($checks as $index => [$path, $value, $ruleMessages]) {
            $key = 'field' . $index;
            $paths[$key] = $path;
            $data[$key] = $value;
            $rules[$key] = ['bail', ...array_keys($ruleMessages)];
            foreach ($ruleMessages as $rule => $message) {
                $messages[$key . '.' . $rule] = $message;
            }
        }

        $violations = [];
        foreach ($this->validation->make($data, $rules, $messages)->errors()->messages() as $key => $keyMessages) {
            foreach ($keyMessages as $message) {
                $violations[] = ($paths[$key] !== '' ? $paths[$key] . ': ' : '') . $message;
            }
        }

        if ($violations !== []) {
            throw new InputValidationFailed($input::class, $violations);
        }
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
