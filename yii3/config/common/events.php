<?php

declare(strict_types=1);

use Apacheborys\KeycloakBridgeCore\Events\KeycloakUserMissing;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakUserReconciled;
use Apacheborys\KeycloakPhpClient\Event\KeycloakEvent;
use App\Keycloak\Events\UserCopySynchronizer;

// yiisoft/event-dispatcher matches listeners by parent class too: one entry gets every Keycloak event.
return [
    KeycloakEvent::class => [[UserCopySynchronizer::class, 'onEvent']],
    KeycloakUserReconciled::class => [[UserCopySynchronizer::class, 'onReconciled']],
    KeycloakUserMissing::class => [[UserCopySynchronizer::class, 'onMissing']],
];
