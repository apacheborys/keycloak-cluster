<?php

declare(strict_types=1);

use App\Console\Commands;
use App\Stand;

// The other apps' stand commands (TASK-074, TASK-079); the bridge adds its own keycloak:* commands.
return [
    'keycloak:authenticator-failure:flow' => Commands\KeycloakAuthenticatorFailureFlowCommand::class,
    'keycloak:create-user-with-hashed-password' => Commands\KeycloakCreateUserWithHashedPasswordCommand::class,
    'keycloak:create-user-with-plain-password' => Commands\KeycloakCreateUserWithPlainPasswordCommand::class,
    'keycloak:custom-mapper:flow' => Commands\KeycloakCustomMapperFlowCommand::class,
    'keycloak:events:consume-pubsub' => Commands\KeycloakEventsConsumePubSubCommand::class,
    'keycloak:events:consume-sqs' => Commands\KeycloakEventsConsumeSqsCommand::class,
    'keycloak:events:flow' => Commands\KeycloakEventsFlowCommand::class,
    'keycloak:events:copies' => Commands\KeycloakEventsCopiesCommand::class,
    'keycloak:events:hold-lock' => Commands\KeycloakEventsHoldLockCommand::class,
    'keycloak:events:webhook-check' => Commands\KeycloakEventsWebhookCheckCommand::class,
    'keycloak:functional-suite' => Commands\KeycloakRunFunctionalSuiteCommand::class,
    'keycloak:identifier-attribute:check' => Commands\KeycloakIdentifierAttributeCheckCommand::class,
    'keycloak:jwt-authorization:flow' => Commands\KeycloakJwtAuthorizationFlowCommand::class,
    'keycloak:jwt-policy:demo' => Commands\JwtPolicyDemoCommand::class,
    'keycloak:local-id-fallback:flow' => Commands\KeycloakLocalIdFallbackFlowCommand::class,
    'keycloak:pool' => Commands\KeycloakPoolCommand::class,
    'keycloak:password-export:flow' => Commands\KeycloakPasswordExportFlowCommand::class,
    'keycloak:role-management:flow' => Commands\KeycloakRoleManagementFlowCommand::class,
    'keycloak:signing-keys:load-run' => Commands\KeycloakSigningKeysLoadRunCommand::class,
    'stand:schema' => Stand\SchemaCommand::class,
    'stand:user' => Stand\UserCommand::class,
    'stand:user:show' => Stand\UserShowCommand::class,
    'stand:reset' => Stand\ResetCommand::class,
];
