<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Keycloak\Events\UserCopyStore;
use App\Keycloak\Events\WebhookContractCheck;
use Illuminate\Console\Command;
use Illuminate\Container\Attributes\Config;
use Illuminate\Http\Client\Factory as HttpClient;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputOption;
use Throwable;

/**
 * Sends signed deliveries to this app's own webhook route and checks each answer and what was recorded
 * (WebhookContractCheck). Needs neither Keycloak nor the events overlay; the Symfony app has the same command.
 */
#[AsCommand(
    name: 'keycloak:events:webhook-check',
    description: 'Check the webhook route contract with signed deliveries: dispatched, duplicate, bad signature, not an envelope, too large',
)]
final class KeycloakEventsWebhookCheckCommand extends Command
{
    /**
     * @param list<string> $secrets
     */
    public function __construct(
        private readonly HttpClient $http,
        private readonly UserCopyStore $copies,
        #[Config('keycloak.events.secrets')]
        private readonly array $secrets,
        #[Config('keycloak.events.path')]
        private readonly string $path,
        #[Config('stand.user_realm')]
        private readonly string $realm,
        #[Config('stand.self_url')]
        private readonly string $selfUrl,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('url', null, InputOption::VALUE_REQUIRED, 'The webhook route; default: this app\'s own');
    }

    public function handle(): int
    {
        $io = $this->output;
        $url = $this->input->getOption('url') ?? rtrim($this->selfUrl, '/') . $this->path;
        $secret = $this->secrets[0] ?? null;
        if (!is_string($url) || !is_string($secret) || $secret === '') {
            $io->error('No webhook secret is configured (keycloak.events.secrets).');

            return Command::INVALID;
        }

        $userId = Uuid::uuid4()->toString();
        $check = new WebhookContractCheck(
            post: function (string $body, array $headers) use ($url): array {
                $response = $this->http->timeout(10)->withHeaders($headers)->withBody($body, 'application/json')->post($url);

                return [$response->status(), (array) ($response->json() ?? [])];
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
