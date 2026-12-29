<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// The local copy of Keycloak users that the events keep up to date, and the events received, as the Symfony app's
// tables (TASK-063 there; TASK-074 here).
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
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
        DB::statement('CREATE INDEX IF NOT EXISTS idx_keycloak_user_copies_realm ON keycloak_user_copies (realm)');
        DB::statement(<<<'SQL'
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
        DB::statement(
            'CREATE INDEX IF NOT EXISTS idx_keycloak_received_events_user ON keycloak_received_events (realm, user_id)',
        );
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS keycloak_received_events');
        DB::statement('DROP TABLE IF EXISTS keycloak_user_copies');
    }
};
