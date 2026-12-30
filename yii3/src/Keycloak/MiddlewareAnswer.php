<?php

declare(strict_types=1);

namespace App\Keycloak;

use Apacheborys\KeycloakBridgeCore\Jwt\JwtRequestAuthenticator;
use Apacheborys\KeycloakPsr15\KeycloakAuthenticationMiddleware;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * What the app's API answers for a token: the request goes through the bridge's PSR-15 middleware with the given
 * authenticator, as on `/api/protected/me`. The Laravel app reads its guard's rendered refusal instead.
 */
final class MiddlewareAnswer
{
    /**
     * @return array{status: int, reason: ?string} 200 and null when the token is accepted
     */
    public static function for(JwtRequestAuthenticator $authenticator, bool $expose, string $token): array
    {
        $factory = new HttpFactory();
        $middleware = new KeycloakAuthenticationMiddleware($authenticator, $factory, $factory, $expose);
        $response = $middleware->process(
            new ServerRequest('GET', '/api/protected/me', ['Authorization' => 'Bearer ' . $token]),
            new class ($factory) implements RequestHandlerInterface {
                public function __construct(private readonly HttpFactory $factory) {}

                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return $this->factory->createResponse(200);
                }
            },
        );
        $payload = json_decode((string) $response->getBody(), true);

        return [
            'status' => $response->getStatusCode(),
            'reason' => is_array($payload) && is_string($payload['reason'] ?? null) ? $payload['reason'] : null,
        ];
    }
}
