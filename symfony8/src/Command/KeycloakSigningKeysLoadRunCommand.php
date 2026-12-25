<?php

declare(strict_types=1);

namespace App\Command;

use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use JsonException;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

/**
 * Load run for ADR 0008 Addendum 1 (TASK-020): parallel processes verify real tokens against one shared
 * pool. Each worker is a separate PHP process, like PHP-FPM workers. The parent refreshes a service-account
 * token for them. Counting the requests to Keycloak is done outside, from the nginx access log
 * (scripts/load-run-signing-keys.sh).
 */
#[AsCommand(
    name: 'keycloak:signing-keys:load-run',
    description: 'Parallel token verification against the shared signing-key pool (ADR 0008 load run)'
)]
final class KeycloakSigningKeysLoadRunCommand extends Command
{
    private const int TOKEN_REFRESH_SECONDS = 20;

    /**
     * @param list<string> $allowedIssuers
     * @param list<string> $allowedAudiences
     */
    public function __construct(
        private readonly KeycloakJwtAcceptanceServiceInterface $acceptance,
        #[Autowire('%keycloak.allowed_issuers%')]
        private readonly array $allowedIssuers,
        #[Autowire('%keycloak.allowed_audiences%')]
        private readonly array $allowedAudiences,
        #[Autowire('%env(KEYCLOAK_BRIDGE_BASE_URL)%')]
        private readonly string $baseUrl,
        #[Autowire('%env(KEYCLOAK_BRIDGE_CLIENT_REALM)%')]
        private readonly string $clientRealm,
        #[Autowire('%env(KEYCLOAK_BRIDGE_CLIENT_ID)%')]
        private readonly string $clientId,
        #[Autowire('%env(KEYCLOAK_BRIDGE_CLIENT_SECRET)%')]
        private readonly string $clientSecret,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('workers', null, InputOption::VALUE_REQUIRED, 'Parallel worker processes', '8')
            ->addOption('duration', null, InputOption::VALUE_REQUIRED, 'Seconds to run', '300')
            ->addOption('worker-until', null, InputOption::VALUE_REQUIRED, 'Internal: worker mode deadline')
            ->addOption('token-file', null, InputOption::VALUE_REQUIRED, 'Internal: worker mode token file');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $until = $input->getOption('worker-until');
        $tokenFile = $input->getOption('token-file');
        if (is_string($until) && is_string($tokenFile)) {
            $output->writeln(json_encode($this->work((float) $until, $tokenFile), JSON_THROW_ON_ERROR));

            return Command::SUCCESS;
        }

        $io = new SymfonyStyle($input, $output);
        $workers = max(1, (int) $input->getOption('workers'));
        $duration = max(1, (int) $input->getOption('duration'));

        return $this->runParent($io, $workers, $duration);
    }

    private function runParent(SymfonyStyle $io, int $workers, int $duration): int
    {
        $tokenFile = sys_get_temp_dir() . '/keycloak-load-run-' . getmypid() . '.jwt';
        try {
            return $this->runWorkers($io, $workers, $duration, $tokenFile);
        } finally {
            @unlink($tokenFile);
            @unlink($tokenFile . '.tmp');
        }
    }

