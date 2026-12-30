<?php

declare(strict_types=1);

namespace App\Command;

use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Holds the catch-up's lock for a while, through the bridge's own JobRunner, so that scripts/test-catch-up-schedule.py
 * can show that a run started meanwhile is skipped (TDD-007 §4.5). It runs no catch-up; the hold is recorded as a run
 * with the count "held". The Laravel and Yii3 apps have the same command.
 */
#[AsCommand(name: 'keycloak:events:hold-lock', description: 'Hold the catch-up lock for --seconds, as a long run would')]
final class KeycloakEventsHoldLockCommand extends Command
{
    public function __construct(
        private readonly JobRunner $runner,
        #[Autowire(env: 'KEYCLOAK_BRIDGE_USER_REALM')]
        private readonly string $realm,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('seconds', null, InputOption::VALUE_REQUIRED, 'How long to hold it', '10');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $seconds = $input->getOption('seconds');
        if (!is_string($seconds) || preg_match('/^[1-9]\d{0,2}$/D', $seconds) !== 1) {
            $output->writeln('<error>--seconds must be 1 to 999.</error>');

            return Command::INVALID;
        }

        $run = $this->runner->run(JobRunner::CATCH_UP, $this->realm, static function () use ($output, $seconds): array {
            $output->writeln(sprintf('Holding the catch-up lock for %d s.', (int) $seconds));
            sleep((int) $seconds);

            return ['held' => (int) $seconds];
        });
        $output->writeln($run->ran ? 'Released.' : sprintf(JobRunner::BUSY_MESSAGE, $this->realm));

        return Command::SUCCESS;
    }
}
