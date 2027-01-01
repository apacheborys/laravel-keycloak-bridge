<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests\Feature;

use Apacheborys\KeycloakBridgeCore\Events\JobLeaseInterface;
use Apacheborys\KeycloakBridgeCore\Events\JobLockInterface;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Migration\DropLocalPasswordHash;
use Apacheborys\KeycloakBridgeCore\Migration\LegacyCredentialReport;
use Apacheborys\KeycloakBridgeCore\Migration\LocalPasswordHashesInterface;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationUserSourceInterface;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForward;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwarder;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordForwardStoreInterface;
use Apacheborys\KeycloakBridgeCore\Migration\PasswordSealer;
use Apacheborys\KeycloakBridgeCore\Migration\UserMigrator;
use Apacheborys\KeycloakPhpClient\Event\EventOrigin;
use Apacheborys\KeycloakPhpClient\Event\EventOriginKind;
use Apacheborys\KeycloakPhpClient\Event\UserPasswordChanged;
use Apacheborys\LaravelKeycloakBridge\Migration\DatabasePasswordForwardStore;
use Apacheborys\LaravelKeycloakBridge\Migration\EloquentLocalPasswordHashes;
use Apacheborys\LaravelKeycloakBridge\Migration\MigrationSettings;
use Apacheborys\LaravelKeycloakBridge\Settings;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\AdminUser;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\LegacyHashUser;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\PlainUser;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\User;
use Apacheborys\LaravelKeycloakBridge\Tests\Support\FakeKeycloak;
use Apacheborys\LaravelKeycloakBridge\Tests\TestCase;
use DateTimeImmutable;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Override;
use Psr\Http\Message\RequestInterface;
use Psr\Log\AbstractLogger;
use Stringable;

/**
 * The passwords the app changes reach Keycloak (keycloak-cluster ADR 0020, TDD-010 §4.4): sealed in the forward
 * table, sent by `keycloak:passwords:forward`; and a Keycloak password change empties the local hash.
 */
final class PasswordForwardTest extends TestCase
{
    private const string KEYCLOAK_ID = '00000000-0000-4000-8000-000000000001';

    private const string RESET = '/admin/realms/users/users/' . self::KEYCLOAK_ID . '/reset-password';

    public function testTheAppsChangeIsSealedInTheTableAndSent(): void
    {
        $user = self::user(['keycloak_id' => self::KEYCLOAK_ID]);
        $sent = [];
        $this->keycloak->on('PUT', self::RESET, static function (RequestInterface $request) use (&$sent): Response {
            $sent[] = (string) $request->getBody();

            return new Response(204);
        });

        $forwarder = $this->app?->make(PasswordForwarder::class);
        self::assertInstanceOf(PasswordForwarder::class, $forwarder);
        $forwarder->forward($user, 'first-new-password');
        $forwarder->forward($user, 'second-new-password');

        $rows = DB::table(MigrationSettings::DEFAULT_TABLE)->get();
        self::assertCount(1, $rows, 'the newer password replaces the older one');
        $row = (array) $rows[0];
        self::assertSame(self::KEYCLOAK_ID, $row['keycloak_id']);
        self::assertSame('users', $row['realm']);
        self::assertSame(0, self::integer($row['attempts']));
        self::assertStringNotContainsString('second-new-password', self::text($row['password']));
        self::assertSame('second-new-password', new PasswordSealer(self::appKey())->open(self::text($row['password'])));

        $this->command('keycloak:passwords:forward')
            ->expectsOutputToContain('sent 1, gone 0, rejected 0, retrying 0, given_up 0, superseded 0')
            ->assertExitCode(0);
        self::assertStringContainsString('"value":"second-new-password"', $sent[0] ?? '');
        self::assertSame(0, DB::table(MigrationSettings::DEFAULT_TABLE)->count());
    }

    public function testTheMigrationServicesAreShared(): void
    {
        foreach ([
            PasswordForwardStoreInterface::class,
            LocalPasswordHashesInterface::class,
            MigrationUserSourceInterface::class,
            PasswordForwarder::class,
            UserMigrator::class,
            LegacyCredentialReport::class,
            DropLocalPasswordHash::class,
        ] as $id) {
            self::assertSame($this->app?->make($id), $this->app?->make($id), $id);
        }
    }

    public function testAUserWithoutAKeycloakIdForwardsNothing(): void
    {
        $forwarder = $this->app?->make(PasswordForwarder::class);
        self::assertNull($forwarder?->forward(self::user(), 'new-password'));
        self::assertSame(0, DB::table(MigrationSettings::DEFAULT_TABLE)->count());
    }

    public function testARefusedPasswordFailsTheRun(): void
    {
        $this->store()->add(self::forward('f-1'));
        $this->keycloak->failWith('PUT', self::RESET, 403);

        $this->command('keycloak:passwords:forward', ['--limit' => '10'])
            ->expectsOutputToContain('rejected 1')
            ->assertExitCode(1);
        self::assertSame(0, DB::table(MigrationSettings::DEFAULT_TABLE)->count());
    }

