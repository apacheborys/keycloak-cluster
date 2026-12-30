<?php

declare(strict_types=1);

// Published by `php artisan vendor:publish --tag=keycloak-config`. env() is read only here, so `config:cache` works.
return [
    'base_url' => env('KEYCLOAK_BASE_URL'),
    'client_realm' => env('KEYCLOAK_CLIENT_REALM'),
    'client_id' => env('KEYCLOAK_CLIENT_ID'),
    'client_secret' => env('KEYCLOAK_CLIENT_SECRET'),
    // Prefixes mapped attribute values and role names in Keycloak (`laravel.42`). Unique per application.
    'callsign' => env('KEYCLOAK_CALLSIGN', 'laravel'),

    // A store shared by all workers (redis, memcached, database). null: the default store.
    'cache_store' => env('KEYCLOAK_CACHE_STORE'),
    'realm_list_ttl' => 3600,

    // Seconds, for the Guzzle client the bridge builds. Bind Psr\Http\Client\ClientInterface to use your own.
    'http' => [
        'timeout' => 10,
        'connect_timeout' => 5,
    ],

    // Signing-key cache for JWT verification, in seconds unless noted (keycloak-php-client SigningKeyCachePolicy).
    'signing_keys' => [
        'ttl' => 600,
        'refresh_interval' => 30,
        'stale_grace' => 3600,
        'discovery_ttl' => 3600,
        'refresh_ahead_ratio' => 0.2,
        'cold_start_wait_ms' => 1000,
    ],

    'security' => [
        'allowed_issuers' => [env('KEYCLOAK_TOKEN_ISSUER')],
        'allowed_audiences' => [env('KEYCLOAK_AUDIENCE')],
        // false: every failure answers 401, so clients cannot tell that Keycloak is down.
        'expose_infrastructure_failure_status' => true,
        // 'token': a KeycloakTokenUser built from the token, no database read.
        // 'provider': the guard's user provider loads the local user by the token's identifier.
        'user' => 'token',
    ],

    'user_entities' => [
        // The identifier stays optional (ADR 0003), as in the Symfony apps.
        App\Models\User::class => [
            'realm' => env('KEYCLOAK_USER_REALM'),
            'attributes_map' => [['property' => 'id', 'required' => false]],
        ],
        // The flow commands' users (TASK-074), as the Symfony app's: an in-memory user with role creation, and a
        // fixture user with a custom mapper.
        App\Keycloak\LocalUser::class => [
            'realm' => env('KEYCLOAK_USER_REALM'),
            'attributes_map' => [['property' => 'id', 'required' => false]],
            'role' => ['allow_creation' => true],
        ],
        App\Keycloak\FixtureUser::class => [
            'realm' => env('KEYCLOAK_MAPPER_REALM'),
            'attributes_map' => [['property' => 'id', 'required' => false]],
            'mapper' => App\Keycloak\Mapper\FixtureUserMapper::class,
        ],
    ],

    'events' => [
        'enabled' => (bool) env('KEYCLOAK_EVENTS_ENABLED', false),
        'path' => '/keycloak/events',
        // HMAC secrets of the webhook; several during a rotation. At least one when enabled.
        'secrets' => array_values(array_filter([env('KEYCLOAK_EVENTS_SECRET')])),
        'tolerance' => 300,
        'dedupe_ttl' => 345600, // seconds an event id is remembered (the core's default, four days)
        // Seconds a catch-up or reconcile run holds its cache lock at most (TDD-007). A run killed mid-way (a stopped
        // container) leaves the lock until then; the stand's runs take a second, so it uses a minute.
        'lock_ttl' => (int) env('KEYCLOAK_EVENTS_LOCK_TTL', 900),
        'catch_up' => [
            'enabled' => (bool) env('KEYCLOAK_EVENTS_CATCH_UP_ENABLED', false),
            'realm' => null, // null: client_realm
            'client_id' => env('KEYCLOAK_EVENTS_CLIENT_ID'),
            'client_secret' => env('KEYCLOAK_EVENTS_CLIENT_SECRET'),
            'overlap_ms' => 60000, // each run re-reads this much before the cursor (the client's default)
        ],
        'reconcile' => [
            'realm' => null, // null: client_realm
        ],
    ],
];
