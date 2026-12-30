<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Events;

use Apacheborys\KeycloakBridgeCore\Events\JobLeaseInterface;
use Apacheborys\KeycloakBridgeCore\Events\JobLockInterface;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Override;

/**
 * The core's job lock on a Laravel cache lock (keycloak-cluster TDD-007 §4.1): the bridge's store when it supports
 * locks. A Laravel lock keeps an owner token, so the lease releases only itself.
 */
final readonly class LaravelJobLock implements JobLockInterface
{
    public function __construct(private LockProvider $store) {}

    #[Override]
    public function acquire(string $name, int $ttlSeconds): ?JobLeaseInterface
    {
        $lock = $this->store->lock($name, $ttlSeconds);

        return $lock->get() === false ? null : new readonly class ($lock) implements JobLeaseInterface {
            public function __construct(private Lock $lock) {}

            #[Override]
            public function release(): void
            {
                $this->lock->release();
            }
        };
    }
}
