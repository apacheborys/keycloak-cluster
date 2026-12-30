<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Keycloak\IdentifierAttributeCheckService;
use App\Keycloak\LocalUser;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(
    name: 'keycloak:identifier-attribute:check',
    description: 'Check that the identifier attribute neither locks users out nor allows impersonation'
)]
final class KeycloakIdentifierAttributeCheckCommand extends Command
{
    private const string PASSWORD = 'StrongPass123';

    public function __construct(
        private readonly IdentifierAttributeCheckService $checks,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('attribute', null, InputOption::VALUE_REQUIRED, 'Identifier attribute name', 'external-user-id');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $attribute = (string) $input->getOption('attribute');
        $run = substr(str_replace('-', '', Uuid::uuid4()->toString()), 0, 12);

        $steps = [
            'Attribute is editable by admin only and has no required rule' =>
                fn () => $this->checks->checkAttributeConfiguration($attribute),
            'A user without a value can log in and be updated through the admin API' =>
                fn () => $this->checks->checkUserWithoutValue('kc-novalue-' . $run, self::PASSWORD),
            'A user cannot rewrite the attribute to impersonate another local user' =>
                fn () => $this->checks->checkNoImpersonation(
                    $attribute,
                    new LocalUser('kc-victim-' . $run, 'kc-victim-' . $run . '@example.com', 'Victim', 'User'),
                    new LocalUser('kc-attacker-' . $run, 'kc-attacker-' . $run . '@example.com', 'Attacker', 'User'),
                    self::PASSWORD,
                ),
        ];

        $io->section(sprintf('Identifier attribute checks (attribute=%s, run=%s)', $attribute, $run));
        $number = 0;
        foreach ($steps as $title => $step) {
            $io->writeln(sprintf('  [%d/%d] %s', ++$number, count($steps), $title));
            try {
                $step();
            } catch (Throwable $exception) {
                $io->error($exception->getMessage());

                return Command::FAILURE;
            }
        }

        $io->success('Identifier attribute checks passed.');

        return Command::SUCCESS;
    }
}
