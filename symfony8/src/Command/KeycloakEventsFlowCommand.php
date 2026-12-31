<?php

declare(strict_types=1);

namespace App\Command;

use App\Stand\Person;
use Apacheborys\KeycloakPhpClient\DTO\Request\Role\AssignUserRolesDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Role\CreateRoleDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\Role\GetRolesDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\CreateUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\CreateUserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\DeleteUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\GetUserByIdDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\ResetUserPasswordDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\SearchUsersDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\UpdateUserDto;
use Apacheborys\KeycloakPhpClient\DTO\Request\User\UpdateUserProfileDto;
use Apacheborys\KeycloakPhpClient\DTO\RoleDto;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Apacheborys\KeycloakPhpClient\ValueObject\KeycloakCredentialType;
use App\Keycloak\Events\PubSubEventConsumer;
use App\Keycloak\Events\QueueEventConsumer;
use App\Keycloak\Events\SqsEventConsumer;
use App\Keycloak\Events\UserCopyStore;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * @phpstan-type Copy array{username: string, email: string, first_name: string, deleted: bool, source: string}
 *
 * Changes a user in Keycloak and checks that the local copy follows (TDD-004 §4.10, TASK-063), by one of the three
 * paths: the webhook (delivery on), the catch-up over Keycloak's stored events, or the reconcile (delivery off for
 * both; scripts/test-events-flow.py switches it). `--via=schedule` (TDD-007 §4.5, scripts/test-catch-up-schedule.py)
 * runs no command: delivery off, the scheduled catch-up of the symfony-scheduler container must bring the changes.
 * Each event must arrive exactly once.
 */
#[AsCommand(
    name: 'keycloak:events:flow',
    description: 'Keycloak user changes reach the local copy: webhook, catch-up, reconcile, SQS, Pub/Sub or schedule',
)]
final class KeycloakEventsFlowCommand extends Command
{
    private const string ROLE = 'events-flow';
    private const array PATHS = ['webhook', 'catch-up', 'reconcile', 'sqs', 'pubsub', 'schedule'];

    private SymfonyStyle $io;

    /** The user each run creates and changes: a realistic person (App\Stand\Person). */
    private Person $person;

    /** Run while waiting for a change: reads the queue or subscription on the sqs and pubsub paths. */
    private ?\Closure $pump = null;

    /** @var list<string> */
    private array $contractProblems = [];

    private int $fromQueue = 0;

