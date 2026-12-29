<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Stand helpers for scripts/test-laravel.py (TASK-073).

Artisan::command('stand:user {email} {password} {--algo=bcrypt} {--name=Stand User}', function (string $email, string $password) {
    $algo = match ($this->option('algo')) {
        'bcrypt' => PASSWORD_BCRYPT,
        'argon2id' => PASSWORD_ARGON2ID,
        default => throw new InvalidArgumentException('--algo must be bcrypt or argon2id'),
    };
    // Inserted as is: the model's "hashed" cast would refuse an argon2id hash while the driver is bcrypt.
    $id = Illuminate\Support\Facades\DB::table('users')->insertGetId([
        'name' => $this->option('name'),
        'email' => $email,
        'password' => password_hash($password, $algo),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $this->line((string) $id);
})->purpose('Create a local user with a bcrypt or argon2id hash; prints its id');

Artisan::command('stand:user:show {email}', function (string $email) {
    $this->line(json_encode(Illuminate\Support\Facades\DB::table('users')->where('email', $email)->first(['id', 'keycloak_id'])));
})->purpose('Print a local user\'s id and keycloak_id as JSON');

Artisan::command('stand:events {--after=0}', function () {
    $this->line(json_encode(Illuminate\Support\Facades\DB::table('keycloak_received_events')
        ->where('id', '>', (int) $this->option('after'))->orderBy('id')->get()));
})->purpose('Print the Keycloak events received after an id, as JSON');

Artisan::command('stand:reset', function () {
    Illuminate\Support\Facades\DB::table('keycloak_received_events')->delete();
    Illuminate\Support\Facades\DB::table('users')->where('email', 'like', 'laravel-stand-%')->delete();
})->purpose('Remove the stand test users and the received events');
