<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Keycloak\Events\PubSubEventConsumer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** A small Pub/Sub worker for the demo (TASK-065): pulls Keycloak events from the subscription until stopped. */
#[AsCommand(name: 'keycloak:events:consume-pubsub', description: 'Pull Keycloak events from the Pub/Sub subscription')]
final class KeycloakEventsConsumePubSubCommand extends Command
{
    public function __construct(private readonly PubSubEventConsumer $consumer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('stop-when-empty', null, InputOption::VALUE_NONE, 'Stop once a pull returns nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        do {
            $summary = $this->consumer->consumeOnce(1);
            if ($summary['received'] > 0) {
                $io->writeln(sprintf(
                    '%d received: %d dispatched, %d duplicates, %d refused',
                    $summary['received'],
                    $summary['dispatched'],
                    $summary['duplicates'],
                    $summary['refused'],
                ));
            }

            foreach ($summary['contract'] as $problem) {
                $io->warning('Transport contract: ' . $problem);
            }
        } while (!($input->getOption('stop-when-empty') && $summary['received'] === 0));

        return Command::SUCCESS;
    }
}
