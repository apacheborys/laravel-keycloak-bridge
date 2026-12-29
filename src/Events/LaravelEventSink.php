<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Events;

use Apacheborys\KeycloakBridgeCore\Events\EventSinkInterface;
use Illuminate\Contracts\Events\Dispatcher;
use Override;

/**
 * Sends each Keycloak event (the client's UserCreated, UserUpdated, …, and the core's KeycloakUserReconciled and
 * KeycloakUserMissing) to Laravel's event dispatcher, which is not PSR-14 (TDD-005 §4.5.5). Listeners are
 * ordinary Laravel listeners and can be queued. A listener that throws leaves the event undelivered: the core then
 * does not remember its id, and the next delivery dispatches it again.
 */
final readonly class LaravelEventSink implements EventSinkInterface
{
    public function __construct(private Dispatcher $events) {}

    #[Override]
    public function dispatch(object $event): void
    {
        $this->events->dispatch($event);
    }
}
