<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The Keycloak events the stand app received, for scripts/test-laravel.py (TASK-073).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('keycloak_received_events', function (Blueprint $table) {
            $table->id();
            $table->string('event');
            $table->string('event_id')->nullable();
            $table->string('keycloak_user_id')->nullable();
            $table->timestamp('received_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('keycloak_received_events');
    }
};
