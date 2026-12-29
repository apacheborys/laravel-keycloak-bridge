<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge;

use Illuminate\Contracts\Cache\Repository;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\Psr16Adapter;

/**
 * The Laravel cache store the bridge uses, as the PSR-6 pool the client and the core take (TDD-005 §4.5.6):
 * signing keys, the realm list, event ids and the catch-up cursor. Laravel's stores are PSR-16; symfony/cache's
 * Psr16Adapter (the component alone, not the framework) bridges them.
 */
final readonly class KeycloakCache
{
    /** Stores that keep nothing between processes: every request then fetches the keys again. */
    private const array UNSHARED_DRIVERS = ['array', 'null'];

    private CacheItemPoolInterface $pool;

    public function __construct(private string $storeName, private string $driver, Repository $store)
    {
        $this->pool = new Psr16Adapter($store, 'keycloak');
    }

    public function pool(): CacheItemPoolInterface
    {
        return $this->pool;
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
