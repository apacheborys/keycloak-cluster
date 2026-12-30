<?php

declare(strict_types=1);

namespace App\Api;

use Apacheborys\Yii3KeycloakBridge\Auth\KeycloakIdentity;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Yiisoft\Auth\Middleware\Authentication;

/**
 * `GET /api/protected/me` behind the bridge's middleware, as the other apps' route: the identity is the token's
 * identifier claim without the callsign, so an exported user's is its local id.
 */
final readonly class ProtectedMeAction
{
    public function __construct(private ResponseFactoryInterface $responses, private StreamFactoryInterface $streams) {}

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        $identity = $request->getAttribute(Authentication::class);
        $body = $identity instanceof KeycloakIdentity
            ? ['user_identifier' => $identity->getId(), 'roles' => $identity->getRoles()]
            : ['user_identifier' => null, 'roles' => []];

        return $this->responses->createResponse()
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streams->createStream(json_encode($body, JSON_THROW_ON_ERROR)));
    }
}
