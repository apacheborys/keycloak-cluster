<?php

declare(strict_types=1);

namespace App\Command;

use Apacheborys\KeycloakPhpClient\DTO\Request\User\CreateUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\CreateUserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\DeleteUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SearchUsersDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\UpdateUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\UpdateUserProfileDto;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

/**
 * The playground of the shared pool (TDD-009 §4.4, TASK-089): this app changes a user of the realm with its own
 * client, and every app is told. The Laravel and Yii3 apps have the same command. Touches only users named pool-*, so the stand's other users are safe.
 */
#[AsCommand(name: 'keycloak:pool', description: 'Create, update or delete a pool-* user in Keycloak with this app\'s client')]
final class KeycloakPoolCommand extends Command
{
    private const string NAME = '/^pool-[a-z0-9-]{1,32}$/D';

    public function __construct(
        private readonly KeycloakHttpClientInterface $keycloak,
        #[Autowire(env: 'KEYCLOAK_BRIDGE_USER_REALM')]
        private readonly string $realm,
        #[Autowire(env: 'KEYCLOAK_BRIDGE_CLIENT_ID')]
        private readonly string $clientId,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('action', InputArgument::REQUIRED, 'create, update or delete')
            ->addArgument('name', InputArgument::REQUIRED, 'The username: pool- and 1 to 32 of a-z, 0-9 and -');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = $input->getArgument('action');
        $name = $input->getArgument('name');
        if (!in_array($action, ['create', 'update', 'delete'], true) || !is_string($name) || preg_match(self::NAME, $name) !== 1) {
            $output->writeln('<error>Usage: keycloak:pool create|update|delete pool-<1 to 32 of a-z, 0-9, -></error>');

            return Command::INVALID;
        }

        try {
            if ($action === 'create') {
                $this->keycloak->createUser(new CreateUserDto(new CreateUserProfileDto(
                    username: $name,
                    email: $name . '@pool.stand.test',
                    emailVerified: true,
                    enabled: true,
                    firstName: 'Pool',
                    lastName: 'User',
                    realm: $this->realm,
                )));
                $id = $this->find($name);
            } else {
                $id = $this->find($name);
                if ($id === null) {
                    $output->writeln(sprintf('<error>No user %s in the realm %s.</error>', $name, $this->realm));

                    return Command::FAILURE;
                }
                if ($action === 'update') {
                    $this->keycloak->updateUser(new UpdateUserDto(
                        realm: $this->realm,
                        profile: new UpdateUserProfileDto(username: $name, firstName: 'Changed ' . gmdate('H:i:s')),
                        userId: Uuid::fromString($id),
                    ));
                } else {
                    $this->keycloak->deleteUser(new DeleteUserDto(realm: $this->realm, userId: Uuid::fromString($id)));
                }
            }
        } catch (Throwable $exception) {
            $output->writeln(sprintf('<error>%s %s failed: %s</error>', $action, $name, $exception->getMessage()));

            return Command::FAILURE;
        }

        $past = ['create' => 'Created', 'update' => 'Updated', 'delete' => 'Deleted'][$action];
        $output->writeln(sprintf('%s %s (%s) in %s as %s', $past, $name, $id ?? '?', $this->realm, $this->clientId));

        return Command::SUCCESS;
    }

    private function find(string $name): ?string
    {
        $found = $this->keycloak->getUsers(new SearchUsersDto(realm: $this->realm, username: $name, exact: true));

        return count($found) === 1 ? $found[0]->getKeycloakId() : null;
    }
}
