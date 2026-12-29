<?php

namespace App\Listeners;

use Apacheborys\KeycloakBridgeCore\Events\KeycloakUserMissing;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakUserReconciled;
use Apacheborys\KeycloakPhpClient\Event\KeycloakEvent;
use Illuminate\Support\Facades\DB;

/**
 * Records every Keycloak event the app receives, so the stand's test can see which arrived (TASK-073).
 */
class RecordKeycloakEvent
{
    public function handle(KeycloakEvent|KeycloakUserReconciled|KeycloakUserMissing $event): void
    {
        DB::table('keycloak_received_events')->insert([
            'event' => $event instanceof KeycloakEvent ? $event->getType() : class_basename($event),
            'event_id' => $event instanceof KeycloakEvent ? $event->getId() : null,
            'keycloak_user_id' => match (true) {
                $event instanceof KeycloakUserReconciled => $event->getUser()->getKeycloakId(),
                default => $event->getUserId(),
            },
        ]);
    }
}
