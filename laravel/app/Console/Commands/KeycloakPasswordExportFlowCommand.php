<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Stand\Person;
use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use App\Keycloak\FunctionalFlowInput;
use App\Keycloak\KeycloakFunctionalFlowService;
use App\Keycloak\LocalUser;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Hashing\HashManager;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Moves users with the hashes the application stored for them, the way a migration does: the application knows only
 * the hash (made by one of Laravel's hashers), the client's PasswordDto::fromPhpHash() turns it into a credential, as
 * `keycloak:users:export` does, and the user logs in to Keycloak with the original password. The Symfony app's flow
 * of the same name does this with Symfony's hashers and the bundle's PasswordHashExporter.
 */
#[AsCommand(
    name: 'keycloak:password-export:flow',
    description: 'Create users from stored Laravel password hashes (PasswordDto::fromPhpHash) and log them in'
)]
final class KeycloakPasswordExportFlowCommand extends Command
{
    private const string PASSWORD = 'Export-Pass-123';

    /**
     * label => [Laravel hasher driver, its options]
     */
    private const array SCENARIOS = [
        'bcrypt (the default driver)' => ['bcrypt', []],
        'argon (argon2i)' => ['argon', []],
        'argon2id' => ['argon2id', []],
        'bcrypt with fewer rounds, user not yet re-hashed' => ['bcrypt', ['rounds' => 10]],
    ];

    public function __construct(
        private readonly KeycloakFunctionalFlowService $flowService,
        private readonly HashManager $hashers,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $io = $this->output;
        $stamp = date('YmdHis');
        $failed = 0;
        $n = 0;

        foreach (self::SCENARIOS as $label => [$driver, $options]) {
            $person = Person::random();
            $username = $person->username;
            $io->section(sprintf('Scenario: %s (username=%s)', $label, $username));
            try {
                // What the application has in its database: the hash, never the password. Read as a stored row (the
                // model's "hashed" cast refuses a hash of another algorithm than the configured driver's).
                $stored = (new User())->setRawAttributes([
                    'password' => $this->hashers->driver($driver)->make(self::PASSWORD, $options),
                ]);
                $passwordDto = PasswordDto::fromPhpHash($stored->getAuthPassword());
                $io->writeln(sprintf('  exported as %s', $passwordDto->getHashAlgorithm()?->value));
                $user = new LocalUser(
                    username: $username,
                    email: $person->email(),
                    firstName: $person->firstName,
                    lastName: $person->lastName,
                    emailVerified: true,
                );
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

        $io->section('Scenario: a user without a PHP hash is refused');
        try {
            PasswordDto::fromPhpHash((new User())->setRawAttributes(['password' => md5(self::PASSWORD)])->getAuthPassword());
            $io->error('Expected the hash to be refused.');
            ++$failed;
        } catch (InvalidArgumentException $e) {
            $io->writeln('  ' . $e->getMessage());
            $io->success('Refused: keycloak:users:export counts such a user as refused, and it sets a password in Keycloak.');
        }

        if ($failed > 0) {
            $io->warning(sprintf('Password export flow finished with %d failure(s).', $failed));

            return Command::FAILURE;
        }

        $io->success('Password export flow passed.');

        return Command::SUCCESS;
    }
}
