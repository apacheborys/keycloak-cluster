<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Local copies of Keycloak users and the log of received Keycloak events (TASK-063)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE IF NOT EXISTS keycloak_user_copies (
    keycloak_id UUID NOT NULL,
    realm VARCHAR(255) NOT NULL,
    username VARCHAR(255) NOT NULL,
    email VARCHAR(320) NOT NULL,
    first_name VARCHAR(255) NOT NULL,
    last_name VARCHAR(255) NOT NULL,
    email_verified BOOLEAN NOT NULL,
    enabled BOOLEAN NOT NULL,
    deleted BOOLEAN NOT NULL,
    source VARCHAR(64) NOT NULL,
    updated_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,
    PRIMARY KEY(keycloak_id)
)
SQL);
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_keycloak_user_copies_realm ON keycloak_user_copies (realm)');
        $this->addSql(<<<'SQL'
CREATE TABLE IF NOT EXISTS keycloak_received_events (
    realm VARCHAR(255) NOT NULL,
    event_id VARCHAR(255) NOT NULL,
    type VARCHAR(64) NOT NULL,
    user_id VARCHAR(255) DEFAULT NULL,
    occurred_at TIMESTAMP(3) WITH TIME ZONE NOT NULL,
    received_count INT NOT NULL,
    PRIMARY KEY(realm, event_id)
)
SQL);
        $this->addSql(
            'CREATE INDEX IF NOT EXISTS idx_keycloak_received_events_user ON keycloak_received_events (realm, user_id)',
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS keycloak_received_events');
        $this->addSql('DROP TABLE IF EXISTS keycloak_user_copies');
    }
}
