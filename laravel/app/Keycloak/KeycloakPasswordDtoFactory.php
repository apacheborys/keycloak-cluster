<?php

declare(strict_types=1);

namespace App\Keycloak;

use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use Apacheborys\KeycloakPhpClient\ValueObject\HashAlgorithm;
use LogicException;

/**
 * Builds a hashed PasswordDto per keycloak-legacy-hash id on purpose, to show each id in the functional suite. A
 * Laravel application reads the stored hash with PasswordDto::fromPhpHash() instead (keycloak:password-export:flow,
 * keycloak:users:export).
 */
final readonly class KeycloakPasswordDtoFactory
{
    private const string SALT = 'stand-salt';

    public function buildPlain(string $plainPassword): PasswordDto
    {
        return new PasswordDto(plainPassword: $plainPassword);
    }

    public function buildHashed(string $plainPassword, HashAlgorithm $algorithm): PasswordDto
    {
        return match ($algorithm) {
            HashAlgorithm::PHP_ARGON2, HashAlgorithm::ARGON => PasswordDto::fromPhpHash(
                password_hash($plainPassword, PASSWORD_ARGON2ID),
            ),
            HashAlgorithm::PHP_BCRYPT, HashAlgorithm::BCRYPT => PasswordDto::fromPhpHash(
                password_hash($plainPassword, PASSWORD_BCRYPT, ['cost' => 10]),
            ),
            HashAlgorithm::SYMFONY_MESSAGE_DIGEST => PasswordDto::symfonyMessageDigest(
                $this->messageDigest($plainPassword),
                self::SALT,
            ),
            HashAlgorithm::SYMFONY_PBKDF2 => PasswordDto::symfonyPbkdf2(
                base64_encode(hash_pbkdf2('sha512', $plainPassword, self::SALT, 1000, 40, true)),
                self::SALT,
            ),
            HashAlgorithm::MD5 => PasswordDto::md5(md5($plainPassword)),
        };
    }

    public function resolveAlgorithm(string $algorithm): HashAlgorithm
    {
        return match (strtolower($algorithm)) {
            'php-argon2', 'argon', 'argon2', 'argon2id' => HashAlgorithm::PHP_ARGON2,
            'php-bcrypt', 'bcrypt' => HashAlgorithm::PHP_BCRYPT,
            'symfony-message-digest', 'sha512' => HashAlgorithm::SYMFONY_MESSAGE_DIGEST,
            'symfony-pbkdf2', 'pbkdf2' => HashAlgorithm::SYMFONY_PBKDF2,
            'md5' => HashAlgorithm::MD5,
            default => throw new LogicException(sprintf(
                'Unsupported algorithm "%s". Use one of: php-argon2, php-bcrypt, symfony-message-digest, '
                . 'symfony-pbkdf2, md5.',
                $algorithm,
            )),
        };
    }

    /** Symfony's MessageDigestPasswordHasher with its defaults: sha512, 5000 iterations, base64. */
    private function messageDigest(string $plainPassword): string
    {
        $salted = $plainPassword . '{' . self::SALT . '}';
        $digest = hash('sha512', $salted, true);
        for ($i = 1; $i < 5000; ++$i) {
            $digest = hash('sha512', $digest . $salted, true);
        }

        return base64_encode($digest);
    }
}