    public function testAFailedSendIsKeptWithOneMoreAttempt(): void
    {
        $this->store()->add(self::forward('f-1'));
        $this->keycloak->failWith('PUT', self::RESET, 503);

        $this->command('keycloak:passwords:forward')->expectsOutputToContain('retrying 1')->assertExitCode(0);
        self::assertSame(1, self::integer(DB::table(MigrationSettings::DEFAULT_TABLE)->value('attempts')));
    }

    public function testAnotherRunHoldingTheLockSkips(): void
    {
        $this->app?->instance(JobLockInterface::class, new class implements JobLockInterface {
            #[Override]
            public function acquire(string $name, int $ttlSeconds): ?JobLeaseInterface
            {
                return null;
            }
        });
        $this->app?->forgetInstance(JobRunner::class);

        $this->command('keycloak:passwords:forward')
            ->expectsOutputToContain('Another run holds the lock; skipped.')
            ->doesntExpectOutputToContain('sent 0')
            ->doesntExpectOutputToContain('No lock is configured')
            ->assertExitCode(0);
    }

    public function testRefusesABadLimit(): void
    {
        $this->command('keycloak:passwords:forward', ['--limit' => '0'])
            ->expectsOutputToContain('--limit must be a positive whole number.')
            ->assertExitCode(2);
    }

    public function testTheStoreGivesTheOldestFirstAndDropsWhatItCannotOpen(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            #[Override]
            public function log($level, string|Stringable $message, array $context = []): void
            {
                $id = $context['id'] ?? null;
                $this->lines[] = (is_string($level) ? $level : '') . ' '
                    . strtr((string) $message, ['{id}' => is_string($id) ? $id : '']);
            }
        };
        $store = new DatabasePasswordForwardStore(
            $this->connection(),
            new PasswordSealer(self::appKey()),
            MigrationSettings::DEFAULT_TABLE,
            $logger,
        );
        $store->add(self::forward('b', '00000000-0000-4000-8000-000000000002', '2027-01-01 10:00:00.000002'));
        $store->add(self::forward('a', '00000000-0000-4000-8000-000000000003', '2027-01-01 10:00:00.000002'));
        $store->add(self::forward('c', '00000000-0000-4000-8000-000000000004', '2027-01-01 10:00:00.000001'));
        new DatabasePasswordForwardStore($this->connection(), new PasswordSealer(str_repeat('x', 32)))
            ->add(self::forward('d', '00000000-0000-4000-8000-000000000005', '2027-01-01 09:00:00'));
        $store->attemptFailed('a', 3);

        $due = [...$store->due(4)];

