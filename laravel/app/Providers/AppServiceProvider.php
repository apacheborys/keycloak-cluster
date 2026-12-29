<?php

namespace App\Providers;

use Apacheborys\KeycloakBridgeCore\Events\KeycloakUserMissing;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakUserReconciled;
use Apacheborys\KeycloakPhpClient\Event;
use App\Listeners\RecordKeycloakEvent;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Laravel matches listeners by class (and interface), not by parent class: list every Keycloak event.
        Events::listen([
            Event\UserCreated::class,
            Event\UserUpdated::class,
            Event\UserDeleted::class,
            Event\UserEmailChanged::class,
            Event\UserEmailVerified::class,
            Event\UserPasswordChanged::class,
            Event\UserRolesChanged::class,
            Event\UserGroupsChanged::class,
            Event\UserLocked::class,
            KeycloakUserReconciled::class,
            KeycloakUserMissing::class,
        ], RecordKeycloakEvent::class);
    }
}
