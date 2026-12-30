<?php

declare(strict_types=1);

namespace App\Keycloak;

use Apacheborys\KeycloakPhpClient\DTO\Request\Oidc\OidcTokenRequestDto;
use Apacheborys\KeycloakPhpClient\Entity\JsonWebToken;
use Apacheborys\KeycloakPhpClient\Entity\KeycloakUser;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;
use Apacheborys\KeycloakPhpClient\ValueObject\OidcGrantType;
use Apacheborys\KeycloakBridgeCore\Jwt\FailureReason;
use Apacheborys\KeycloakBridgeCore\Jwt\JwtAuthenticationFailure;
use Apacheborys\KeycloakBridgeCore\Jwt\JwtRequestAuthenticator;
use LogicException;
use RuntimeException;
use GuzzleHttp\Client as HttpClient;
use Yiisoft\Http\Status;
use App\Keycloak\Validation\InputValidator;
use Throwable;

final readonly class KeycloakJwtAuthorizationFlowService
{
    private const string DEBUG_VERIFY_ENDPOINT = 'http://localhost:8000/api/keycloak/verify';
    private const string PROTECTED_ME_ENDPOINT = 'http://localhost:8000/api/protected/me';

    public function __construct(
        private KeycloakServiceInterface $keycloakService,
        private JwtRequestAuthenticator $jwtAuthenticator,
        private KeycloakUserCloneFactory $userCloneFactory,
        private HttpClient $httpClient,
        private InputValidator $validator,
    ) {
    }

    public function runCreateLoginVerifyRefreshDelete(
        JwtAuthorizationFlowInput $input,
        bool $cleanup = true,
        ?callable $reportStep = null,
    ): JwtAuthorizationFlowResult {
        $this->validateInput($input);

        $localUser = $input->getLocalUser();
        $passwordDto = $input->getPasswordDto();
        $plainPasswordForLogin = $input->getPlainPasswordForLogin();
        $refreshRealm = $input->getRefreshRealm();
        $refreshClientId = $input->getRefreshClientId();
        $refreshClientSecret = $input->getRefreshClientSecret();
        $createdUser = null;
        $flowError = null;
        $result = null;

        try {
            $this->report($reportStep, 1, 'Create user');
            $createdUser = $this->keycloakService->createUser(
                localUser: $localUser,
                passwordDto: $passwordDto,
            );

            $this->report($reportStep, 2, 'Login user and receive access/refresh tokens');
            $loginResult = $this->keycloakService->loginUser(
                user: $localUser,
                plainPassword: $plainPasswordForLogin,
            );

            $this->report($reportStep, 3, 'Verify access JWT via direct debug endpoint');
            $debugVerifyEndpointValid = $this->verifyAccessTokenViaDebugEndpoint(
                jwt: $loginResult->getAccessToken()->getRawToken(),
            );

            $expectedProtectedRole = $this->resolveExpectedProtectedRole(jwt: $loginResult->getAccessToken());

            $this->report($reportStep, 4, 'Verify access JWT via protected Yii3 middleware endpoint');
            $protectedEndpointVerification = $this->verifyAccessTokenViaProtectedEndpoint(
                jwt: $loginResult->getAccessToken()->getRawToken(),
                expectedUserIdentifier: $localUser->getId(),
                expectedRole: $expectedProtectedRole,
            );

            $this->report($reportStep, 5, 'Verify protected endpoint negative authenticator responses');
            $protectedEndpointNegativeChecksValid = $this->verifyProtectedEndpointNegativeScenarios();

            $this->report($reportStep, 6, 'Verify access JWT via JwtRequestAuthenticator');
            $accessTokenAuthenticated = $this->authenticateJwt(
                jwt: $loginResult->getAccessToken()->getRawToken(),
            );

            $refreshToken = $loginResult->getRefreshToken();
            if (!is_string($refreshToken) || $refreshToken === '') {
                throw new LogicException('Refresh token is missing after login.');
            }

            $this->report($reportStep, 7, 'Refresh token');
            $refreshResult = $this->keycloakService->refreshToken(
                dto: new OidcTokenRequestDto(
                    realm: $refreshRealm,
                    clientId: $refreshClientId,
                    clientSecret: $refreshClientSecret,
                    refreshToken: $refreshToken,
                    grantType: OidcGrantType::REFRESH_TOKEN,
                ),
            );

            $this->report($reportStep, 8, 'Verify refreshed access JWT via JwtRequestAuthenticator');
            $refreshedAccessTokenAuthenticated = $this->authenticateJwt(
                jwt: $refreshResult->getAccessToken()->getRawToken(),
            );

            $result = new JwtAuthorizationFlowResult(
                createdUser: $createdUser,
                loginResult: $loginResult,
                refreshResult: $refreshResult,
                accessTokenValid: $accessTokenAuthenticated,
                refreshedAccessTokenValid: $refreshedAccessTokenAuthenticated,
                debugVerifyEndpointValid: $debugVerifyEndpointValid,
                protectedEndpointValid: true,
                protectedEndpointNegativeChecksValid: $protectedEndpointNegativeChecksValid,
                protectedEndpointUserIdentifier: $protectedEndpointVerification['user_identifier'],
                protectedEndpointExpectedRole: $expectedProtectedRole,
            );
        } catch (Throwable $exception) {
            $flowError = $exception;
        }

        if ($cleanup) {
            try {
                if ($createdUser instanceof KeycloakUser) {
                    $this->report($reportStep, 9, 'Cleanup: delete user');
                    $this->keycloakService->deleteUser(
                        $this->userCloneFactory->withKeycloakId($localUser, $createdUser->getKeycloakId()),
                    );
                }
            } catch (Throwable $cleanupException) {
                if ($flowError instanceof Throwable) {
                    throw new RuntimeException(
                        sprintf(
                            'JWT authorization flow failed and cleanup failed. Flow error: %s. Cleanup error: %s',
                            $flowError->getMessage(),
                            $cleanupException->getMessage(),
                        ),
                        previous: $flowError,
                    );
                }

                throw $cleanupException;
            }
        }

        if ($flowError instanceof Throwable) {
            throw $flowError;
        }

        if (!$result instanceof JwtAuthorizationFlowResult) {
            throw new RuntimeException('JWT authorization flow finished without result.');
        }

        return $result;
    }

    private function validateInput(JwtAuthorizationFlowInput $input): void
    {
        $this->validator->validate($input, $input->checks());
    }

    private function authenticateJwt(string $jwt): bool
    {
        try {
            $this->jwtAuthenticator->authenticate('Bearer ' . $jwt);
        } catch (JwtAuthenticationFailure $exception) {
            throw new LogicException(
                'JwtRequestAuthenticator rejected JWT token: ' . $exception->getReason()->value,
                0,
                $exception,
            );
        }

        return true;
    }

    private function verifyAccessTokenViaDebugEndpoint(string $jwt): bool
    {
        $response = $this->requestJson(
            method: 'POST',
            url: self::DEBUG_VERIFY_ENDPOINT,
            options: [
                'json' => [
                    'token' => $jwt,
                ],
            ],
        );

        if ($response['status'] !== Status::OK) {
            throw new LogicException(sprintf(
                'Direct verify endpoint returned HTTP %d, expected 200.',
                $response['status'],
            ));
        }

        if (($response['payload']['valid'] ?? null) !== true) {
            throw new LogicException('Direct verify endpoint did not confirm a valid JWT.');
        }

        return true;
    }

    /**
     * @return array{user_identifier: string}
     */
    private function verifyAccessTokenViaProtectedEndpoint(
        string $jwt,
        string $expectedUserIdentifier,
        string $expectedRole,
    ): array {
        $response = $this->requestJson(
            method: 'GET',
            url: self::PROTECTED_ME_ENDPOINT,
            options: [
                'headers' => [
                    'Authorization' => 'Bearer ' . $jwt,
                ],
            ],
        );

        if ($response['status'] !== Status::OK) {
            throw new LogicException(sprintf(
                'Protected endpoint returned HTTP %d, expected 200.',
                $response['status'],
            ));
        }

        $userIdentifier = $response['payload']['user_identifier'] ?? null;
        if (!is_string($userIdentifier) || trim($userIdentifier) === '') {
            throw new LogicException('Protected endpoint did not expose a non-empty user_identifier.');
        }

        if ($userIdentifier !== $expectedUserIdentifier) {
            throw new LogicException(sprintf(
                'Protected endpoint returned user_identifier "%s", expected "%s".',
                $userIdentifier,
                $expectedUserIdentifier,
            ));
        }

        $roles = $this->normalizeResponseRoles($response['payload']['roles'] ?? null);
        if (!in_array($expectedRole, $roles, true)) {
            throw new LogicException(sprintf(
                'Protected endpoint roles [%s] do not contain the expected role "%s".',
                implode(', ', $roles),
                $expectedRole,
            ));
        }

        return [
            'user_identifier' => $userIdentifier,
        ];
    }

    private function verifyProtectedEndpointNegativeScenarios(): bool
    {
        $missingTokenResponse = $this->requestJson(
            method: 'GET',
            url: self::PROTECTED_ME_ENDPOINT,
        );

        if ($missingTokenResponse['status'] !== Status::UNAUTHORIZED) {
            throw new LogicException(sprintf(
                'Protected endpoint without Authorization returned HTTP %d, expected 401.',
                $missingTokenResponse['status'],
            ));
        }

        if (($missingTokenResponse['payload']['message'] ?? null) !== 'Authentication required.') {
            throw new LogicException('Protected endpoint without Authorization returned an unexpected message.');
        }

        $malformedTokenResponse = $this->requestJson(
            method: 'GET',
            url: self::PROTECTED_ME_ENDPOINT,
            options: [
                'headers' => [
                    'Authorization' => 'Bearer not-a-jwt',
                ],
            ],
        );

        if ($malformedTokenResponse['status'] !== Status::UNAUTHORIZED) {
            throw new LogicException(sprintf(
                'Protected endpoint with malformed token returned HTTP %d, expected 401.',
                $malformedTokenResponse['status'],
            ));
        }

        if (($malformedTokenResponse['payload']['reason'] ?? null) !== FailureReason::MalformedToken->value) {
            throw new LogicException(sprintf(
                'Protected endpoint with malformed token returned reason "%s", expected "%s".',
                is_scalar($malformedTokenResponse['payload']['reason'] ?? null)
                    ? (string) $malformedTokenResponse['payload']['reason']
                    : 'missing',
                FailureReason::MalformedToken->value,
            ));
        }

        return true;
    }

    private function resolveExpectedProtectedRole(JsonWebToken $jwt): string
    {
        $roles = $this->extractRoles(jwt: $jwt);

        return $roles[0] ?? 'ROLE_USER';
    }

    /**
     * @return list<string>
     */
    private function extractRoles(JsonWebToken $jwt): array
    {
        $rawRoles = $jwt->getPayload()->getRealmAccess()['roles'];

        foreach ($jwt->getPayload()->getResourceAccess() as $resourceAccess) {
            foreach ($resourceAccess['roles'] as $resourceRole) {
                if (!is_string($resourceRole)) {
                    continue;
                }

                $rawRoles[] = $resourceRole;
            }
        }

        return $this->normalizeResponseRoles($rawRoles);
    }

    /**
     * @return list<string>
     */
    private function normalizeResponseRoles(mixed $roles): array
    {
        if (!is_array($roles)) {
            return [];
        }

        $normalizedRoles = [];
        foreach ($roles as $role) {
            if (!is_string($role)) {
                continue;
            }

            $trimmedRole = trim($role);
            if ($trimmedRole === '') {
                continue;
            }

            $normalizedRoles[$trimmedRole] = true;
        }

        if ($normalizedRoles === []) {
            $normalizedRoles['ROLE_USER'] = true;
        }

        return array_keys($normalizedRoles);
    }

    /**
     * @param array<string, mixed> $options
     * @return array{status: int, payload: array<string, mixed>}
     */
    private function requestJson(string $method, string $url, array $options = []): array
    {
        $requestOptions = $options;
        $requestOptions['headers'] = array_merge(
            ['Accept' => 'application/json'],
            is_array($options['headers'] ?? null) ? $options['headers'] : [],
        );

        try {
            $request = ['headers' => $requestOptions['headers'], 'http_errors' => false];
            $response = $this->httpClient->request(
                $method,
                $url,
                isset($requestOptions['json']) ? [...$request, 'json' => $requestOptions['json']] : $request,
            );
            $statusCode = $response->getStatusCode();
            $body = (string) $response->getBody();
        } catch (Throwable $exception) {
            throw new LogicException(sprintf(
                'HTTP request to "%s %s" failed: %s',
                $method,
                $url,
                $exception->getMessage(),
            ), 0, $exception);
        }

        try {
            $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new LogicException(sprintf(
                'HTTP response from "%s %s" is not valid JSON: %s',
                $method,
                $url,
                $exception->getMessage(),
            ), 0, $exception);
        }

        if (!is_array($payload)) {
            throw new LogicException(sprintf(
                'HTTP response from "%s %s" is not a JSON object.',
                $method,
                $url,
            ));
        }

        return [
            'status' => $statusCode,
            'payload' => $payload,
        ];
    }

    private function report(?callable $reportStep, int $stepNumber, string $message): void
    {
        if ($reportStep !== null) {
            $reportStep($stepNumber, $message);
        }
    }
}
