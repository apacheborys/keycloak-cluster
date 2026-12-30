<?php

declare(strict_types=1);

namespace App\JwtPolicy;

use Apacheborys\KeycloakBridgeCore\Jwt\JwtRequestAuthenticator;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use App\Keycloak\MiddlewareAnswer;

/**
 * One token through the client's acceptance and the core's request authenticator, with the answer the bridge's
 * middleware gives (status and reason, App\Keycloak\MiddlewareAnswer), as the Symfony app's evaluator does with the bundle's authenticator.
 */
final class PolicyEvaluator
{
    /**
     * @param list<string> $issuers
     * @param list<string> $audiences
     * @return array{accepted: bool, http: int, reason: string}
     */
    public function evaluate(
        string $token,
        array $issuers,
        array $audiences,
        KeycloakJwtAcceptanceServiceInterface $acceptance,
        JwtRequestAuthenticator $authenticator,
        bool $exposeInfrastructureFailureStatus,
    ): array {
        $accepted = $acceptance->verifyJwt($token, $issuers, $audiences);
        $answer = MiddlewareAnswer::for($authenticator, $exposeInfrastructureFailureStatus, $token);

        return [
            'accepted' => $accepted,
            'http' => $answer['status'],
            'reason' => $answer['status'] === 200 ? 'accepted' : ($answer['reason'] ?? 'authentication_failed'),
        ];
    }
}
