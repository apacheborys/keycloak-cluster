<?php

declare(strict_types=1);

use Apacheborys\KeycloakPsr15\KeycloakAuthenticationMiddleware;
use App\Api;
use Yiisoft\Router\Group;
use Yiisoft\Router\Route\Get;
use Yiisoft\Router\Route\Post;

/**
 * The other apps' routes (TASK-073, TASK-074); the bridge adds POST /keycloak/events.
 *
 * @var array $params
 */

return [
    new Get('/', name: 'app/index', action: Api\IndexAction::class),
    Group::create('/api')->routes(
        new Get(
            '/protected/me',
            name: 'api/protected-me',
            action: Api\ProtectedMeAction::class,
            middlewares: [KeycloakAuthenticationMiddleware::class],
        ),
        // JWT debug endpoints: the client's acceptance service with the configured issuers and audiences.
        new Post('/keycloak/verify', name: 'api/keycloak-verify', action: [Api\KeycloakJwtDebugController::class, 'verify']),
        new Get('/keycloak/me', name: 'api/keycloak-me', action: [Api\KeycloakJwtDebugController::class, 'me']),
    ),
];
