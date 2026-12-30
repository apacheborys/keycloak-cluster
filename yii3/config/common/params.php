<?php

declare(strict_types=1);

use Apacheborys\Yii3KeycloakBridge\Settings;

$env = static fn(string $name, ?string $default = null): ?string => ($value = getenv($name)) === false || $value === ''
    ? $default
    : $value;

return [
    'application' => require __DIR__ . '/application.php',

    'yiisoft/aliases' => [
        'aliases' => require __DIR__ . '/aliases.php',
    ],

    // yii3-keycloak-bridge (TASK-078); the keys and values of the Laravel app's config/keycloak.php.
    Settings::PARAMS => [
        'base_url' => $env('KEYCLOAK_BASE_URL'),
        'client_realm' => $env('KEYCLOAK_CLIENT_REALM'),
        'client_id' => $env('KEYCLOAK_CLIENT_ID'),
        'client_secret' => $env('KEYCLOAK_CLIENT_SECRET'),
        // Prefixes mapped attribute values and role names in Keycloak (`yii3.42`). Unique per application.
        'callsign' => $env('KEYCLOAK_CALLSIGN', 'yii3'),
        'security' => [
            'allowed_issuers' => [$env('KEYCLOAK_TOKEN_ISSUER')],
            'allowed_audiences' => [$env('KEYCLOAK_AUDIENCE')],
            // 'token': a KeycloakIdentity from the token, as the Symfony app's KeycloakJwtUser.
            'user' => 'token',
        ],
        'user_entities' => [
            // The identifier stays optional (ADR 0003), as in the Symfony and Laravel apps.
            App\User\User::class => [
                'realm' => $env('KEYCLOAK_USER_REALM'),
                'attributes_map' => [['property' => 'id', 'required' => false]],
            ],
            // The flow commands' users (TASK-074), as the other apps'.
            App\Keycloak\LocalUser::class => [
                'realm' => $env('KEYCLOAK_USER_REALM'),
                'attributes_map' => [['property' => 'id', 'required' => false]],
                'role' => ['allow_creation' => true],
            ],
            App\Keycloak\FixtureUser::class => [
                'realm' => $env('KEYCLOAK_MAPPER_REALM'),
                'attributes_map' => [['property' => 'id', 'required' => false]],
                'mapper' => App\Keycloak\Mapper\FixtureUserMapper::class,
            ],
        ],
        'events' => [
            'enabled' => $env('KEYCLOAK_EVENTS_ENABLED') === '1',
            'secrets' => array_values(array_filter([$env('KEYCLOAK_EVENTS_SECRET')])),
            'catch_up' => [
                'enabled' => $env('KEYCLOAK_EVENTS_CATCH_UP_ENABLED') === '1',
                'client_id' => $env('KEYCLOAK_EVENTS_CLIENT_ID'),
                'client_secret' => $env('KEYCLOAK_EVENTS_CLIENT_SECRET'),
            ],
        ],
    ],

    // The stand's own settings for the flow commands, as the Laravel app's config/stand.php.
    'stand' => [
        'db' => [
            'dsn' => sprintf(
                'pgsql:host=%s;port=%s;dbname=%s',
                $env('DB_HOST', 'postgres'),
                $env('DB_PORT', '5432'),
                $env('DB_DATABASE', 'yii3'),
            ),
            'username' => $env('DB_USERNAME'),
            'password' => $env('DB_PASSWORD'),
        ],
        'user_realm' => $env('KEYCLOAK_USER_REALM'),
        'mapper' => [
            'realm' => $env('KEYCLOAK_MAPPER_REALM'),
            'client_id' => $env('KEYCLOAK_MAPPER_CLIENT_ID'),
            'client_secret' => $env('KEYCLOAK_MAPPER_CLIENT_SECRET'),
            'scope' => $env('KEYCLOAK_MAPPER_SCOPE', 'openid profile email roles'),
            'role_prefix' => $env('KEYCLOAK_MAPPER_ROLE_PREFIX', ''),
            'role_suffix' => $env('KEYCLOAK_MAPPER_ROLE_SUFFIX', ''),
        ],
        // This app's own URL inside its container, for the flows that call its routes.
        'self_url' => $env('STAND_SELF_URL', 'http://localhost:8000'),
        'events' => [
            'sqs_endpoint' => $env('KEYCLOAK_EVENTS_SQS_ENDPOINT'),
            'sqs_queue_url' => $env('KEYCLOAK_EVENTS_SQS_QUEUE_URL'),
            'sqs_region' => $env('KEYCLOAK_EVENTS_SQS_REGION', 'eu-west-1'),
            'sqs_access_key_id' => $env('KEYCLOAK_EVENTS_SQS_ACCESS_KEY_ID'),
            'sqs_secret_access_key' => $env('KEYCLOAK_EVENTS_SQS_SECRET_ACCESS_KEY'),
            'pubsub_endpoint' => $env('KEYCLOAK_EVENTS_PUBSUB_ENDPOINT'),
            'pubsub_subscription' => $env('KEYCLOAK_EVENTS_PUBSUB_SUBSCRIPTION'),
        ],
    ],
];
