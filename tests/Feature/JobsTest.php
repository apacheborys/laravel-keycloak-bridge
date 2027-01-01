<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests\Feature;

use Apacheborys\KeycloakBridgeCore\Assembly\BridgeServices;
use Apacheborys\KeycloakBridgeCore\Config\BridgeConfig;
use Apacheborys\KeycloakBridgeCore\Events\JobLeaseInterface;
use Apacheborys\KeycloakBridgeCore\Events\JobLockInterface;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Events\JobStatusStoreInterface;
use Apacheborys\KeycloakPhpClient\Event\UserEmailVerified;
use Apacheborys\LaravelKeycloakBridge\Events\LaravelJobLock;
use Apacheborys\LaravelKeycloakBridge\KeycloakCache;
use Apacheborys\LaravelKeycloakBridge\Settings;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\LocklessStore;
use Apacheborys\LaravelKeycloakBridge\Tests\Support\FakeKeycloak;
use Apacheborys\LaravelKeycloakBridge\Tests\TestCase;
use DateTimeImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Override;
use Psr\Http\Message\ResponseInterface;

/**
 * The catch-up and the reconcile on a schedule (keycloak-cluster TDD-007): one run per realm under the store's lock,
 * the last run kept for keycloak:events:status.
 */
final class JobsTest extends TestCase
{
    private const string CATCH_UP_LOCK = 'keycloak_bridge.lock.catch-up.';

