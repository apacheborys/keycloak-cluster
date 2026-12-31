<?php

declare(strict_types=1);

namespace App\Stand;

/**
 * A realistic person for the stand's checks: anna.kowalska4821 (Anna Kowalska), so the admin console and the stand
 * console show people, not test ids. Four digits keep runs apart. The Symfony apps and the Laravel app have the same class.
 */
final readonly class Person
{
    private const array FIRST_NAMES = [
        'Anna', 'Oleh', 'Maria', 'Liam', 'Sofia', 'Jonas', 'Emma', 'Yuki', 'Lukas', 'Ingrid', 'Amira', 'Mateo',
    ];
    private const array LAST_NAMES = [
        'Kowalska', 'Shevchenko', 'Garcia', 'Smith', 'Rossi', 'Weber', 'Dubois', 'Tanaka', 'Novak', 'Larsen', 'Haddad',
        'Silva',
    ];

    private function __construct(
        public string $firstName,
        public string $lastName,
        public string $username,
        /** Another first name, for a check that changes it. */
        public string $newFirstName,
    ) {
    }

    public static function random(): self
    {
        $first = self::pick(self::FIRST_NAMES);
        $last = self::pick(self::LAST_NAMES);
        $others = array_values(array_diff(self::FIRST_NAMES, [$first]));

        return new self(
            $first,
            $last,
            strtolower($first . '.' . $last) . random_int(1000, 9999),
            self::pick($others),
        );
    }

    public function email(string $domain = 'example.com'): string
    {
        return $this->username . '@' . $domain;
    }

    /**
     * @param list<string> $names
     */
    private static function pick(array $names): string
    {
        return $names[random_int(0, count($names) - 1)];
    }
}