    public function __construct(
        private readonly KeycloakHttpClientInterface $keycloak,
        private readonly UserCopyStore $copies,
        private readonly SqsEventConsumer $sqs,
        private readonly PubSubEventConsumer $pubsub,
        #[Autowire(env: 'KEYCLOAK_BRIDGE_USER_REALM')]
        private readonly string $realm,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('via', null, InputOption::VALUE_REQUIRED, implode(', ', self::PATHS), 'webhook')
            ->addOption('timeout', null, InputOption::VALUE_REQUIRED, 'Seconds to wait for a change (webhook, schedule)', '30');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new SymfonyStyle($input, $output);
        $via = $input->getOption('via');
        $timeout = $input->getOption('timeout');
        if (!in_array($via, self::PATHS, true) || !is_string($timeout) || preg_match('/^\d+$/D', $timeout) !== 1) {
            $this->io->error('--via must be one of ' . implode(', ', self::PATHS) . ', and --timeout a whole number.');

            return Command::INVALID;
        }

        $this->io->title('Keycloak events flow via ' . $via);
        $this->person = Person::random();
        $username = $this->person->username;
        $since = gmdate('Y-m-d\TH:i:s\Z', time() - 5);

        try {
            match ($via) {
                'webhook' => $this->viaWebhook($username, (int) $timeout),
                'catch-up' => $this->viaCatchUp($username, $since),
                'reconcile' => $this->viaReconcile($username),
                'sqs' => $this->viaQueue($this->sqs, 'aws-sqs', 'message group', $username, (int) $timeout),
                'pubsub' => $this->viaQueue($this->pubsub, 'gcp-pubsub', 'ordering key', $username, (int) $timeout),
                'schedule' => $this->viaSchedule($username, (int) $timeout),
            };
        } catch (RuntimeException $exception) {
            $this->io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $this->io->success('The local copy followed every change, and each event arrived once.');

        return Command::SUCCESS;
    }

    private function viaWebhook(string $username, int $timeout): void
    {
        $newFirstName = $this->person->newFirstName;
        $userId = $this->createUser($username);
        $this->waitFor('created', $userId, $timeout, static fn(?array $c): bool => $c !== null && !$c['deleted']);

        $this->updateUser($username, $userId, firstName: $this->person->newFirstName);
        $this->waitFor('first name', $userId, $timeout, static fn(?array $c): bool => $c['first_name'] === $newFirstName);

        $email = $this->person->email('example.org');
        $this->updateUser($username, $userId, email: $email);
        $this->waitFor('email', $userId, $timeout, static fn(?array $c): bool => $c['email'] === $email);

        $this->assignRole($userId);
        $this->waitForEvent('user.roles_changed', $userId, $timeout);

        $this->resetPassword($userId);
        $this->waitForEvent('user.password_changed', $userId, $timeout);

        $this->deleteUser($userId);
        $this->waitFor('deleted', $userId, $timeout, static fn(?array $c): bool => $c['deleted'] === true);

        $this->assertEachOnce($userId, ['user.created', 'user.updated', 'user.updated', 'user.roles_changed',
            'user.password_changed', 'user.deleted']);
    }

    /**
     * The realm delivers to a queue (aws-sqs, TASK-064) or a topic (gcp-pubsub, TASK-065); the app reads it.
     */
    private function viaQueue(
        QueueEventConsumer $consumer,
        string $transport,
        string $key,
        string $username,
        int $timeout,
    ): void {
        // Events of earlier runs still waiting are handled first, so they do not count for this run.
        do {
            $summary = $consumer->consumeOnce(1);
        } while ($summary['received'] > 0);

        $this->pump = function () use ($consumer): void {
            $summary = $consumer->consumeOnce(1);
            $this->fromQueue += $summary['dispatched'];
            $this->contractProblems = [...$this->contractProblems, ...$summary['contract']];
        };
        $this->viaWebhook($username, $timeout);
        if ($this->fromQueue === 0) {
            // The webhook route could have filled the copy instead: the realm is then still on http.
            throw new RuntimeException(sprintf(
                'No event came through %s. Is the realm on %s (bootstrap --transport)?',
                $consumer->name(),
                $transport,
            ));
        }

        if ($this->contractProblems !== []) {
            throw new RuntimeException('Transport contract: ' . implode('; ', $this->contractProblems));
        }

        $this->io->writeln(sprintf(
            '  %s: %d events; eventId attribute and %s (user id) as expected',
            $consumer->name(),
            $this->fromQueue,
            $key,
        ));
    }

    private function viaCatchUp(string $username, string $since): void
    {
        $newFirstName = $this->person->newFirstName;
        $userId = $this->createUser($username);
        $this->updateUser($username, $userId, firstName: $this->person->newFirstName);
        $email = $this->person->email('example.org');
        $this->updateUser($username, $userId, email: $email);
        $this->assignRole($userId);
        $this->resetPassword($userId);
        if ($this->copies->find($userId) !== null) {
            throw new RuntimeException('The copy changed before the catch-up: is delivery still on?');
        }

        $this->runCommand('keycloak:events:catch-up', ['--since' => $since]);
        $this->check('copy after the catch-up', $userId, static fn(?array $c): bool => $c !== null
            && $c['first_name'] === $newFirstName && $c['email'] === $email && !$c['deleted']);

        $this->deleteUser($userId);
        $this->runCommand('keycloak:events:catch-up', ['--since' => $since]);
        $this->check('deleted after the catch-up', $userId, static fn(?array $c): bool => $c['deleted'] === true);

        // Read again: nothing new, nothing twice.
        $this->runCommand('keycloak:events:catch-up', ['--since' => $since]);
        $this->assertEachOnce($userId, ['user.created', 'user.updated', 'user.updated', 'user.roles_changed',
            'user.password_changed', 'user.deleted']);
    }

    /**
     * Delivery off and no command run here: only the scheduled catch-up can bring the changes.
     */
    private function viaSchedule(string $username, int $timeout): void
    {
        $newFirstName = $this->person->newFirstName;
        $userId = $this->createUser($username);
        $this->updateUser($username, $userId, firstName: $this->person->newFirstName);
        $email = $this->person->email('example.org');
        $this->updateUser($username, $userId, email: $email);
        $this->assignRole($userId);
        $this->resetPassword($userId);
        $this->waitFor('the changes, by the scheduled catch-up', $userId, $timeout, static fn(?array $c): bool => $c !== null
            && $c['first_name'] === $newFirstName && $c['email'] === $email && !$c['deleted']);
        // A run may still be on its way through the page: delete only once the last change is in, so that each event
        // finds the user it is about (the copy reads the user from Keycloak).
        $this->waitForEvent('user.password_changed', $userId, $timeout);

        $this->deleteUser($userId);
        $this->waitForEvent('user.deleted', $userId, $timeout);
        $this->check('deleted', $userId, static fn(?array $c): bool => $c['deleted'] === true);
        $this->assertEachOnce($userId, ['user.created', 'user.updated', 'user.updated', 'user.roles_changed',
            'user.password_changed', 'user.deleted']);
    }

    private function viaReconcile(string $username): void
    {
        $newFirstName = $this->person->newFirstName;
        $userId = $this->createUser($username);
        $this->updateUser($username, $userId, firstName: $this->person->newFirstName);
        $this->runCommand('keycloak:events:reconcile', ['--since' => gmdate('Y-m-d\TH:i:s\Z', time() - 300)]);
        $this->check('copy after the reconcile', $userId, static fn(?array $c): bool => $c !== null
            && $c['first_name'] === $newFirstName && $c['source'] === 'reconcile' && !$c['deleted']);

        $this->deleteUser($userId);
        $this->runCommand('keycloak:events:reconcile', []);
        $this->check('missing user marked deleted', $userId, static fn(?array $c): bool => $c['deleted'] === true);
        $this->assertEachOnce($userId, []);
    }

    private function createUser(string $username): string
    {
        $this->keycloak->createUser(new CreateUserDto(new CreateUserProfileDto(
            username: $username,
            email: $this->person->email(),
            emailVerified: true,
            enabled: true,
            firstName: $this->person->firstName,
            lastName: $this->person->lastName,
            realm: $this->realm,
        )));
        $found = $this->keycloak->getUsers(new SearchUsersDto(realm: $this->realm, username: $username, exact: true));
        if (count($found) !== 1) {
            throw new RuntimeException(sprintf('User %s not found after create.', $username));
        }

        $userId = $found[0]->getKeycloakId();
        $this->io->writeln(sprintf('Created %s (%s)', $username, $userId));

        return $userId;
    }

    private function updateUser(
        string $username,
        string $userId,
        ?string $firstName = null,
        ?string $email = null,
    ): void
    {
        $this->keycloak->updateUser(new UpdateUserDto(
            realm: $this->realm,
            profile: new UpdateUserProfileDto(username: $username, email: $email, firstName: $firstName),
            userId: Uuid::fromString($userId),
        ));
        $this->io->writeln('Updated ' . ($firstName !== null ? 'first name' : 'email'));
    }

    private function assignRole(string $userId): void
    {
        $role = $this->role();
        $this->keycloak->assignRolesToUser(new AssignUserRolesDto($this->realm, Uuid::fromString($userId), [$role]));
        $this->io->writeln('Assigned role ' . self::ROLE);
    }

    private function role(): RoleDto
    {
        foreach ([1, 2] as $attempt) {
            foreach ($this->keycloak->getRoles(new GetRolesDto($this->realm)) as $role) {
                if ($role->getName() === self::ROLE) {
                    return $role;
                }
            }

            if ($attempt === 1) {
                $this->keycloak->createRole(new CreateRoleDto($this->realm, new RoleDto(name: self::ROLE)));
            }
        }

        throw new RuntimeException('Role ' . self::ROLE . ' could not be created.');
    }

    private function resetPassword(string $userId): void
    {
        $user = $this->keycloak->getUserById(new GetUserByIdDto($this->realm, Uuid::fromString($userId)));
        $this->keycloak->resetPassword(new ResetUserPasswordDto(
            realm: $this->realm,
            user: $user,
            type: KeycloakCredentialType::password(),
            value: bin2hex(random_bytes(12)),
            temporary: false,
        ));
        $this->io->writeln('Reset the password');
    }

    private function deleteUser(string $userId): void
    {
        $this->keycloak->deleteUser(new DeleteUserDto(realm: $this->realm, userId: Uuid::fromString($userId)));
        $this->io->writeln('Deleted the user');
    }

    /**
     * @param callable(Copy|null): bool $condition
     */
    private function waitFor(string $what, string $userId, int $timeout, callable $condition): void
    {
        $deadline = microtime(true) + $timeout;
        $started = microtime(true);
        while (!$condition($this->copies->find($userId))) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException(sprintf('The local copy did not show "%s" within %d s.', $what, $timeout));
            }

            // On the sqs path a poll waits up to a second itself; otherwise the webhook fills the copy meanwhile.
            $this->pump !== null ? ($this->pump)() : usleep(200_000);
        }

