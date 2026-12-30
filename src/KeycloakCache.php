<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge;

use Illuminate\Contracts\Cache\Repository;

/**
 * The Laravel cache store the bridge uses (TDD-005 §4.5.6): signing keys, the realm list, event ids and the catch-up
 * cursor. Laravel's stores are PSR-16, which the core takes as they are, behind the client's SimpleCachePool
 * (keycloak-cluster TASK-081).
 */
final readonly class KeycloakCache
{
    /** Stores that keep nothing between processes: every request then fetches the keys again. */
    private const array UNSHARED_DRIVERS = ['array', 'null'];

    public function __construct(private string $storeName, private string $driver, private Repository $store) {}

    public function store(): Repository
    {
        return $this->store;
    }

    public function storeName(): string
    {
        return $this->storeName;
    }

    public function isShared(): bool
    {
        return !in_array($this->driver, self::UNSHARED_DRIVERS, true);
    }
}
