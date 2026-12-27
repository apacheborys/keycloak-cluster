<?php

declare(strict_types=1);

namespace App\Keycloak\Events;

use Apacheborys\SymfonyKeycloakBridgeBundle\Event\LocalUserIteratorInterface;

/** The Keycloak ids of the local copies, for keycloak:events:reconcile to find users Keycloak no longer has. */
final readonly class LocalUserCopyIds implements LocalUserIteratorInterface
{
    public function __construct(private UserCopyStore $store) {}

    public function keycloakUserIds(string $realm): iterable
    {
        return $this->store->activeIds($realm);
    }
}
