<?php

declare(strict_types=1);

namespace App\Stand;

use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Stand helper for scripts/test-yii3.py, as the Laravel app's `stand:user`.
 */
#[AsCommand(name: 'stand:user', description: 'Create a local user with a bcrypt or argon2id hash; prints its id')]
final class UserCommand extends Command
{
    public function __construct(private readonly ConnectionInterface $db)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('email', InputArgument::REQUIRED)
            ->addArgument('password', InputArgument::REQUIRED)
            ->addOption('algo', null, InputOption::VALUE_REQUIRED, 'bcrypt or argon2id', 'bcrypt')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Display name', 'Stand User');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $algo = match ($input->getOption('algo')) {
            'bcrypt' => PASSWORD_BCRYPT,
            'argon2id' => PASSWORD_ARGON2ID,
            default => throw new InvalidArgumentException('--algo must be bcrypt or argon2id'),
        };
        $this->db->createCommand()->insert('users', [
            'name' => (string) $input->getOption('name'),
            'email' => (string) $input->getArgument('email'),
            'password' => password_hash((string) $input->getArgument('password'), $algo),
        ])->execute();
        $output->writeln((string) $this->db->getLastInsertId('users_id_seq'));

        return Command::SUCCESS;
    }
}
