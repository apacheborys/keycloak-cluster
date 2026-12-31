<?php

declare(strict_types=1);

use Apacheborys\KeycloakBridgeCore\Events\LocalUserIteratorInterface;
use Apacheborys\Yii3KeycloakBridge\Export\ExportableUserSourceInterface;
use Apacheborys\Yii3KeycloakBridge\Settings;
use App\Environment;
use App\Keycloak\Events\LocalUserCopyIds;
use App\User\UserSource;
use AsyncAws\Sqs\SqsClient;
use GuzzleHttp\Client as GuzzleClient;
use Psr\SimpleCache\CacheInterface;
use Yiisoft\Aliases\Aliases;
use Yiisoft\Cache\File\FileCache;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Pgsql\Connection;
use Yiisoft\Db\Pgsql\Driver;
use Yiisoft\Mutex\File\FileMutexFactory;
use Yiisoft\Mutex\MutexFactoryInterface;

/*
 * The stand app's services (TASK-079): what the Laravel app's AppServiceProvider and #[Config] attributes give.
 */

/** @var array<string, mixed> $params */
/** @var array<string, mixed> $bridge */
$bridge = $params[Settings::PARAMS];
/** @var array<string, mixed> $stand */
$stand = $params['stand'];

return [
    // Shared by the web and console processes, so the signing keys, event ids and catch-up cursor are too.
    CacheInterface::class => static fn(Aliases $aliases): CacheInterface => new FileCache(
        $aliases->get('@runtime/cache'),
    ),
    // The catch-up and reconcile runs' lock (TDD-007): files in runtime/, shared by the app and yii3-scheduler.
    MutexFactoryInterface::class => static fn(Aliases $aliases): MutexFactoryInterface => new FileMutexFactory(
        $aliases->get('@runtime/mutex'),
    ),
    ConnectionInterface::class => static fn(CacheInterface $cache): ConnectionInterface => new Connection(
        new Driver($stand['db']['dsn'], $stand['db']['username'], $stand['db']['password']),
        new SchemaCache($cache),
    ),
    // The flows' own calls to the app and to Keycloak, with the bridge's timeouts.
    GuzzleClient::class => static fn(): GuzzleClient => new GuzzleClient(['timeout' => 10, 'connect_timeout' => 5]),

    ExportableUserSourceInterface::class => UserSource::class,
    // The reconcile's local users are the copies the events keep (the Symfony app's local_user_iterator).
    LocalUserIteratorInterface::class => LocalUserCopyIds::class,

    // The demo's SQS consumer, against ElasticMQ in docker-compose.events.yml.
    SqsClient::class => static fn(): SqsClient => new SqsClient([
        'endpoint' => $stand['events']['sqs_endpoint'],
        'region' => $stand['events']['sqs_region'],
        'accessKeyId' => $stand['events']['sqs_access_key_id'],
        'accessKeySecret' => $stand['events']['sqs_secret_access_key'],
    ]),

    // The settings the Laravel app passes with #[Config].
    \App\Api\KeycloakJwtDebugController::class => ['__construct()' => [
        'allowedIssuers' => $bridge['security']['allowed_issuers'],
        'allowedAudiences' => $bridge['security']['allowed_audiences'],
    ]],
    \App\Console\Commands\JwtPolicyDemoCommand::class => ['__construct()' => [
        'configuredIssuers' => $bridge['security']['allowed_issuers'],
        'configuredAudiences' => $bridge['security']['allowed_audiences'],
        'exposeInfrastructureFailureStatus' => $bridge['security']['expose_infrastructure_failure_status'],
    ]],
    \App\Console\Commands\KeycloakAuthenticatorFailureFlowCommand::class => ['__construct()' => [
        'baseUrl' => $bridge['base_url'],
        'clientRealm' => $bridge['client_realm'],
        'clientId' => $bridge['client_id'],
        'allowedIssuers' => $bridge['security']['allowed_issuers'],
        'allowedAudiences' => $bridge['security']['allowed_audiences'],
        'exposeInfrastructureFailureStatus' => $bridge['security']['expose_infrastructure_failure_status'],
    ]],
    \App\Console\Commands\KeycloakCustomMapperFlowCommand::class => ['__construct()' => [
        'mapperRealm' => $stand['mapper']['realm'],
        'mapperClientId' => $stand['mapper']['client_id'],
        'mapperClientSecret' => $stand['mapper']['client_secret'],
        'callsign' => $bridge['callsign'],
        'mapperRolePrefix' => $stand['mapper']['role_prefix'],
        'mapperRoleSuffix' => $stand['mapper']['role_suffix'],
    ]],
    \App\Console\Commands\KeycloakEventsFlowCommand::class => ['__construct()' => [
        'realm' => $stand['user_realm'],
    ]],
    \App\Console\Commands\KeycloakPoolCommand::class => ['__construct()' => [
        'realm' => $stand['user_realm'],
        'clientId' => $bridge['client_id'],
    ]],
    \App\Console\Commands\KeycloakEventsCopiesCommand::class => ['__construct()' => [
        'realm' => $stand['user_realm'],
    ]],
    \App\Console\Commands\KeycloakEventsHoldLockCommand::class => ['__construct()' => [
        'realm' => $stand['user_realm'],
    ]],
    \App\Console\Commands\KeycloakEventsWebhookCheckCommand::class => ['__construct()' => [
        'secrets' => $bridge['events']['secrets'],
        'path' => $bridge['events']['path'],
        'realm' => $stand['user_realm'],
        'selfUrl' => $stand['self_url'],
    ]],
    \App\Console\Commands\KeycloakJwtAuthorizationFlowCommand::class => ['__construct()' => [
        'refreshRealm' => $bridge['client_realm'],
        'refreshClientId' => $bridge['client_id'],
        'refreshClientSecret' => $bridge['client_secret'],
    ]],
    \App\Console\Commands\KeycloakSigningKeysLoadRunCommand::class => ['__construct()' => [
        'allowedIssuers' => $bridge['security']['allowed_issuers'],
        'allowedAudiences' => $bridge['security']['allowed_audiences'],
        'baseUrl' => $bridge['base_url'],
        'clientRealm' => $bridge['client_realm'],
        'clientId' => $bridge['client_id'],
        'clientSecret' => $bridge['client_secret'],
        'environment' => Environment::appEnv(),
    ]],
    \App\Keycloak\Events\PubSubEventConsumer::class => ['__construct()' => [
        'endpoint' => $stand['events']['pubsub_endpoint'],
        'subscription' => $stand['events']['pubsub_subscription'],
    ]],
    \App\Keycloak\Events\SqsEventConsumer::class => ['__construct()' => [
        'queueUrl' => $stand['events']['sqs_queue_url'],
    ]],
    \App\Keycloak\IdentifierAttributeCheckService::class => ['__construct()' => [
        'baseUrl' => $bridge['base_url'],
        'clientRealm' => $bridge['client_realm'],
        'clientId' => $bridge['client_id'],
        'clientSecret' => $bridge['client_secret'],
        'realm' => $stand['user_realm'],
    ]],
    \App\Keycloak\KeycloakFunctionalFlowService::class => ['__construct()' => [
        'clientRealm' => $bridge['client_realm'],
        'clientId' => $bridge['client_id'],
        'clientSecret' => $bridge['client_secret'],
    ]],
    \App\Keycloak\KeycloakLocalIdFallbackFlowService::class => ['__construct()' => [
        'mapperRealm' => $stand['mapper']['realm'],
        'mapperClientId' => $stand['mapper']['client_id'],
        'mapperClientSecret' => $stand['mapper']['client_secret'],
    ]],
    \App\Keycloak\KeycloakRoleManagementFlowService::class => ['__construct()' => [
        'callsign' => $bridge['callsign'],
        'userRealm' => $stand['user_realm'],
    ]],
    \App\Keycloak\Mapper\FixtureUserMapper::class => ['__construct()' => [
        'realm' => $stand['mapper']['realm'],
        'clientId' => $stand['mapper']['client_id'],
        'clientSecret' => $stand['mapper']['client_secret'],
        'rolePrefix' => $stand['mapper']['role_prefix'],
        'roleSuffix' => $stand['mapper']['role_suffix'],
    ]],
];
