<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The scheduled catch-up (TDD-007 §4.5), run by the laravel-scheduler container (`schedule:work`). The bridge's
// command takes the cache lock itself; onOneServer() keeps a second scheduler host from starting it at all. Under a
// minute (the stand's checks) every 10 s, else every CATCH_UP_INTERVAL / 60 minutes. The stand leaves the reconcile
// out: its flows check that path by hand.
$catchUpInterval = (int) env('CATCH_UP_INTERVAL', 600);
$catchUp = Schedule::command('keycloak:events:catch-up')->onOneServer();
$catchUpInterval < 60
    ? $catchUp->everyTenSeconds()
    : $catchUp->cron(sprintf('*/%d * * * *', intdiv($catchUpInterval, 60)));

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

Artisan::command('stand:reset', function () {
    Illuminate\Support\Facades\DB::table('users')->where('email', 'like', 'laravel-stand-%')->delete();
})->purpose('Remove the stand test users');
