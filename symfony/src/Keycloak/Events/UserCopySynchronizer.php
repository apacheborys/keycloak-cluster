<?php

declare(strict_types=1);

namespace App\Keycloak\Events;

use Apacheborys\KeycloakPhpClient\DTO\Request\User\GetUserByIdDto;
use Apacheborys\KeycloakPhpClient\Event\KeycloakEvent;
use Apacheborys\KeycloakPhpClient\Event\UnknownKeycloakEvent;
use Apacheborys\KeycloakPhpClient\Event\UserCreated;
use Apacheborys\KeycloakPhpClient\Event\UserDeleted;
use Apacheborys\KeycloakPhpClient\Event\UserEmailChanged;
use Apacheborys\KeycloakPhpClient\Event\UserEmailVerified;
use Apacheborys\KeycloakPhpClient\Event\UserGroupsChanged;
use Apacheborys\KeycloakPhpClient\Event\UserLocked;
use Apacheborys\KeycloakPhpClient\Event\UserPasswordChanged;
use Apacheborys\KeycloakPhpClient\Event\UserRolesChanged;
use Apacheborys\KeycloakPhpClient\Event\UserUpdated;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakNotFoundException;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\KeycloakUserMissing;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\KeycloakUserReconciled;
use Ramsey\Uuid\Uuid;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Keeps the local copy in step with Keycloak (TASK-063). An event says that a user changed, not how: the listener
 * reads the user from Keycloak and stores what it finds. That makes it safe to receive an event twice or out of
 * order, and a user Keycloak no longer has is marked deleted whatever the event was.
 */
#[AsEventListener(event: UserCreated::class, method: 'onEvent')]
#[AsEventListener(event: UserUpdated::class, method: 'onEvent')]
#[AsEventListener(event: UserEmailChanged::class, method: 'onEvent')]
#[AsEventListener(event: UserEmailVerified::class, method: 'onEvent')]
#[AsEventListener(event: UserPasswordChanged::class, method: 'onEvent')]
#[AsEventListener(event: UserRolesChanged::class, method: 'onEvent')]
#[AsEventListener(event: UserGroupsChanged::class, method: 'onEvent')]
#[AsEventListener(event: UserLocked::class, method: 'onEvent')]
#[AsEventListener(event: UserDeleted::class, method: 'onEvent')]
#[AsEventListener(event: UnknownKeycloakEvent::class, method: 'onEvent')]
#[AsEventListener(event: KeycloakUserReconciled::class, method: 'onReconciled')]
#[AsEventListener(event: KeycloakUserMissing::class, method: 'onMissing')]
final readonly class UserCopySynchronizer
{
    public function __construct(private KeycloakHttpClientInterface $keycloak, private UserCopyStore $store) {}

    public function onEvent(KeycloakEvent $event): void
    {
        $this->store->recordEvent($event);
        $userId = $event->getUserId();
        if ($userId === null || !Uuid::isValid($userId)) {
            return;
        }

        if ($event instanceof UserDeleted) {
            $this->store->markDeleted($event->getRealm(), $userId, $event->getType());

            return;
        }

        try {
            $user = $this->keycloak->getUserById(new GetUserByIdDto($event->getRealm(), Uuid::fromString($userId)));
        } catch (KeycloakNotFoundException) {
            $this->store->markDeleted($event->getRealm(), $userId, $event->getType());

            return;
        }

        $this->store->save($event->getRealm(), $user, $event->getType());
    }

    public function onReconciled(KeycloakUserReconciled $event): void
    {
        $this->store->save($event->getRealm(), $event->getUser(), 'reconcile');
    }

    public function onMissing(KeycloakUserMissing $event): void
    {
        $this->store->markDeleted($event->getRealm(), $event->getUserId(), 'reconcile');
    }
}