    private function runWorkers(SymfonyStyle $io, int $workers, int $duration, string $tokenFile): int
    {
        $this->writeToken($tokenFile);
        $until = microtime(true) + $duration;

        $processes = [];
        for ($i = 0; $i < $workers; $i++) {
            $process = proc_open(
                [
                    PHP_BINARY, 'bin/console', (string) $this->getName(), '--env=' . $this->environment,
                    '--worker-until=' . $until, '--token-file=' . $tokenFile, '--no-interaction',
                ],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            if (!is_resource($process)) {
                throw new RuntimeException('Could not start worker ' . $i);
            }
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $processes[] = ['process' => $process, 'pipes' => $pipes, 'out' => '', 'err' => ''];
        }
        $io->writeln(sprintf('Started %d workers for %d s (env %s).', $workers, $duration, $this->environment));

        $nextToken = microtime(true) + self::TOKEN_REFRESH_SECONDS;
        do {
            usleep(200_000);
            if (microtime(true) >= $nextToken && microtime(true) < $until) {
                $this->writeToken($tokenFile);
                $nextToken = microtime(true) + self::TOKEN_REFRESH_SECONDS;
            }

            $running = 0;
            foreach ($processes as &$worker) {
                $worker['out'] .= (string) stream_get_contents($worker['pipes'][1]);
                $worker['err'] .= (string) stream_get_contents($worker['pipes'][2]);
                if (proc_get_status($worker['process'])['running']) {
                    $running++;
                }
            }
            unset($worker);
        } while ($running > 0);

        $total = ['ok' => 0, 'rejected' => 0, 'errors' => [], 'max_ms' => 0.0, 'first_ms' => []];
        foreach ($processes as $i => $worker) {
            $worker['out'] .= (string) stream_get_contents($worker['pipes'][1]);
            proc_close($worker['process']);
            try {
                /** @var array{ok: int, rejected: int, errors: array<string, int>, max_ms: float, first_ms: float} $result */
                $result = json_decode(trim($worker['out']), true, 8, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $io->error(sprintf('Worker %d gave no result: %s', $i, trim($worker['err'] . $worker['out'])));

                return Command::FAILURE;
            }
            $total['ok'] += $result['ok'];
            $total['rejected'] += $result['rejected'];
            foreach ($result['errors'] as $class => $count) {
                $total['errors'][$class] = ($total['errors'][$class] ?? 0) + $count;
            }
            $total['max_ms'] = max($total['max_ms'], $result['max_ms']);
            $total['first_ms'][] = $result['first_ms'];
        }
        $io->table(['metric', 'value'], [
            ['verifications accepted', $total['ok']],
            ['valid tokens rejected', $total['rejected']],
            ['errors', $total['errors'] === [] ? 0 : json_encode($total['errors'], JSON_THROW_ON_ERROR)],
            ['slowest verification, ms', round($total['max_ms'])],
            ['first verification per worker, ms (cold start)', implode(', ', array_map(
                static fn (float $ms): string => (string) round($ms),
                $total['first_ms'],
            ))],
        ]);

        if ($total['rejected'] > 0 || $total['errors'] !== [] || $total['ok'] === 0) {
            $io->error('Valid tokens were not accepted.');

            return Command::FAILURE;
        }
        $io->success('Every verification of a valid token succeeded.');

        return Command::SUCCESS;
    }

    /**
     * @return array{ok: int, rejected: int, errors: array<string, int>, max_ms: float, first_ms: float}
     */
    private function work(float $until, string $tokenFile): array
    {
        $result = ['ok' => 0, 'rejected' => 0, 'errors' => [], 'max_ms' => 0.0, 'first_ms' => 0.0];
        while (microtime(true) < $until) {
            $token = trim((string) file_get_contents($tokenFile));
            $started = microtime(true);
            try {
                $accepted = $this->acceptance->verifyJwt($token, $this->allowedIssuers, $this->allowedAudiences);
                $result[$accepted ? 'ok' : 'rejected']++;
            } catch (Throwable $exception) {
                $result['errors'][$exception::class] = ($result['errors'][$exception::class] ?? 0) + 1;
            }
            $ms = (microtime(true) - $started) * 1000;
            if ($result['first_ms'] === 0.0) {
                $result['first_ms'] = $ms;
            }
            $result['max_ms'] = max($result['max_ms'], $ms);
            usleep(random_int(10_000, 50_000));
        }

        return $result;
    }

    private function writeToken(string $file): void
    {
        $response = file_get_contents(
            rtrim($this->baseUrl, '/') . '/realms/' . rawurlencode($this->clientRealm) . '/protocol/openid-connect/token',
            false,
            stream_context_create(['http' => [
                'method' => 'POST',
                'header' => 'Content-Type: application/x-www-form-urlencoded',
                'content' => http_build_query([
                    'grant_type' => 'client_credentials',
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                ]),
                'timeout' => 5,
            ]]),
        );
        /** @var array{access_token?: string} $data */
        $data = json_decode((string) $response, true) ?: [];
        if (!isset($data['access_token'])) {
            throw new RuntimeException('Could not obtain a service-account token for the load run.');
        }

        file_put_contents($file . '.tmp', $data['access_token']);
        rename($file . '.tmp', $file);
    }
}
