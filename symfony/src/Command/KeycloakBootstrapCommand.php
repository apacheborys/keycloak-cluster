<?php

declare(strict_types=1);

namespace App\Command;

use Apacheborys\SymfonyKeycloakBridgeBundle\Service\KeycloakBootstrapper;
use App\Keycloak\FixtureUser;
use App\Keycloak\LocalUser;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Idempotent: creates the local-id user-profile attribute and the JWT claim mapper
 * for every configured user entity. Run once against a fresh Keycloak realm.
 */
#[AsCommand(
    name: 'keycloak:bootstrap',
    description: 'Ensure the local-id user attribute and its JWT claim mapper exist for every configured user entity'
)]
final class KeycloakBootstrapCommand extends Command
{
    /** @var list<class-string> */
    private const array USER_ENTITIES = [LocalUser::class, FixtureUser::class];

    public function __construct(
        private readonly KeycloakBootstrapper $bootstrapper,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        foreach (self::USER_ENTITIES as $userEntityClass) {
            try {
                $this->bootstrapper->ensureUserIdentifierAttribute($userEntityClass);
                $this->bootstrapper->ensureConfiguredAttributes($userEntityClass);
            } catch (Throwable $exception) {
                $io->error(sprintf('Bootstrap failed for %s: %s', $userEntityClass, $exception->getMessage()));

                return Command::FAILURE;
            }

            $io->writeln(sprintf('  [ok] %s', $userEntityClass));
        }

        $io->success('Keycloak user-identifier attributes and JWT mappers are in place.');

        return Command::SUCCESS;
    }
}
