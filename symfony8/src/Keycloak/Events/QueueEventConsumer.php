<?php

declare(strict_types=1);

namespace App\Keycloak\Events;

/**
 * One poll of a queue or subscription the event delivery extension fills (TASK-064, TASK-065): each body goes to
 * the bundle's KeycloakEventHandler, and the message is removed after it was handled.
 */
interface QueueEventConsumer
{
    /** For messages: "SQS", "Pub/Sub". */
    public function name(): string;

    /**
     * @return array{received: int, dispatched: int, duplicates: int, refused: int, contract: list<string>}
     */
    public function consumeOnce(int $waitSeconds = 1): array;
}
