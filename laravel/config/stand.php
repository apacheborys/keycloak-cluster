<?php

declare(strict_types=1);

// The stand's own settings for the flow commands (TASK-074), the Symfony app's KEYCLOAK_BRIDGE_* values.
return [
    'user_realm' => env('KEYCLOAK_USER_REALM'),
    // The custom-mapper realm and its client (the Symfony app's FixtureUser).
    'mapper' => [
        'realm' => env('KEYCLOAK_MAPPER_REALM'),
        'client_id' => env('KEYCLOAK_MAPPER_CLIENT_ID'),
        'client_secret' => env('KEYCLOAK_MAPPER_CLIENT_SECRET'),
        'scope' => env('KEYCLOAK_MAPPER_SCOPE', 'openid profile email roles'),
        'role_prefix' => env('KEYCLOAK_MAPPER_ROLE_PREFIX', ''),
        'role_suffix' => env('KEYCLOAK_MAPPER_ROLE_SUFFIX', ''),
    ],
    // This app's own URL inside its container, for the flows that call its routes.
    'self_url' => env('STAND_SELF_URL', 'http://localhost:8000'),
    'events' => [
        'sqs_endpoint' => env('KEYCLOAK_EVENTS_SQS_ENDPOINT'),
        'sqs_queue_url' => env('KEYCLOAK_EVENTS_SQS_QUEUE_URL'),
        'sqs_region' => env('KEYCLOAK_EVENTS_SQS_REGION', 'eu-west-1'),
        'sqs_access_key_id' => env('KEYCLOAK_EVENTS_SQS_ACCESS_KEY_ID'),
        'sqs_secret_access_key' => env('KEYCLOAK_EVENTS_SQS_SECRET_ACCESS_KEY'),
        'pubsub_endpoint' => env('KEYCLOAK_EVENTS_PUBSUB_ENDPOINT'),
        'pubsub_subscription' => env('KEYCLOAK_EVENTS_PUBSUB_SUBSCRIPTION'),
    ],
];
