<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Stand\Person;
use Apacheborys\KeycloakPhpClient\DTO\PasswordDto;
use App\Keycloak\FunctionalFlowInput;
use App\Keycloak\KeycloakFunctionalFlowService;
use App\Keycloak\LocalUser;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Input\InputInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;
use Yiisoft\Security\PasswordHasher;

/**
 * Moves users with the hashes the application stored for them, the way a migration does: the application knows only
 * the hash (made by yiisoft/security's PasswordHasher), the client's PasswordDto::fromPhpHash() turns it into a credential, as
 * `keycloak:users:export` does, and the user logs in to Keycloak with the original password. The Symfony app's flow
 * of the same name does this with Symfony's hashers and the bundle's PasswordHashExporter.
 */
#[AsCommand(
    name: 'keycloak:password-export:flow',
    description: 'Create users from stored Yii password hashes (PasswordDto::fromPhpHash) and log them in'
)]
final class KeycloakPasswordExportFlowCommand extends Command
{
    private const string PASSWORD = 'Export-Pass-123';

    /**
     * label => [PasswordHasher algorithm, its options]
     */
    private const array SCENARIOS = [
        'bcrypt (PasswordHasher default)' => [PASSWORD_DEFAULT, []],
        'argon2i' => [PASSWORD_ARGON2I, []],
        'argon2id' => [PASSWORD_ARGON2ID, []],
        'bcrypt with a lower cost, user not yet re-hashed' => [PASSWORD_BCRYPT, ['cost' => 10]],
    ];

    public function __construct(
        private readonly KeycloakFunctionalFlowService $flowService,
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

        foreach (self::SCENARIOS as $label => [$algorithm, $options]) {
            $person = Person::random();
            $username = $person->username;
            $io->section(sprintf('Scenario: %s (username=%s)', $label, $username));
            try {
                // What the application has in its database: the hash, never the password.
                $stored = new PasswordHasher($algorithm, $options)->hash(self::PASSWORD);
                $passwordDto = PasswordDto::fromPhpHash($stored);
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
            PasswordDto::fromPhpHash(md5(self::PASSWORD));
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
