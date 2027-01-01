<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests\Feature;

use Apacheborys\KeycloakBridgeCore\Migration\MigrationCandidate;
use Apacheborys\KeycloakBridgeCore\Migration\MigrationUserSourceInterface;
use Apacheborys\LaravelKeycloakBridge\Migration\EloquentMigrationUserSource;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\LegacyHashUser;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\PlainModelUser;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\PlainUser;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\Profile;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\User;
use Apacheborys\LaravelKeycloakBridge\Tests\Support\FakeKeycloakUsers;
use Apacheborys\LaravelKeycloakBridge\Tests\TestCase;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Artisan;
use LogicException;

/**
 * `keycloak:users:migrate` and its Eloquent source (keycloak-cluster TDD-010 §4.2) against the fake Keycloak: users
 * are linked or created, each keycloak_id is written back, and a re-run resumes.
 */
final class MigrationTest extends TestCase
{
    private FakeKeycloakUsers $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->users = new FakeKeycloakUsers($this->keycloak);
    }

    public function testCreatesTheUsersWithTheirHashesAndWritesTheIdsBack(): void
    {
        $bcrypt = self::user(['email' => 'bcrypt@example.test', 'password' => self::hash()]);
        $argon = self::user([
            'email' => 'argon@example.test',
            'password' => password_hash('two', PASSWORD_ARGON2ID, ['memory_cost' => 1024, 'time_cost' => 1]),
        ]);

        $this->command('keycloak:users:migrate')
            ->expectsOutputToContain(User::class . ':')
            ->expectsOutputToContain('  2 of 2 users')
            ->expectsOutputToContain('  created 2')
            ->assertExitCode(0);

        self::assertSame($this->users->idOf('bcrypt@example.test'), $bcrypt->fresh()?->keycloak_id);
        self::assertSame($this->users->idOf('argon@example.test'), $argon->fresh()?->keycloak_id);
        self::assertStringContainsString('bcrypt', $this->body('bcrypt@example.test'));
        self::assertStringContainsString('argon2', $this->body('argon@example.test'));
    }

    public function testLinksAUserKeycloakHasUnderItsLocalId(): void
    {
        $user = self::user();
        $id = $this->users->add('laravel.' . $user->id, 'ada@example.test');

        $this->command('keycloak:users:migrate')->expectsOutputToContain('linked 1')->assertExitCode(0);

        self::assertSame($id, $user->fresh()?->keycloak_id);
        self::assertSame(0, $this->users->posts());
    }

    public function testCreatesAUserWithoutAnExportableHashWithUpdatePassword(): void
    {
        $md5 = self::user(['email' => 'md5@example.test', 'password' => md5('legacy')]);
        $none = self::user(['email' => 'none@example.test', 'password' => '']);
        $report = $this->reportFile('jsonl');

        $this->command('keycloak:users:migrate', ['--report' => $report])
            ->expectsOutputToContain('created-password-to-set 2')
            ->assertExitCode(0);

        self::assertNotNull($md5->fresh()?->keycloak_id);
        self::assertNotNull($none->fresh()?->keycloak_id);
        self::assertSame(['UPDATE_PASSWORD'], $this->users->bodyOf('md5@example.test')['requiredActions'] ?? null);
        $lines = (string) file_get_contents($report);
        self::assertStringContainsString('the password hash is not bcrypt or argon2', $lines);
        self::assertStringContainsString('no password', $lines);
    }

    public function testRefusesAUserWithoutAnExportableHashWhenAsked(): void
    {
        $md5 = self::user(['email' => 'md5@example.test', 'password' => md5('legacy')]);

        $this->command('keycloak:users:migrate', ['--refuse-without-hash' => true])
            ->expectsOutputToContain('refused 1')
            ->assertExitCode(0);

        self::assertNull($md5->fresh()?->keycloak_id);
        self::assertSame(0, $this->users->posts());
    }

    public function testAReRunResumesAfterAFailedUser(): void
    {
        $first = self::user(['email' => 'first@example.test']);
        $second = self::user(['email' => 'second@example.test']);
        $third = self::user(['email' => 'third@example.test']);
        $this->users->refuse['second@example.test'] = 403;

        $this->command('keycloak:users:migrate', ['--batch' => '1'])
            ->expectsOutputToContain('created 2')
            ->expectsOutputToContain('failed 1')
            ->assertExitCode(1);
        self::assertNotNull($first->fresh()?->keycloak_id);
        self::assertNull($second->fresh()?->keycloak_id);
        self::assertNotNull($third->fresh()?->keycloak_id);

        $this->users->refuse = [];
        $this->command('keycloak:users:migrate')->expectsOutputToContain('created 1')->assertExitCode(0);
        self::assertNotNull($second->fresh()?->keycloak_id);
        self::assertSame(4, $this->users->posts(), 'the first and third are not sent again');
    }

    public function testAConflictIsReportedAndSkippedWithAfter(): void
    {
        $taken = self::user(['email' => 'taken@example.test']);
        $next = self::user(['email' => 'next@example.test']);
        $this->users->refuse['taken@example.test'] = 409;

        $this->command('keycloak:users:migrate')->expectsOutputToContain('conflict 1')->assertExitCode(1);
        self::assertNotNull($next->fresh()?->keycloak_id);

        $this->command('keycloak:users:migrate', ['--after' => (string) $taken->id])
            ->expectsOutputToContain('no users to migrate')
            ->assertExitCode(0);
        self::assertNull($taken->fresh()?->keycloak_id);
    }

    public function testADryRunWritesNothing(): void
    {
        $user = self::user();

        $this->command('keycloak:users:migrate', ['--dry-run' => true, '--class' => ['\\' . User::class]])
            ->expectsOutputToContain(User::class . ' (dry run):')
            ->expectsOutputToContain('would-create 1')
            ->assertExitCode(0);

        self::assertSame(0, $this->users->posts());
        self::assertNull($user->fresh()?->keycloak_id);
    }

    public function testTheLimitStopsEachModel(): void
    {
        self::user(['email' => 'one@example.test']);
        self::user(['email' => 'two@example.test']);

        $this->command('keycloak:users:migrate', ['--limit' => '1'])
            ->expectsOutputToContain('created 1')
            ->assertExitCode(0);

        self::assertSame(1, $this->users->posts());
    }

    public function testVerifyReadsBackTheMigratedUsers(): void
    {
        $user = self::user();
        $this->command('keycloak:users:migrate')->assertExitCode(0);

        $this->command('keycloak:users:migrate', ['--verify' => true])
            ->expectsOutputToContain('skipped 1')
            ->assertExitCode(0);
        self::assertNotNull($user->fresh()?->keycloak_id);
    }

    public function testReadsTheHashFromTheModelsPasswordColumn(): void
    {
        $this->app?->make(Repository::class)->set('keycloak.user_entities', [
            LegacyHashUser::class => ['realm' => 'users'],
        ]);
        $user = self::user(['password' => 'not-a-hash', 'legacy_hash' => self::hash()]);

        $this->command('keycloak:users:migrate')->expectsOutputToContain('created 1')->assertExitCode(0);

        self::assertNotNull($user->fresh()?->keycloak_id);
        self::assertStringContainsString('bcrypt', $this->body('ada@example.test'));
    }

    public function testRefusesWrongOptions(): void
    {
        foreach (['0', '1x', 'x1', '-1', "1\n"] as $value) {
            $this->command('keycloak:users:migrate', ['--batch' => $value])
                ->expectsOutputToContain('--batch must be a positive whole number.')
                ->assertExitCode(2);
        }

        $this->command('keycloak:users:migrate', ['--batch' => '1001'])
            ->expectsOutputToContain('The batch must be from 1 to 1000.')
            ->assertExitCode(2);
        $this->command('keycloak:users:migrate', ['--limit' => '0'])
            ->expectsOutputToContain('--limit must be a positive whole number.')
            ->assertExitCode(2);
        $this->command('keycloak:users:migrate', ['--concurrency' => '2'])
            ->expectsOutputToContain('--concurrency: only 1. More needs an asynchronous HTTP client, which the '
                . 'Keycloak client does not use yet.')
            ->assertExitCode(2);
        $this->command('keycloak:users:migrate', ['--class' => [Profile::class]])
            ->expectsOutputToContain(
                'Not configured in keycloak.user_entities: ' . Profile::class . '. Configured: ' . User::class . '.',
            )
            ->assertExitCode(2);
        $this->command('keycloak:users:migrate', ['--report' => '/nonexistent/dir/report.csv'])
            ->expectsOutputToContain('--report: /nonexistent/dir/report.csv cannot be written.')
            ->assertExitCode(1);
        self::assertSame(0, $this->users->posts());
    }

    public function testMigratesEveryConfiguredModelOnceEach(): void
    {
        $this->app?->make(Repository::class)->set('keycloak.user_entities', [
            User::class => ['realm' => 'users'],
            PlainModelUser::class => ['realm' => 'users'],
        ]);
        self::user(['email' => 'one@example.test']);

        Artisan::call('keycloak:users:migrate', ['--dry-run' => true, '--after' => '']);
        $all = Artisan::output();
        Artisan::call('keycloak:users:migrate', ['--dry-run' => true, '--class' => [User::class, '\\' . User::class]]);
        $once = Artisan::output();
        Artisan::call('keycloak:users:migrate', [
            '--dry-run' => true,
            '--class' => [PlainModelUser::class, User::class],
        ]);
        $both = Artisan::output();

        self::assertSame(1, substr_count($all, User::class . ' (dry run):'));
        self::assertSame(1, substr_count($all, PlainModelUser::class . ' (dry run):'));
        self::assertSame(2, substr_count($all, 'would-create 1'));
        self::assertSame(1, substr_count($once, 'would-create 1'));
        self::assertLessThan(strpos($both, User::class . ' (dry run)'), strpos($both, PlainModelUser::class));
    }

    public function testAModelThatIsNotAuthenticatableKeepsItsHashInPassword(): void
    {
        $this->app?->make(Repository::class)->set('keycloak.user_entities', [
            PlainModelUser::class => ['realm' => 'users'],
        ]);
        $user = self::user(['legacy_hash' => 'not-a-hash']);

        $this->command('keycloak:users:migrate')->expectsOutputToContain('  created 1')->assertExitCode(0);

        self::assertNotNull($user->fresh()?->keycloak_id);
        self::assertStringContainsString('bcrypt', $this->body('ada@example.test'));
    }

    public function testTheSourceMarksAUserWithoutAHash(): void
    {
        $this->app?->make(Repository::class)->set('keycloak.user_entities', [
            LegacyHashUser::class => ['realm' => 'users'],
        ]);
        $user = self::user(['legacy_hash' => null]);
        [$candidate] = [...$this->source()->pending(LegacyHashUser::class, null, 1)];

        self::assertSame('no password', $candidate->noPasswordReason);
        self::assertTrue($this->source()->markMigrated($candidate, '00000000-0000-4000-8000-000000000001'));
        self::assertSame('00000000-0000-4000-8000-000000000001', $user->fresh()?->keycloak_id);

        $empty = self::user(['email' => 'empty@example.test', 'legacy_hash' => '']);
        [$candidate] = [...$this->source()->pending(LegacyHashUser::class, null, 1)];
        $empty->forceFill(['legacy_hash' => null])->saveQuietly();
        self::assertTrue(
            $this->source()->markMigrated($candidate, '00000000-0000-4000-8000-000000000002'),
            'no hash then, none now',
        );
    }

    public function testRefusesAnEmptyConfiguration(): void
    {
        // No Eloquent model among them.
        $this->app?->make(Repository::class)->set('keycloak.user_entities', [PlainUser::class => ['realm' => 'users']]);

        $this->command('keycloak:users:migrate')
            ->expectsOutputToContain('keycloak.user_entities configures no Eloquent model.')
            ->assertExitCode(2);
    }

    public function testLeavesOutAConfiguredClassThatIsNotAModel(): void
    {
        $this->app?->make(Repository::class)->set('keycloak.user_entities', [
            PlainUser::class => ['realm' => 'users'],
            User::class => ['realm' => 'users'],
        ]);
        self::user();

        $this->command('keycloak:users:migrate', ['--dry-run' => true])
            ->expectsOutputToContain(User::class . ' (dry run):')
            ->doesntExpectOutputToContain(PlainUser::class)
            ->assertExitCode(0);
        $this->command('keycloak:users:migrate', ['--class' => [PlainUser::class]])
            ->expectsOutputToContain(
                PlainUser::class . ' is not an Eloquent model: the migration reads and marks Eloquent models only.',
            )
            ->assertExitCode(2);
    }

    public function testTheSourceWritesNoIdWhenTheHashChangedSinceItWasRead(): void
    {
        $source = $this->source();
        $changed = self::user(['email' => 'changed@example.test']);
        $emptied = self::user(['email' => 'emptied@example.test', 'password' => '']);
        $kept = self::user(['email' => 'kept@example.test', 'password' => '']);
        [$first, $second, $third] = [...$source->pending(User::class, null, 10)];

        $changed->forceFill(['password' => password_hash('new', PASSWORD_BCRYPT, ['cost' => 4])])->saveQuietly();
        $emptied->forceFill(['password' => password_hash('set', PASSWORD_BCRYPT, ['cost' => 4])])->saveQuietly();

        self::assertFalse($source->markMigrated($first, '00000000-0000-4000-8000-000000000001'));
        self::assertFalse($source->markMigrated($second, '00000000-0000-4000-8000-000000000002'));
        self::assertTrue($source->markMigrated($third, '00000000-0000-4000-8000-000000000003'));
        self::assertFalse($source->markMigrated($third, '00000000-0000-4000-8000-000000000004'), 'already migrated');
        self::assertNull($changed->fresh()?->keycloak_id);
        self::assertSame('00000000-0000-4000-8000-000000000003', $kept->fresh()?->keycloak_id);
    }

    public function testTheSourceReadsInKeyOrderAfterTheCursor(): void
    {
        $source = $this->source();
        $users = [];
        foreach (range(1, 12) as $n) {
            $users[] = self::user(['email' => sprintf('u%d@example.test', $n)]);
        }

        $users[0]->forceFill(['keycloak_id' => '00000000-0000-4000-8000-000000000001'])->saveQuietly();

        $keys = static function (iterable $candidates): array {
            $keys = [];
            foreach ($candidates as $candidate) {
                self::assertInstanceOf(MigrationCandidate::class, $candidate);
                $keys[] = $candidate->key;
            }

            return $keys;
        };
        self::assertSame(11, $source->countPending(User::class));
        self::assertSame(['2', '3'], $keys($source->pending(User::class, null, 2)));
        self::assertSame(['10', '11'], $keys($source->pending(User::class, '9', 2)), 'numeric, not text, order');
        self::assertSame(['1'], $keys($source->migrated(User::class, null, 5)));
        self::assertSame([], $keys($source->migrated(User::class, '1', 5)));
    }

    public function testTheSourceRefusesAClassThatIsNotAModel(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(PlainUser::class . ' is not an Eloquent model.');
        [...$this->source()->pending(PlainUser::class, null, 1)];
    }

    public function testTheSourceRefusesToMarkAUserThatIsNotAModel(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(PlainUser::class . ' is not an Eloquent model.');
        $this->source()->markMigrated(
            new MigrationCandidate(new PlainUser(), '1', null, 'no password'),
            '00000000-0000-4000-8000-000000000001',
        );
    }

    private function body(string $email): string
    {
        return json_encode($this->users->bodyOf($email), JSON_THROW_ON_ERROR);
    }

    private function source(): MigrationUserSourceInterface
    {
        $source = $this->app?->make(MigrationUserSourceInterface::class);
        self::assertInstanceOf(EloquentMigrationUserSource::class, $source);

        return $source;
    }

    private function reportFile(string $extension): string
    {
        $path = sys_get_temp_dir() . '/keycloak-migration-' . bin2hex(random_bytes(4)) . '.' . $extension;
        $this->beforeApplicationDestroyed(static function () use ($path): void {
            if (is_file($path)) {
                unlink($path);
            }
        });

        return $path;
    }
}
