<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Keycloak\Events\SqsEventConsumer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** A small SQS worker for the demo (TASK-064): reads Keycloak events from the queue until stopped or idle. */
#[AsCommand(name: 'keycloak:events:consume-sqs', description: 'Read Keycloak events from the SQS queue')]
final class KeycloakEventsConsumeSqsCommand extends Command
{
    public function __construct(private readonly SqsEventConsumer $consumer)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('stop-when-empty', null, InputOption::VALUE_NONE, 'Stop once a poll returns nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        do {
            $summary = $this->consumer->consumeOnce(5);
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
