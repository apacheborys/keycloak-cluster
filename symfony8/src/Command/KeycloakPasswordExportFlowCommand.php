<?php

declare(strict_types=1);

namespace App\Command;

use App\Stand\Person;
use App\Keycloak\FunctionalFlowInput;
use App\Keycloak\KeycloakFunctionalFlowService;
use App\Keycloak\LocalUser;
use Apacheborys\SymfonyKeycloakBridgeBundle\Password\PasswordHashExporter;
use Apacheborys\SymfonyKeycloakBridgeBundle\Password\UnsupportedPasswordHasher;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Throwable;

/**
 * Moves users with the hashes the application stored for them (config/packages/security.yaml), the way a migration
 * does: the application knows only the hash, the bundle's PasswordHashExporter turns it into a credential, and the
 * user logs in to Keycloak with the original password (keycloak-cluster ADR 0011, TASK-039).
 */
#[AsCommand(
    name: 'keycloak:password-export:flow',
    description: 'Create users from stored Symfony password hashes (PasswordHashExporter) and log them in'
)]
final class KeycloakPasswordExportFlowCommand extends Command
{
    private const string PASSWORD = 'Export-Pass-123';
    private const string SALT = 'per-user-salt';

    /**
     * label => [named hasher that made the stored hash, named hasher of the user (null: the class default)]
     */
    private const array SCENARIOS = [
        'auto (class default)' => [null, null],
        'legacy sha512 with salt' => ['legacy_sha512', 'legacy_sha512'],
        'legacy pbkdf2 with salt' => ['legacy_pbkdf2', 'legacy_pbkdf2'],
        'migrate_from, user not yet re-hashed' => ['legacy_sha512', 'migrating'],
    ];

    public function __construct(
        private readonly KeycloakFunctionalFlowService $flowService,
        private readonly PasswordHashExporter $exporter,
        private readonly PasswordHasherFactoryInterface $hashers,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $stamp = date('YmdHis');
        $failed = 0;
        $n = 0;

        foreach (self::SCENARIOS as $label => [$madeBy, $hasherName]) {
            $person = Person::random();
            $username = $person->username;
            $io->section(sprintf('Scenario: %s (username=%s)', $label, $username));

            try {
                // What the application has in its database: the hash and the salt, never the password.
                $probe = new LocalUser('probe', 'probe@example.com', passwordHasherName: $madeBy);
                $hasher = $this->hashers->getPasswordHasher($probe);
                $hash = $hasher->hash(self::PASSWORD, self::SALT);
                $user = new LocalUser(
                    username: $username,
                    email: $person->email(),
                    firstName: $person->firstName,
                    lastName: $person->lastName,
                    emailVerified: true,
                    password: $hash,
                    salt: self::SALT,
                    passwordHasherName: $hasherName,
                );

                $passwordDto = $this->exporter->export($user);
                $io->writeln(sprintf('  exported as %s', $passwordDto->getHashAlgorithm()?->value));

                $this->flowService->runCreateLoginRefreshDelete(
                    input: new FunctionalFlowInput(
                        localUser: $user,
                        passwordDto: $passwordDto,
                        plainPasswordForLogin: self::PASSWORD,
                    ),
                    reportStep: static fn (int $step, string $message) => $io->writeln(
                        sprintf('  [%d/5] %s', $step, $message),
                    ),
                );
                $io->success(sprintf('Scenario "%s" passed.', $label));
            } catch (Throwable $e) {
                $this->logger->error('Password export scenario failed.', ['scenario' => $label, 'exception' => $e]);
                $io->error(sprintf('Scenario "%s" failed: %s', $label, $e->getMessage()));
                ++$failed;
            }
        }

        $io->section('Scenario: a user without a hash is refused');
        try {
            $this->exporter->export(new LocalUser('password-export-none', 'none@example.com'));
            $io->error('Expected UnsupportedPasswordHasher.');
            ++$failed;
        } catch (UnsupportedPasswordHasher $e) {
            $io->writeln('  ' . $e->getMessage());
            $io->success('Refused: such a user is created without a password and sets one in Keycloak.');
        }

        if ($failed > 0) {
            $io->warning(sprintf('Password export flow finished with %d failure(s).', $failed));

            return Command::FAILURE;
        }

        $io->success('Password export flow passed.');

        return Command::SUCCESS;
    }
}
