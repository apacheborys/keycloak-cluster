<?php

declare(strict_types=1);

namespace App\Stand;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

#[AsCommand(name: 'stand:reset', description: 'Remove the stand test users')]
final class ResetCommand extends Command
{
    public function __construct(private readonly ConnectionInterface $db)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->db->createCommand("DELETE FROM users WHERE email LIKE 'yii3-stand-%'")->execute();

        return Command::SUCCESS;
    }
}
