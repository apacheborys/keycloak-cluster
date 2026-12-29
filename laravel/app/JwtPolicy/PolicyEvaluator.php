<?php

declare(strict_types=1);

namespace App\JwtPolicy;

use Apacheborys\KeycloakBridgeCore\Jwt\JwtAuthenticationFailure;
use Apacheborys\KeycloakBridgeCore\Jwt\JwtRequestAuthenticator;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Apacheborys\LaravelKeycloakBridge\Auth\KeycloakAuthenticationException;

/**
 * One token through the client's acceptance and the core's request authenticator, with the answer the `keycloak`
 * guard renders (status and reason), as the Symfony app's evaluator does with the bundle's authenticator.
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
        try {
            $authenticator->authenticate('Bearer ' . $token);

            return ['accepted' => $accepted, 'http' => 200, 'reason' => 'accepted'];
        } catch (JwtAuthenticationFailure $failure) {
            $refusal = KeycloakAuthenticationException::fromFailure($failure, $exposeInfrastructureFailureStatus);

            return [
                'accepted' => $accepted,
                'http' => $refusal->getStatusCode(),
                'reason' => $refusal->getReasonCode() ?? 'authentication_failed',
            ];
        }
    }
}