    /**
     * @param Application $app
     */
    #[Override]
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $config = $app->make(Repository::class);
        $config->set('keycloak.events.catch_up.enabled', true);
        $config->set('keycloak.events.catch_up.client_id', 'events-reader');
        $config->set('keycloak.events.catch_up.client_secret', 'events-reader-secret');
        $config->set('keycloak.events.lock_ttl', 120);
    }

    public function testACatchUpIsRecordedAndTheStatusSaysSo(): void
    {
        $this->storedEvents();
        $this->command('keycloak:events:status')
            ->expectsOutputToContain('catch-up, realm users: no successful run recorded.')
            ->expectsOutputToContain('STALE: no run succeeded within 30m.')
            ->assertExitCode(1);

        $this->command('keycloak:events:catch-up', ['--from-start' => true])
            ->doesntExpectOutputToContain('No lock is configured')
            ->assertExitCode(0);

        $this->command('keycloak:events:status')
            ->expectsOutputToContain('(dispatched 1, duplicates 0, pages 1).')
            ->expectsOutputToContain('OK: a run succeeded within 30m.')
            ->assertExitCode(0);
        $this->command('keycloak:events:status', ['--job' => 'reconcile'])
            ->expectsOutputToContain('reconcile, realm users: no successful run recorded.')
            ->assertExitCode(1);
        self::assertTrue($this->arrayLock(self::CATCH_UP_LOCK . hash('sha256', 'users'), 60)->get(), 'released');
    }

    public function testAFailedStartIsRecordedAsAFailure(): void
    {
        $this->command('keycloak:events:catch-up')->assertExitCode(1);

        $this->command('keycloak:events:status')
            ->expectsOutputToContain('Last failure ')
            ->expectsOutputToContain('NoStartingPoint: No cursor is stored for realm users.')
            ->assertExitCode(1);
    }

    public function testASecondRunWhileTheFirstHoldsTheLockIsSkipped(): void
    {
        Event::fake([UserEmailVerified::class]);
        $this->storedEvents();
        $lock = $this->arrayLock(self::CATCH_UP_LOCK . hash('sha256', 'users'), 60);
        self::assertTrue($lock->get());

        $this->command('keycloak:events:catch-up', ['--from-start' => true])
            ->expectsOutputToContain('Realm users: another run holds the lock; skipped.')
            ->doesntExpectOutputToContain('dispatched')
            ->assertExitCode(0);

        Event::assertNotDispatched(UserEmailVerified::class);
        self::assertSame([], $this->keycloak->requests, 'Keycloak was not asked');
        $lock->release();
    }

    public function testTheReconcileTakesItsOwnLockAndIsRecorded(): void
    {
        $this->keycloak->onJson('GET', '/admin/realms/users/users', []);
        $held = $this->arrayLock(self::CATCH_UP_LOCK . hash('sha256', 'users'), 60);
        self::assertTrue($held->get());

        $this->command('keycloak:events:reconcile')
            ->expectsOutputToContain('Realm users: 0 users reconciled')
            ->assertExitCode(0);
        $this->command('keycloak:events:status', ['--job' => 'reconcile', '--max-age' => '1h'])
            ->expectsOutputToContain('(reconciled 0, missing 0).')
            ->expectsOutputToContain('OK: a run succeeded within 1h.')
            ->assertExitCode(0);

        $busy = $this->arrayLock('keycloak_bridge.lock.reconcile.' . hash('sha256', 'users'), 60);
        self::assertTrue($busy->get());
        $this->command('keycloak:events:reconcile')
            ->expectsOutputToContain('Realm users: another run holds the lock; skipped.')
            ->assertExitCode(0);
    }

    public function testTheLockHasTheConfiguredTtl(): void
    {
        $store = new ArrayStore();
        $lease = new LaravelJobLock($store)->acquire('job', 120);

        self::assertInstanceOf(JobLeaseInterface::class, $lease);
        self::assertNull(new LaravelJobLock($store)->acquire('job', 120), 'held');
        $locks = (fn(): array => $this->locks)->call($store);
        self::assertIsArray($locks['job'] ?? null);
        self::assertEqualsWithDelta(time() + 120, $locks['job']['expiresAt']?->getTimestamp(), 2);

        $lease->release();
        self::assertNotNull(new LaravelJobLock($store)->acquire('job', 120), 'released');
    }

    public function testAStaleLeaseDoesNotReleaseTheNextLock(): void
    {
        $store = new ArrayStore();
        $stale = new LaravelJobLock($store)->acquire('job', 120);
        self::assertNotNull($stale);
        $store->restoreLock('job', 'unknown-owner')->forceRelease(); // the TTL expired
        self::assertNotNull(new LaravelJobLock($store)->acquire('job', 120)); // the next run

        $stale->release();

        self::assertNull(new LaravelJobLock($store)->acquire('job', 120), 'the next run keeps its lock');
    }

    public function testTheRunnerUsesTheLockTheAppBinds(): void
    {
        $lock = new class implements JobLockInterface {
            public int $calls = 0;

            #[Override]
            public function acquire(string $name, int $ttlSeconds): ?JobLeaseInterface
            {
                ++$this->calls;

                return null;
            }
        };
        $this->app?->instance(JobLockInterface::class, $lock);
        $this->keycloak->onJson('GET', '/admin/realms/users/users', []);

        $this->command('keycloak:events:reconcile')
            ->expectsOutputToContain('another run holds the lock')
            ->assertExitCode(0);
        self::assertSame(1, $lock->calls);
    }

    public function testWarnsWithoutALock(): void
    {
        $this->useLocklessStore();
        $this->keycloak->onJson('GET', '/admin/realms/users/users', []);
        $this->keycloak->onJson('GET', '/admin/realms/users/events', []);
        $this->keycloak->onJson('GET', '/admin/realms/users/admin-events', []);

        self::assertFalse($this->app?->make(JobRunner::class)->hasLock());
        $this->command('keycloak:events:reconcile')
            ->expectsOutputToContain('No lock is configured: overlapping runs of reconcile are not kept apart.')
            ->expectsOutputToContain('Realm users: 0 users reconciled')
            ->assertExitCode(0);
        $this->command('keycloak:events:catch-up', ['--since' => 'now'])
            ->expectsOutputToContain('No lock is configured: overlapping runs of catch-up are not kept apart.')
            ->assertExitCode(0);
        $this->command('keycloak:passwords:forward')
            ->expectsOutputToContain('No lock is configured: overlapping runs of password-forward are not kept apart.')
            ->expectsOutputToContain('sent 0')
            ->assertExitCode(0);
        $this->command('keycloak:users:migrate')
            ->expectsOutputToContain('No lock is configured: overlapping runs of migration are not kept apart.')
            ->expectsOutputToContain('  no users to migrate')
            ->assertExitCode(0);
        $this->keycloak->onJson('POST', '/realms/users/protocol/openid-connect/token', [
            'access_token' => 'token',
            'expires_in' => 300,
            'token_type' => 'Bearer',
        ]);
        $this->command('keycloak:check')
            ->expectsOutputToContain(
                'WARNING cache store "lockless" has no locks: No lock is configured: overlapping runs of '
                . 'keycloak:events:catch-up and keycloak:events:reconcile are not kept apart.',
            );
    }

    public function testTheStatusChecksItsOptions(): void
    {
        $this->command('keycloak:events:status', ['--job' => 'refresh'])
            ->expectsOutputToContain('--job must be catch-up or reconcile.')
            ->assertExitCode(2);
        $this->command('keycloak:events:status', ['--max-age' => 'soon'])
            ->expectsOutputToContain('--max-age: "soon" is not a duration such as 90s, 30m, 2h or 7d.')
            ->assertExitCode(2);
        $this->command('keycloak:events:status', ['--realm' => ''])
            ->expectsOutputToContain('--realm must be a name.')
            ->assertExitCode(2);
    }

    public function testTheStatusReadsTheRequestedRealmAndTheStoreTheAppGives(): void
    {
        $this->app?->make(JobStatusStoreInterface::class)
            ->recordSuccess('catch-up', 'other', new DateTimeImmutable('-5 minutes'), ['pages' => 3]);

        $this->command('keycloak:events:status', ['--realm' => 'other', '--max-age' => '600'])
            ->expectsOutputToContain('catch-up, realm other: last success ')
            ->expectsOutputToContain('(pages 3).')
            ->expectsOutputToContain('OK: a run succeeded within 600.')
            ->assertExitCode(0);
        $this->command('keycloak:events:status', ['--realm' => 'other', '--max-age' => '1m'])
            ->expectsOutputToContain('STALE: no run succeeded within 1m.')
            ->assertExitCode(1);
    }

    public function testTheStatusDefaultsToTheJobsOwnRealm(): void
    {
        $config = $this->app?->make(Repository::class);
        $config?->set('keycloak.events.catch_up.realm', 'events-realm');
        $config?->set('keycloak.events.reconcile.realm', 'users-realm');
        $this->app?->forgetInstance(Settings::class);
        $this->app?->forgetInstance(BridgeConfig::class);

        $this->command('keycloak:events:status')
            ->expectsOutputToContain('catch-up, realm events-realm:')
            ->assertExitCode(1);
        $this->command('keycloak:events:status', ['--job' => 'reconcile'])
            ->expectsOutputToContain('reconcile, realm users-realm:')
            ->assertExitCode(1);
    }

    public function testAKeycloakWithoutTheFeedIsRecordedAsAFailure(): void
    {
        // Newest first, as Keycloak 26.0 answers: the feed refuses it.
        $this->keycloak->onJson('GET', '/admin/realms/users/events', [
            ['id' => 'b', 'time' => 1_766_000_002_000, 'type' => 'VERIFY_EMAIL', 'userId' => 'u-1'],
            ['id' => 'a', 'time' => 1_766_000_001_000, 'type' => 'VERIFY_EMAIL', 'userId' => 'u-1'],
        ]);
        $this->keycloak->onJson('GET', '/admin/realms/users/admin-events', []);

        $this->command('keycloak:events:catch-up', ['--from-start' => true])
            ->expectsOutputToContain('does not support the stored event feed')
            ->expectsOutputToContain('Run keycloak:events:reconcile instead.')
            ->assertExitCode(1);
        $this->command('keycloak:events:status')
            ->expectsOutputToContain('EventFeedUnsupportedException')
            ->assertExitCode(1);
    }

    private function storedEvents(): void
    {
        $this->keycloak->on('GET', '/admin/realms/users/events', static fn(): ResponseInterface => FakeKeycloak::json([
            ['id' => 'stored-1', 'time' => 1_766_000_000_000, 'type' => 'VERIFY_EMAIL', 'userId' => 'u-9'],
        ]));
        $this->keycloak->onJson('GET', '/admin/realms/users/admin-events', []);
    }

    private function arrayLock(string $name, int $seconds): Lock
    {
        $store = Cache::store('array')->getStore();
        self::assertInstanceOf(LockProvider::class, $store);

        return $store->lock($name, $seconds);
    }

    private function useLocklessStore(): void
    {
        $this->app?->make(CacheManager::class)->extend(
            'lockless',
            fn(Application $app): CacheRepository => Cache::repository(new LocklessStore()),
        );
        $config = $this->app?->make(Repository::class);
        $config?->set('cache.stores.lockless', ['driver' => 'lockless']);
        $config?->set('keycloak.cache_store', 'lockless');
        foreach ([Settings::class, KeycloakCache::class, BridgeServices::class, JobRunner::class] as $id) {
            $this->app?->forgetInstance($id);
        }
    }
}
