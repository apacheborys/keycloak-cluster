<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Apacheborys\KeycloakBridgeCore\Callsign\CallsignValuePrefixer;
use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthenticationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthorizationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakErrorContext;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakInvalidResponseException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakRateLimitException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakServerException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakTransportException;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Apacheborys\KeycloakBridgeCore\Jwt\FailureReason;
use Apacheborys\KeycloakBridgeCore\Jwt\JwtAuthenticationFailure;
use Apacheborys\KeycloakBridgeCore\Jwt\JwtRequestAuthenticator;
use Apacheborys\LaravelKeycloakBridge\Auth\KeycloakAuthenticationException as GuardRefusal;
use Apacheborys\LaravelKeycloakBridge\UserEntityConfigs;
use App\Keycloak\LocalUser;
use Closure;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Illuminate\Console\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Illuminate\Container\Attributes\Config;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

#[AsCommand(
    name: 'keycloak:authenticator-failure:flow',
    description: 'Validate the keycloak guard failure response mapping without forcing real Keycloak outages'
)]
final class KeycloakAuthenticatorFailureFlowCommand extends Command
{
    /** @var list<UserEntityConfig> */
    private readonly array $userEntityConfigs;

    public function __construct(
        #[Config('keycloak.base_url')]
        private readonly string $baseUrl,
        #[Config('keycloak.client_realm')]
        private readonly string $clientRealm,
        #[Config('keycloak.client_id')]
        private readonly string $clientId,
        #[Config('keycloak.security.allowed_issuers')]
        private readonly array $allowedIssuers,
        #[Config('keycloak.security.allowed_audiences')]
        private readonly array $allowedAudiences,
        UserEntityConfigs $userEntityConfigs,
        private readonly CallsignValuePrefixer $callsignValuePrefixer,
        #[Config('keycloak.security.expose_infrastructure_failure_status')]
        private readonly bool $exposeInfrastructureFailureStatus,
        private readonly LoggerInterface $logger,
    ) {
        $this->userEntityConfigs = $userEntityConfigs->all;

        parent::__construct();
    }

