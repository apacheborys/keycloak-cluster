<?php

declare(strict_types=1);

namespace App\Stand;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;

#[AsCommand(name: 'stand:user:show', description: 'Print a local user\'s id and keycloak_id as JSON')]
final class UserShowCommand extends Command
{
    public function __construct(private readonly ConnectionInterface $db)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $row = new Query($this->db)->select(['id', 'keycloak_id'])->from('users')
            ->where(['email' => (string) $input->getArgument('email')])->one();
        $output->writeln(json_encode($row, JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    }
}
