<?php

declare(strict_types=1);

namespace App\JwtPolicy;

use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Apacheborys\SymfonyKeycloakBridgeBundle\Security\KeycloakJwtAuthenticator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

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
        KeycloakJwtAuthenticator $authenticator,
    ): array {
        $accepted = $acceptance->verifyJwt($token, $issuers, $audiences);
        $request = new Request(server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        try {
            $authenticator->authenticate($request);

            return ['accepted' => $accepted, 'http' => 200, 'reason' => 'accepted'];
        } catch (AuthenticationException $exception) {
            $response = $authenticator->onAuthenticationFailure($request, $exception);
            $body = json_decode((string) $response?->getContent(), true, flags: JSON_THROW_ON_ERROR);

            return [
                'accepted' => $accepted,
                'http' => $response?->getStatusCode() ?? 500,
                'reason' => $body['reason'] ?? 'authentication_failed',
            ];
        }
    }
}
