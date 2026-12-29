<?php

declare(strict_types=1);

namespace App\Command;

use App\Keycloak\Events\UserCopyStore;
use App\Keycloak\Events\WebhookContractCheck;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * Sends signed deliveries to this app's own webhook route and checks each answer and what was recorded
 * (WebhookContractCheck). Needs neither Keycloak nor the events overlay; the Laravel app has the same command.
 */
#[AsCommand(
    name: 'keycloak:events:webhook-check',
    description: 'Check the webhook route contract with signed deliveries: dispatched, duplicate, bad signature, not an envelope, too large',
)]
final class KeycloakEventsWebhookCheckCommand extends Command
{
    private const string ROUTE = 'http://localhost:8000/keycloak/events';

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly UserCopyStore $copies,
        #[Autowire(env: 'KEYCLOAK_EVENTS_SECRET')]
        private readonly string $secret,
        #[Autowire(env: 'KEYCLOAK_BRIDGE_USER_REALM')]
        private readonly string $realm,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('url', null, InputOption::VALUE_REQUIRED, 'The webhook route; default: this app\'s own');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $url = $input->getOption('url') ?? self::ROUTE;
        $secret = $this->secret;
        if (!is_string($url) || $secret === '') {
            $io->error('No webhook secret is configured (KEYCLOAK_EVENTS_SECRET).');

            return Command::INVALID;
        }

        $userId = Uuid::uuid4()->toString();
        $check = new WebhookContractCheck(
            post: function (string $body, array $headers) use ($url): array {
                $response = $this->http->request('POST', $url, ['headers' => $headers, 'body' => $body, 'timeout' => 10]);
                $answer = json_decode($response->getContent(false), true);

                return [$response->getStatusCode(), is_array($answer) ? $answer : []];
            },
            receivedCount: fn (string $eventId): int => $this->copies->receivedCount($this->realm, $eventId),
            secret: $secret,
            realm: $this->realm,
        );

        try {
            $results = $check->run($userId);
        } catch (Throwable $exception) {
            $io->error(sprintf('Webhook check could not run against %s: %s', $url, $exception->getMessage()));

            return Command::FAILURE;
        } finally {
            $this->copies->forget($this->realm, $userId);
        }

        $io->section(sprintf('Keycloak events webhook check (%s)', $url));
        $io->table(
            ['scenario', 'expected status', 'actual status', 'expected', 'actual', 'OK/FAIL'],
            array_map(static fn (array $r): array => [
                $r['name'],
                (string) $r['expected_status'],
                (string) $r['actual_status'],
                $r['expected'],
                $r['actual'],
                $r['ok'] ? 'OK' : 'FAIL',
            ], $results),
        );
        $failed = count(array_filter($results, static fn (array $r): bool => !$r['ok']));
        if ($failed > 0) {
            $io->error(sprintf('Webhook check finished with failures: passed=%d, failed=%d.', count($results) - $failed, $failed));

            return Command::FAILURE;
        }

        $io->success(sprintf('Webhook check passed: scenarios=%d.', count($results)));

        return Command::SUCCESS;
    }
}