        $this->io->writeln(sprintf('  local copy: %s after %.1f s', $what, microtime(true) - $started));
    }

    private function waitForEvent(string $type, string $userId, int $timeout): void
    {
        $this->waitFor($type, $userId, $timeout, fn(): bool => in_array(
            $type,
            array_column($this->copies->eventsFor($this->realm, $userId), 'type'),
            true,
        ));
    }

    /**
     * @param callable(Copy|null): bool $condition
     */
    private function check(string $what, string $userId, callable $condition): void
    {
        if (!$condition($this->copies->find($userId))) {
            throw new RuntimeException(sprintf('Expected the local copy to show "%s".', $what));
        }

        $this->io->writeln('  local copy: ' . $what);
    }

    /**
     * @param list<string> $expected event types, oldest first
     */
    private function assertEachOnce(string $userId, array $expected): void
    {
        $events = $this->copies->eventsFor($this->realm, $userId);
        $types = array_column($events, 'type');
        if ($types !== $expected) {
            throw new RuntimeException(sprintf(
                'Events received: [%s]; expected [%s].',
                implode(', ', $types),
                implode(', ', $expected),
            ));
        }

        foreach ($events as $event) {
            if ($event['received_count'] !== 1) {
                throw new RuntimeException(sprintf('%s arrived %d times.', $event['type'], $event['received_count']));
            }
        }

        $summary = $types === [] ? 'none (reconcile)' : implode(', ', $types);
        $this->io->writeln(sprintf('  events: %s, each once', $summary));
    }

    /**
     * @param array<string, string> $options
     */
    private function runCommand(string $name, array $options): void
    {
        $output = new BufferedOutput();
        $application = $this->getApplication() ?? throw new RuntimeException('No console application.');
        $code = $application->find($name)->run(new ArrayInput($options), $output);
        $this->io->writeln(sprintf('  %s: %s', $name, trim(preg_replace('/\s+/', ' ', $output->fetch()) ?? '')));
        if ($code !== Command::SUCCESS) {
            throw new RuntimeException($name . ' failed.');
        }
    }
}
