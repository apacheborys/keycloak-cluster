<?php

declare(strict_types=1);

namespace App\Scheduler;

use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * The scheduled catch-up (TDD-007 §4.5): keycloak:events:catch-up every CATCH_UP_INTERVAL seconds, consumed by the
 * symfony-scheduler container (`messenger:consume scheduler_keycloak`). The bundle's lock keeps it apart from a run
 * started by hand. The stand leaves the reconcile out: its flows check that path by hand.
 */
#[AsSchedule('keycloak')]
final readonly class KeycloakSchedule implements ScheduleProviderInterface
{
    public function __construct(
        #[Autowire(env: 'int:CATCH_UP_INTERVAL')]
        private int $interval,
    ) {
    }

    public function getSchedule(): Schedule
    {
        return new Schedule()->add(RecurringMessage::every(
            $this->interval,
            // A failed run is recorded by the bundle (keycloak:events:status); the next one tries again.
            new RunCommandMessage('keycloak:events:catch-up', throwOnFailure: false),
        ));
    }
}
