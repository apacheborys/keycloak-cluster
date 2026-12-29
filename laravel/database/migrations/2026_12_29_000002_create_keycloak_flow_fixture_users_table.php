<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The custom-mapper and local-id fallback flows' fixture users, as the Symfony app's table (TASK-074).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('keycloak_flow_fixture_users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('run_id')->index();
            $table->string('scenario', 64);
            $table->string('username');
            $table->string('email', 320);
            $table->string('plain_password');
            $table->string('first_name');
            $table->string('last_name');
            $table->boolean('email_verified')->default(false);
            $table->boolean('enabled')->default(true);
            $table->jsonb('roles');
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('keycloak_flow_fixture_users');
    }
};