    public function handle(): int
    {
        $input = $this->input;
        $output = $this->output;
        $io = $this->output;
        $runId = Uuid::uuid4()->toString();

        try {
            $flowConfig = $this->resolveFlowUserEntityConfig();
            $validJwt = $this->buildValidJwt($flowConfig);
            $scenarios = $this->buildScenarios($validJwt);

            $rows = [];
            $failed = 0;

            foreach ($scenarios as $scenario) {
                $result = $this->runScenario(
                    token: $scenario['token'],
                    verificationService: $scenario['service'],
                    expectedStatus: $scenario['expected_status'],
                    expectedReason: $scenario['expected_reason'],
                );

                $rows[] = [
                    $scenario['name'],
                    (string) $scenario['expected_status'],
                    (string) $result['actual_status'],
                    $scenario['expected_reason'],
                    $result['actual_reason'],
                    $result['ok'] ? 'OK' : 'FAIL',
                ];

                if (!$result['ok']) {
                    $failed++;

                    $this->logger->error('Keycloak authenticator failure flow scenario failed.', [
                        'run_id' => $runId,
                        'scenario' => $scenario['name'],
                        'expected_status' => $scenario['expected_status'],
                        'actual_status' => $result['actual_status'],
                        'expected_reason' => $scenario['expected_reason'],
                        'actual_reason' => $result['actual_reason'],
                    ]);
                }
            }

            $io->section(sprintf('Keycloak authenticator failure flow (run_id=%s)', $runId));
            $io->writeln(sprintf(
                '  expose_infrastructure_failure_status=%s',
                $this->exposeInfrastructureFailureStatus ? '1' : '0',
            ));
            $io->table(
                ['scenario', 'expected status', 'actual status', 'expected reason', 'actual reason', 'OK/FAIL'],
                $rows,
            );

            if ($failed > 0) {
                $io->error(sprintf(
                    'Authenticator failure flow finished with failures: passed=%d, failed=%d.',
                    count($scenarios) - $failed,
                    $failed,
                ));

                return Command::FAILURE;
            }

            $io->success(sprintf(
                'Authenticator failure flow passed: scenarios=%d.',
                count($scenarios),
            ));

            return Command::SUCCESS;
        } catch (Throwable $exception) {
            $this->logger->error('Keycloak authenticator failure flow crashed.', [
                'run_id' => $runId,
                'message' => $exception->getMessage(),
                'exception' => $exception,
            ]);

            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }

    /**
     * @return list<array{
     *     name: string,
     *     token: string,
     *     service: KeycloakJwtAcceptanceServiceInterface,
     *     expected_status: int,
     *     expected_reason: string
     * }>
     */
    private function buildScenarios(string $validJwt): array
    {
        return [
            [
                'name' => 'malformed token',
                'token' => 'not-a-jwt',
                'service' => $this->createVerificationService(static fn (string $_): bool => false),
                'expected_status' => $this->expectedStatus(Response::HTTP_UNAUTHORIZED),
                'expected_reason' => FailureReason::MalformedToken->value,
            ],
            [
                'name' => 'verifyJwt returns false',
                'token' => $validJwt,
                'service' => $this->createVerificationService(static fn (string $_): bool => false),
                'expected_status' => $this->expectedStatus(Response::HTTP_UNAUTHORIZED),
                'expected_reason' => FailureReason::TokenValidationFailed->value,
            ],
            [
                'name' => 'KeycloakRateLimitException',
                'token' => $validJwt,
                'service' => $this->createVerificationService(
                    fn (string $_): bool => throw new KeycloakRateLimitException(
                        $this->buildKeycloakErrorContext(
                            statusCode: Response::HTTP_TOO_MANY_REQUESTS,
                            keycloakError: 'temporarily_unavailable',
                            keycloakErrorDescription: 'Rate limit exceeded.',
                            correlationIdSuffix: 'rate-limited',
                        ),
                    ),
                ),
                'expected_status' => $this->expectedStatus(Response::HTTP_TOO_MANY_REQUESTS),
                'expected_reason' => FailureReason::KeycloakRateLimited->value,
            ],
            [
                'name' => 'KeycloakInvalidResponseException',
                'token' => $validJwt,
                'service' => $this->createVerificationService(
                    fn (string $_): bool => throw new KeycloakInvalidResponseException(
                        $this->buildKeycloakErrorContext(
                            statusCode: Response::HTTP_BAD_GATEWAY,
                            keycloakError: 'invalid_response',
                            keycloakErrorDescription: 'JWK payload could not be parsed.',
                            correlationIdSuffix: 'invalid-response',
                        ),
                    ),
                ),
                'expected_status' => $this->expectedStatus(Response::HTTP_BAD_GATEWAY),
                'expected_reason' => FailureReason::KeycloakInvalidResponse->value,
            ],
            [
                'name' => 'KeycloakServerException',
                'token' => $validJwt,
                'service' => $this->createVerificationService(
                    fn (string $_): bool => throw new KeycloakServerException(
                        $this->buildKeycloakErrorContext(
                            statusCode: Response::HTTP_SERVICE_UNAVAILABLE,
                            keycloakError: 'server_error',
                            keycloakErrorDescription: 'Keycloak is temporarily unavailable.',
                            correlationIdSuffix: 'server-error',
                        ),
                    ),
                ),
                'expected_status' => $this->expectedStatus(Response::HTTP_SERVICE_UNAVAILABLE),
                'expected_reason' => FailureReason::KeycloakUnavailable->value,
            ],
            [
                'name' => 'KeycloakTransportException',
                'token' => $validJwt,
                'service' => $this->createVerificationService(
                    fn (string $_): bool => throw new KeycloakTransportException(
                        $this->buildKeycloakErrorContext(
                            statusCode: Response::HTTP_SERVICE_UNAVAILABLE,
                            keycloakError: 'transport_error',
                            keycloakErrorDescription: 'Connection to Keycloak failed.',
                            correlationIdSuffix: 'transport-error',
                        ),
                    ),
                ),
                'expected_status' => $this->expectedStatus(Response::HTTP_SERVICE_UNAVAILABLE),
                'expected_reason' => FailureReason::KeycloakUnavailable->value,
            ],
            [
                'name' => 'KeycloakAuthenticationException',
                'token' => $validJwt,
                'service' => $this->createVerificationService(
                    fn (string $_): bool => throw new KeycloakAuthenticationException(
                        $this->buildKeycloakErrorContext(
                            statusCode: Response::HTTP_UNAUTHORIZED,
                            keycloakError: 'invalid_client',
                            keycloakErrorDescription: 'Client authentication failed.',
                            correlationIdSuffix: 'authentication-error',
                        ),
                    ),
                ),
                'expected_status' => $this->expectedStatus(Response::HTTP_UNAUTHORIZED),
                'expected_reason' => FailureReason::KeycloakAuthenticationFailed->value,
            ],
            [
                'name' => 'KeycloakAuthorizationException',
                'token' => $validJwt,
                'service' => $this->createVerificationService(
                    fn (string $_): bool => throw new KeycloakAuthorizationException(
                        $this->buildKeycloakErrorContext(
                            statusCode: Response::HTTP_FORBIDDEN,
                            keycloakError: 'insufficient_scope',
                            keycloakErrorDescription: 'The client is not allowed to read JWKS.',
                            correlationIdSuffix: 'authorization-error',
                        ),
                    ),
                ),
                'expected_status' => $this->expectedStatus(Response::HTTP_FORBIDDEN),
                'expected_reason' => FailureReason::KeycloakAuthorizationFailed->value,
            ],
            [
                'name' => 'generic KeycloakException',
                'token' => $validJwt,
                'service' => $this->createVerificationService(
                    fn (string $_): bool => throw new KeycloakException(
                        $this->buildKeycloakErrorContext(
                            statusCode: Response::HTTP_SERVICE_UNAVAILABLE,
                            keycloakError: 'unexpected_failure',
                            keycloakErrorDescription: 'Unexpected Keycloak failure.',
                            correlationIdSuffix: 'generic-error',
                        ),
                    ),
                ),
                'expected_status' => $this->expectedStatus(Response::HTTP_SERVICE_UNAVAILABLE),
                'expected_reason' => FailureReason::KeycloakUnavailable->value,
            ],
        ];
    }

    /**
     * @return array{actual_status: int|string, actual_reason: string, ok: bool}
     */
    private function runScenario(
        string $token,
        KeycloakJwtAcceptanceServiceInterface $verificationService,
        int $expectedStatus,
        string $expectedReason,
    ): array {
        $authenticator = new JwtRequestAuthenticator(
            jwtAcceptanceService: $verificationService,
            allowedIssuers: $this->allowedIssuers,
            allowedAudiences: $this->allowedAudiences,
            userEntityConfigs: $this->userEntityConfigs,
            callsignValuePrefixer: $this->callsignValuePrefixer,
            logger: null,
        );

        try {
            $authenticator->authenticate('Bearer ' . $token);

            return [
                'actual_status' => 'n/a',
                'actual_reason' => 'authenticate_succeeded_unexpectedly',
                'ok' => false,
            ];
        } catch (JwtAuthenticationFailure $failure) {
            // The answer the guard renders for the refusal.
            $response = GuardRefusal::fromFailure($failure, $this->exposeInfrastructureFailureStatus)->render();
            $payload = json_decode((string) $response->getContent(), true);
            $actualReason = is_array($payload) && isset($payload['reason']) && is_string($payload['reason'])
                ? $payload['reason']
                : 'missing_reason';
            $actualStatus = $response->getStatusCode();

            return [
                'actual_status' => $actualStatus,
                'actual_reason' => $actualReason,
                'ok' => $actualStatus === $expectedStatus && $actualReason === $expectedReason,
            ];
        } catch (Throwable $exception) {
            return [
                'actual_status' => 'n/a',
                'actual_reason' => 'unexpected_exception:' . $exception::class,
                'ok' => false,
            ];
        }
    }

    private function resolveFlowUserEntityConfig(): UserEntityConfig
    {
        foreach ($this->userEntityConfigs as $config) {
            if ($config->getClassName() === LocalUser::class) {
                return $config;
            }
        }

        if ($this->userEntityConfigs === []) {
            throw new \LogicException('No user entities are configured in config/keycloak.php.');
        }

        return $this->userEntityConfigs[0];
    }

    private function buildValidJwt(UserEntityConfig $config): string
    {
        $now = time();
        $identifier = Uuid::uuid4()->toString();
        $prefixedIdentifier = $this->callsignValuePrefixer->prefix($identifier);
        $issuer = $this->allowedIssuers[0];

        $payload = [
            'exp' => $now + 3600,
            'iat' => $now,
            'jti' => Uuid::uuid4()->toString(),
            'iss' => $issuer,
            'aud' => $this->allowedAudiences,
            'sub' => Uuid::uuid4()->toString(),
            'typ' => 'Bearer',
            'azp' => $this->clientId,
            'acr' => 1,
            'realm_access' => [
                'roles' => ['default-roles-' . basename((string) parse_url($issuer, PHP_URL_PATH)), 'offline_access'],
            ],
            'resource_access' => [
                'account' => [
                    'roles' => ['manage-account', 'view-profile'],
                ],
                $this->clientId => [
                    'roles' => ['read'],
                ],
            ],
            'scope' => 'openid profile email',
            'email_verified' => true,
            'preferred_username' => 'authenticator-failure-flow',
            'clientHost' => '127.0.0.1',
            'clientAddress' => '127.0.0.1',
            'client_id' => $this->clientId,
        ];

        foreach ($config->getUserIdentifierJwtClaimNames() as $claimName) {
            $payload[$claimName] = $prefixedIdentifier;
        }

        return $this->encodeJwtPart([
            'alg' => 'RS256',
            'typ' => 'JWT',
            'kid' => 'authenticator-failure-flow-key',
        ]) . '.'
            . $this->encodeJwtPart($payload)
            . '.signature';
    }

    private function expectedStatus(int $defaultStatus): int
    {
        return $this->exposeInfrastructureFailureStatus
            ? $defaultStatus
            : Response::HTTP_UNAUTHORIZED;
    }

    private function buildKeycloakErrorContext(
        int $statusCode,
        string $keycloakError,
        string $keycloakErrorDescription,
        string $correlationIdSuffix,
    ): KeycloakErrorContext {
        return new KeycloakErrorContext(
            method: 'GET',
            uri: rtrim($this->baseUrl, '/')
                . '/realms/' . $this->clientRealm
                . '/protocol/openid-connect/certs',
            statusCode: $statusCode,
            responseBody: null,
            keycloakError: $keycloakError,
            keycloakErrorDescription: $keycloakErrorDescription,
            correlationId: 'authenticator-failure-flow-' . $correlationIdSuffix,
        );
    }

    private function createVerificationService(callable $handler): KeycloakJwtAcceptanceServiceInterface
    {
        return new class(Closure::fromCallable($handler)) implements KeycloakJwtAcceptanceServiceInterface
        {
            public function __construct(
                private readonly Closure $handler,
            ) {
            }

            public function verifyJwt(string $jwt, array $allowedIssuers, array $allowedAudiences): bool
            {
                return ($this->handler)($jwt);
            }
        };
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function encodeJwtPart(array $payload): string
    {
        return rtrim(
            strtr((string) base64_encode((string) json_encode($payload, JSON_THROW_ON_ERROR)), '+/', '-_'),
            '=',
        );
    }
}
