<?php

declare(strict_types=1);

namespace App\Api;

use Apacheborys\KeycloakPhpClient\Entity\JsonWebToken;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthenticationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthorizationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakInvalidResponseException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakRateLimitException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakServerException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakTransportException;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\StreamFactoryInterface;
use Throwable;

/**
 * The Symfony and Laravel apps' JWT debug endpoints: the client's acceptance service with the configured issuers and
 * audiences (`POST /api/keycloak/verify`, `GET /api/keycloak/me`).
 */
final readonly class KeycloakJwtDebugController
{
    /**
     * @param list<string> $allowedIssuers
     * @param list<string> $allowedAudiences
     */
    public function __construct(
        private KeycloakJwtAcceptanceServiceInterface $jwtAcceptanceService,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
        private array $allowedIssuers,
        private array $allowedAudiences,
    ) {}

    public function verify(Request $request): ResponseInterface
    {
        $token = $this->extractBearerToken($request) ?? $this->extractTokenFromPayload($request);
        if ($token === null) {
            return $this->json([
                'valid' => false,
                'message' => 'JWT token is required. Pass Bearer token or JSON body {"token":"..."}.',
            ], 400);
        }

        try {
            $jwt = JsonWebToken::fromRawToken($token);
        } catch (Throwable) {
            return $this->json([
                'valid' => false,
                'message' => 'JWT could not be parsed.',
            ], 400);
        }

        try {
            $isValid = $this->jwtAcceptanceService->verifyJwt($token, $this->allowedIssuers, $this->allowedAudiences);
        } catch (KeycloakException $exception) {
            return $this->buildVerificationFailureResponse($exception);
        }

        if (!$isValid) {
            return $this->json([
                'valid' => false,
                'message' => 'JWT signature or claims validation failed.',
            ], 401);
        }

        $payload = $jwt->getPayload();

        return $this->json([
            'valid' => true,
            'issuer' => $payload->getIss(),
            'subject' => $payload->getSub()->toString(),
            'preferred_username' => $payload->getPreferredUsername(),
            'client_id' => $payload->getClientId(),
            'expires_at' => $payload->getExp()->format(DATE_ATOM),
        ]);
    }

    public function me(Request $request): ResponseInterface
    {
        $token = $this->extractBearerToken($request);
        if ($token === null) {
            return $this->json([
                'message' => 'Authorization Bearer token is required.',
            ], 401);
        }

        try {
            $jwt = JsonWebToken::fromRawToken($token);
        } catch (Throwable) {
            return $this->json([
                'message' => 'JWT is malformed.',
            ], 400);
        }

        try {
            $isValid = $this->jwtAcceptanceService->verifyJwt($token, $this->allowedIssuers, $this->allowedAudiences);
        } catch (KeycloakException $exception) {
            return $this->buildVerificationFailureResponse($exception);
        }

        if (!$isValid) {
            return $this->json([
                'message' => 'JWT validation failed.',
            ], 401);
        }

        $payload = $jwt->getPayload();

        return $this->json([
            'user_identifier' => $payload->getPreferredUsername() !== ''
                ? $payload->getPreferredUsername()
                : $payload->getSub()->toString(),
            'issuer' => $payload->getIss(),
            'subject' => $payload->getSub()->toString(),
            'scope' => $payload->getScope(),
            'roles' => $this->extractRoles($jwt),
            'expires_at' => $payload->getExp()->format(DATE_ATOM),
        ]);
    }

    private function buildVerificationFailureResponse(KeycloakException $exception): ResponseInterface
    {
        $statusCode = match (true) {
            $exception instanceof KeycloakRateLimitException => 429,
            $exception instanceof KeycloakInvalidResponseException => 502,
            $exception instanceof KeycloakAuthenticationException => 401,
            $exception instanceof KeycloakAuthorizationException => 403,
            $exception instanceof KeycloakServerException,
            $exception instanceof KeycloakTransportException => 503,
            default => 503,
        };

        $reason = match (true) {
            $exception instanceof KeycloakRateLimitException => 'keycloak_rate_limited',
            $exception instanceof KeycloakInvalidResponseException => 'keycloak_invalid_response',
            $exception instanceof KeycloakAuthenticationException => 'keycloak_authentication_failed',
            $exception instanceof KeycloakAuthorizationException => 'keycloak_authorization_failed',
            $exception instanceof KeycloakServerException,
            $exception instanceof KeycloakTransportException => 'keycloak_unavailable',
            default => 'keycloak_unavailable',
        };

        $context = $exception->getContext();

        return $this->json([
            'valid' => false,
            'message' => 'JWT verification failed.',
            'reason' => $reason,
            'keycloak' => [
                'method' => $context->getMethod(),
                'uri' => $this->normalizeOptionalText($context->getUri()),
                'status_code' => $statusCode,
                'error' => $this->sanitizeDiagnosticValue($context->getKeycloakError()),
                'error_description' => $this->sanitizeDiagnosticValue($context->getKeycloakErrorDescription()),
                'correlation_id' => $this->sanitizeDiagnosticValue($context->getCorrelationId()),
            ],
        ], $statusCode);
    }

    /**
     * @return list<string>
     */
    private function extractRoles(JsonWebToken $jwt): array
    {
        $roles = [];

        foreach ($jwt->getPayload()->getRealmAccess()['roles'] as $realmRole) {
            if (is_string($realmRole) && trim($realmRole) !== '') {
                $roles[trim($realmRole)] = true;
            }
        }

        foreach ($jwt->getPayload()->getResourceAccess() as $resourceAccess) {
            foreach ($resourceAccess['roles'] as $resourceRole) {
                if (is_string($resourceRole) && trim($resourceRole) !== '') {
                    $roles[trim($resourceRole)] = true;
                }
            }
        }

        return array_keys($roles);
    }

    private function normalizeOptionalText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalizedValue = trim($value);

        return $normalizedValue !== '' ? $normalizedValue : null;
    }

    private function sanitizeDiagnosticValue(?string $value): ?string
    {
        $normalizedValue = $this->normalizeOptionalText($value);
        if ($normalizedValue === null) {
            return null;
        }

        $patterns = [
            '/Authorization\s*:\s*Bearer\s+\S+/i' => '[redacted credentials]',
            '/\bBearer\s+\S+/i' => '[redacted credentials]',
            '/\bAuthorization\b/i' => 'redacted',
            '/\bBearer\b/i' => 'redacted',
            '/\bclient_secret\b/i' => 'redacted',
            '/\brefresh_token\b/i' => 'redacted',
            '/\baccess_token\b/i' => 'redacted',
            '/\bpassword\b/i' => 'redacted',
        ];

        foreach ($patterns as $pattern => $replacement) {
            $normalizedValue = (string) preg_replace($pattern, $replacement, $normalizedValue);
        }

        return $normalizedValue;
    }

    private function extractTokenFromPayload(Request $request): ?string
    {
        $payload = json_decode((string) $request->getBody(), true);
        if (!is_array($payload)) {
            return null;
        }

        $token = $payload['token'] ?? null;
        if (!is_string($token) || trim($token) === '') {
            return null;
        }

        return trim($token);
    }

    private function extractBearerToken(Request $request): ?string
    {
        $header = $request->getHeaderLine('Authorization');
        if (!is_string($header) || $header === '') {
            return null;
        }

        if (!preg_match('/^Bearer\s+(.+)$/i', $header, $matches)) {
            return null;
        }

        $token = trim($matches[1]);
        if ($token === '') {
            return null;
        }

        return $token;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data, int $status = 200): ResponseInterface
    {
        return $this->responses->createResponse($status)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streams->createStream(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)));
    }
}
