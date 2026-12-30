<?php

declare(strict_types=1);

namespace App\Command;

use Apacheborys\KeycloakBridgeCore\Events\CatchUpCursorStoreInterface;
use App\Keycloak\Events\UserCopyStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * What the events have done to this app so far: the local copies, the events received by type, how often each reached
 * the listener (the core drops duplicates before they do, so a repeat means deduplication failed: it should stay 0),
 * and where the catch-up stands. The Laravel app has the same command. Whether the scheduled jobs run is the bridge's
 * keycloak:events:status (TDD-007).
 */
#[AsCommand(
    name: 'keycloak:events:copies',
    description: 'Show the local copies, the events received by type, repeated dispatches and the catch-up cursor',
)]
final class KeycloakEventsCopiesCommand extends Command
{
    public function __construct(
        private readonly UserCopyStore $copies,
        private readonly CatchUpCursorStoreInterface $cursors,
        #[Autowire(env: 'KEYCLOAK_BRIDGE_USER_REALM')]
        private readonly string $realm,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('realm', null, InputOption::VALUE_REQUIRED, 'The realm; default: the users\' realm');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $realm = $input->getOption('realm') ?? $this->realm;
        $realm = is_string($realm) ? $realm : $this->realm;
        $summary = $this->copies->summary($realm);
        $cursor = $this->cursors->load($realm);

        $io->section(sprintf('Keycloak events: local copies (realm=%s)', $realm));
        $io->writeln(sprintf('  local copies: %d active, %d marked deleted', $summary['copies'], $summary['deleted']));
        $io->writeln('  catch-up cursor: ' . ($cursor === null
            ? 'none (run keycloak:events:catch-up --since=now once)'
            : gmdate('Y-m-d\TH:i:s\Z', intdiv($cursor->getTimeMs(), 1000))));
        if ($summary['events'] === []) {
            $io->writeln('  events received: none');

            return Command::SUCCESS;
        }

        $io->table(
            ['type', 'events', 'dispatches', 'repeats (want 0)', 'last occurred'],
            array_map(static fn (array $row): array => [
                $row['type'],
                (string) $row['events'],
                (string) $row['deliveries'],
                (string) ($row['deliveries'] - $row['events']),
                $row['last'],
            ], $summary['events']),
        );
        $repeats = array_sum(array_map(static fn (array $row): int => $row['deliveries'] - $row['events'], $summary['events']));
        if ($repeats > 0) {
            // Deduplication failed, or its store was cleared (a cache clear on the stand): look before trusting the copies.
            $io->warning(sprintf('%d event(s) reached the listener more than once.', $repeats));
        }

        return Command::SUCCESS;
    }
}
