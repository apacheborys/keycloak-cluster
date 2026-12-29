<?php

namespace App\Providers;

use Apacheborys\KeycloakBridgeCore\Events\KeycloakUserMissing;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakUserReconciled;
use Apacheborys\KeycloakBridgeCore\Events\LocalUserIteratorInterface;
use Apacheborys\KeycloakPhpClient\Event;
use App\Keycloak\Events\LocalUserCopyIds;
use App\Keycloak\Events\UserCopySynchronizer;
use AsyncAws\Sqs\SqsClient;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The reconcile's local users are the copies the events keep (the Symfony app's local_user_iterator).
        $this->app->singleton(LocalUserIteratorInterface::class, LocalUserCopyIds::class);

        // The demo's SQS consumer, against ElasticMQ in docker-compose.events.yml.
        $this->app->singleton(SqsClient::class, static fn (Application $app): SqsClient => new SqsClient([
            'endpoint' => config('stand.events.sqs_endpoint'),
            'region' => config('stand.events.sqs_region'),
            'accessKeyId' => config('stand.events.sqs_access_key_id'),
            'accessKeySecret' => config('stand.events.sqs_secret_access_key'),
        ]));
    }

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
            Event\UnknownKeycloakEvent::class,
        ], [UserCopySynchronizer::class, 'onEvent']);
        Events::listen(KeycloakUserReconciled::class, [UserCopySynchronizer::class, 'onReconciled']);
        Events::listen(KeycloakUserMissing::class, [UserCopySynchronizer::class, 'onMissing']);
    }
}
