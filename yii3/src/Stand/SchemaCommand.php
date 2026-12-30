<?php

declare(strict_types=1);

namespace App\Stand;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * The stand's tables, as the Laravel app's migrations make them (TASK-079): the users to export, the events' local
 * copies and the flows' fixture users. Idempotent: `make up-yii3` runs it on every start.
 */
#[AsCommand(name: 'stand:schema', description: 'Create the stand tables if they do not exist')]
final class SchemaCommand extends Command
{
    private const array STATEMENTS = [
        'CREATE TABLE IF NOT EXISTS users (
            id BIGSERIAL PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            email VARCHAR(255) NOT NULL UNIQUE,
            password VARCHAR(255) NOT NULL,
            keycloak_id VARCHAR(36) DEFAULT NULL UNIQUE,
            created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL DEFAULT NOW()
        )',
        'CREATE TABLE IF NOT EXISTS keycloak_user_copies (
            keycloak_id UUID NOT NULL PRIMARY KEY,
            realm VARCHAR(255) NOT NULL,
            username VARCHAR(255) NOT NULL,
            email VARCHAR(320) NOT NULL,
            first_name VARCHAR(255) NOT NULL,
            last_name VARCHAR(255) NOT NULL,
            email_verified BOOLEAN NOT NULL,
            enabled BOOLEAN NOT NULL,
            deleted BOOLEAN NOT NULL,
            source VARCHAR(64) NOT NULL,
            updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL
        )',
        'CREATE INDEX IF NOT EXISTS idx_keycloak_user_copies_realm ON keycloak_user_copies (realm)',
        'CREATE TABLE IF NOT EXISTS keycloak_received_events (
            realm VARCHAR(255) NOT NULL,
            event_id VARCHAR(255) NOT NULL,
            type VARCHAR(64) NOT NULL,
            user_id VARCHAR(255) DEFAULT NULL,
            occurred_at TIMESTAMP(3) WITH TIME ZONE NOT NULL,
            received_count INT NOT NULL,
            PRIMARY KEY (realm, event_id)
        )',
        'CREATE INDEX IF NOT EXISTS idx_keycloak_received_events_user ON keycloak_received_events (realm, user_id)',
        'CREATE TABLE IF NOT EXISTS keycloak_flow_fixture_users (
            id UUID NOT NULL PRIMARY KEY,
            run_id UUID NOT NULL,
            scenario VARCHAR(64) NOT NULL,
            username VARCHAR(255) NOT NULL,
            email VARCHAR(320) NOT NULL,
            plain_password VARCHAR(255) NOT NULL,
            first_name VARCHAR(255) NOT NULL,
            last_name VARCHAR(255) NOT NULL,
            email_verified BOOLEAN NOT NULL DEFAULT FALSE,
            enabled BOOLEAN NOT NULL DEFAULT TRUE,
            roles JSONB NOT NULL,
            created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL DEFAULT NOW()
        )',
        'CREATE INDEX IF NOT EXISTS idx_keycloak_flow_fixture_users_run ON keycloak_flow_fixture_users (run_id)',
    ];

    public function __construct(private readonly ConnectionInterface $db)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        foreach (self::STATEMENTS as $sql) {
            $this->db->createCommand($sql)->execute();
        }
        $output->writeln('The stand tables are in place.');

        return Command::SUCCESS;
    }
}