        self::assertSame(['c', 'a', 'b'], array_map(static fn(PasswordForward $f): string => $f->id, $due));
        self::assertSame(3, $due[1]->attempts);
        self::assertSame('00000000-0000-4000-8000-000000000003', $due[1]->keycloakId);
        self::assertSame('users', $due[1]->realm);
        self::assertSame('password-a', $due[1]->plainPassword);
        self::assertEquals(new DateTimeImmutable('2027-01-01 10:00:00.000002'), $due[1]->createdAt);
        self::assertSame(
            ['warning Keycloak password forward d cannot be opened (the key changed?): it is deleted unsent.'],
            $logger->lines,
        );
        self::assertSame(3, DB::table(MigrationSettings::DEFAULT_TABLE)->count());
        self::assertCount(2, [...$store->due(2)]);
        $store->remove('a');
        self::assertSame(['c', 'b'], array_map(static fn(PasswordForward $f): string => $f->id, [...$store->due(10)]));
    }

    public function testTheStoreTakesItsTableConnectionAndSecretFromTheConfiguration(): void
    {
        $config = $this->app?->make(Repository::class);
        $config?->set('database.connections.forwards', $config->get('database.connections.testing'));
        $config?->set('keycloak.migration.forward', [
            'connection' => 'forwards',
            'table' => 'my_forwards',
            'secret' => 'a-secret-of-at-least-16-bytes',
        ]);
        $config?->set('keycloak.migration.lock_ttl', '600');
        $this->app?->forgetInstance(Settings::class);
        $this->app?->forgetInstance(PasswordForwardStoreInterface::class);
        $settings = $this->app?->make(Settings::class)->migration;
        self::assertSame(600, $settings?->lockTtl);

        $schema = DB::connection('forwards')->getSchemaBuilder();
        $schema->create('my_forwards', static function (Blueprint $table): void {
            $table->string('id', 36)->primary();
            $table->string('realm');
            $table->string('keycloak_id', 36)->unique();
            $table->text('password');
            $table->dateTime('created_at', 6);
            $table->unsignedInteger('attempts')->default(0);
        });
        $this->store()->add(self::forward('f-1'));

        $sealed = self::text(DB::connection('forwards')->table('my_forwards')->value('password'));
        self::assertSame('password-f-1', new PasswordSealer('a-secret-of-at-least-16-bytes')->open($sealed));
    }

    public function testTheStoreNeedsASecret(): void
    {
        foreach (['', 'short'] as $key) {
            $this->app?->make(Repository::class)->set('app.key', $key);
            $this->app?->forgetInstance(PasswordForwardStoreInterface::class);
            try {
                $this->app?->make(PasswordForwardStoreInterface::class);
                self::fail('A store without a secret was built.');
            } catch (InvalidArgumentException $e) {
                self::assertSame(
                    'keycloak.migration.forward.secret, or app.key when it is null, must be at least 16 bytes long.',
                    $e->getMessage(),
                );
            }
        }

        $this->app?->make(Repository::class)->set('app.key', 'sixteen-bytes-ok');
        $this->app?->forgetInstance(PasswordForwardStoreInterface::class);
        $store = $this->app?->make(PasswordForwardStoreInterface::class);
        self::assertInstanceOf(DatabasePasswordForwardStore::class, $store);
    }

    public function testTheSettingsRefuseAShortLock(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('keycloak.migration.lock_ttl must be at least 60 seconds.');
        new MigrationSettings(lockTtl: 59);
    }

    public function testTheSettingsDefaults(): void
    {
        self::assertEquals(
            new MigrationSettings(7200, null, MigrationSettings::DEFAULT_TABLE, null),
            $this->app?->make(Settings::class)->migration,
        );
        self::assertEquals(new MigrationSettings(60), new MigrationSettings(lockTtl: 60));
    }

    public function testAKeycloakPasswordChangeEmptiesTheLocalHash(): void
    {
        $user = self::user(['keycloak_id' => self::KEYCLOAK_ID]);
        $other = self::user(['email' => 'other@example.test', 'keycloak_id' => '00000000-0000-4000-8000-000000000009']);

        $this->app?->make(Dispatcher::class)->dispatch(self::passwordChanged(self::KEYCLOAK_ID));
        $this->app?->make(Dispatcher::class)->dispatch(self::passwordChanged(null));

        self::assertSame('', $user->fresh()?->password);
        self::assertSame(self::hash(), $other->fresh()?->password);
    }

    public function testTheHashesForgetInTheOnlyModel(): void
    {
        $hashes = $this->app?->make(LocalPasswordHashesInterface::class);
        self::assertInstanceOf(EloquentLocalPasswordHashes::class, $hashes);
        $only = self::user(['email' => 'only@example.test', 'keycloak_id' => '00000000-0000-4000-8000-000000000007']);

        self::assertTrue($hashes->forget('00000000-0000-4000-8000-000000000007'), 'one model, one row');
        self::assertSame('', $only->fresh()?->password);
    }

    public function testTheHashesForgetInEveryConfiguredModel(): void
    {
        Schema::create('admins', static function (Blueprint $table): void {
            $table->id();
            $table->string('email');
            $table->string('password');
            $table->string('keycloak_id', 36)->nullable();
        });
        $this->app?->make(Repository::class)->set('keycloak.user_entities', [
            PlainUser::class => ['realm' => 'users'],
            User::class => ['realm' => 'users'],
            LegacyHashUser::class => ['realm' => 'users'],
            AdminUser::class => ['realm' => 'users'],
        ]);
        $hashes = $this->app?->make(LocalPasswordHashesInterface::class);
        self::assertInstanceOf(EloquentLocalPasswordHashes::class, $hashes);
        $user = self::user(['keycloak_id' => self::KEYCLOAK_ID, 'legacy_hash' => 'old']);

        self::assertTrue($hashes->forget(self::KEYCLOAK_ID), 'a later model without the user keeps the count');
        self::assertFalse($hashes->forget('00000000-0000-4000-8000-000000000009'));
        self::assertSame('', $user->fresh()?->password);
        self::assertSame('', LegacyHashUser::query()->findOrFail($user->id)->getAttribute('legacy_hash'));
    }

    private function store(): PasswordForwardStoreInterface
    {
        $store = $this->app?->make(PasswordForwardStoreInterface::class);
        self::assertInstanceOf(DatabasePasswordForwardStore::class, $store);

        return $store;
    }

    private function connection(): ConnectionInterface
    {
        $db = $this->app?->make(DatabaseManager::class);
        self::assertNotNull($db);

        return $db->connection();
    }

    private static function forward(
        string $id,
        string $keycloakId = self::KEYCLOAK_ID,
        string $createdAt = '2027-01-01 10:00:00',
    ): PasswordForward {
        return new PasswordForward($id, 'users', $keycloakId, 'password-' . $id, new DateTimeImmutable($createdAt));
    }

    private static function passwordChanged(?string $keycloakId): UserPasswordChanged
    {
        return new UserPasswordChanged(
            'event-1',
            FakeKeycloak::REALM,
            new DateTimeImmutable(),
            $keycloakId,
            new EventOrigin(EventOriginKind::User, 'UPDATE_PASSWORD'),
        );
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function integer(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : -1;
    }

    private static function appKey(): string
    {
        return 'base64:' . base64_encode(str_repeat('k', 32));
    }

}
