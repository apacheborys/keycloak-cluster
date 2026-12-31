<?php

declare(strict_types=1);

namespace App\Command;

use Apacheborys\KeycloakPhpClient\DTO\Request\User\CreateUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\CreateUserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\DeleteUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SearchUsersDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\UpdateUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\UpdateUserProfileDto;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUser;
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
 * client, and every app is told. The Laravel and Yii3 apps have the same command. Touches only the pool's users: a
 * first.last name with its e-mail at example.com, so the stand's other users are safe.
 */
#[AsCommand(name: 'keycloak:pool', description: 'Create, update or delete a pool user (first.last) in Keycloak with this app\'s client')]
final class KeycloakPoolCommand extends Command
{
    private const string NAME = '/^[a-z]{2,20}\.[a-z]{2,20}[0-9]{0,3}$/D';
    private const string DOMAIN = 'example.com';
    /** An update gives the user another of these last names, as after a wedding. */
    private const array LAST_NAMES = [
        'Kowalska', 'Shevchenko', 'Garcia', 'Smith', 'Rossi', 'Weber',
        'Dubois', 'Tanaka', 'Novak', 'Larsen', 'Haddad', 'Silva',
    ];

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
            ->addArgument('name', InputArgument::REQUIRED, 'The username: first.last (a-z), then up to 3 digits, for example anna.kowalska');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $action = $input->getArgument('action');
        $name = $input->getArgument('name');
        if (!in_array($action, ['create', 'update', 'delete'], true) || !is_string($name) || preg_match(self::NAME, $name) !== 1) {
            $output->writeln('<error>Usage: keycloak:pool create|update|delete <first.last>, for example anna.kowalska</error>');

            return Command::INVALID;
        }

        try {
            if ($action === 'create') {
                [$firstName, $lastName] = self::names($name);
                $this->keycloak->createUser(new CreateUserDto(new CreateUserProfileDto(
                    username: $name,
                    email: $name . '@' . self::DOMAIN,
                    emailVerified: true,
                    enabled: true,
                    firstName: $firstName,
                    lastName: $lastName,
                    realm: $this->realm,
                )));
                $id = $this->find($name)?->getKeycloakId();
            } else {
                $user = $this->find($name);
                if ($user === null) {
                    $output->writeln(sprintf('<error>No pool user %s in the realm %s.</error>', $name, $this->realm));

                    return Command::FAILURE;
                }
                $id = $user->getKeycloakId();
                if ($action === 'update') {
                    $others = array_values(array_diff(self::LAST_NAMES, [$user->getLastName()]));
                    $this->keycloak->updateUser(new UpdateUserDto(
                        realm: $this->realm,
                        profile: new UpdateUserProfileDto(username: $name, lastName: $others[random_int(0, count($others) - 1)]),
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

    /** The pool's user of that name: only one whose e-mail the pool gave it. */
    private function find(string $name): ?KeycloakUser
    {
        $found = $this->keycloak->getUsers(new SearchUsersDto(realm: $this->realm, username: $name, exact: true));
        if (count($found) !== 1 || $found[0]->getEmail() !== $name . '@' . self::DOMAIN) {
            return null;
        }

        return $found[0];
    }

    /**
     * anna.kowalska2 → Anna, Kowalska.
     *
     * @return array{string, string}
     */
    private static function names(string $name): array
    {
        [$first, $last] = explode('.', rtrim($name, '0123456789'), 2);

        return [ucfirst($first), ucfirst($last)];
    }
}
