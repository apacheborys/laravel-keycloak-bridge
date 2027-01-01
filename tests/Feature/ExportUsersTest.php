<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests\Feature;

use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\Profile;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\User;
use Apacheborys\LaravelKeycloakBridge\Tests\Support\FakeKeycloakUsers;
use Apacheborys\LaravelKeycloakBridge\Tests\TestCase;

/**
 * `keycloak:users:export`, the 0.3 name of `keycloak:users:migrate` (keycloak-cluster TDD-010 §4.2): its options
 * still work, and a user without a bcrypt or argon2 hash is still refused.
 */
final class ExportUsersTest extends TestCase
{
    private FakeKeycloakUsers $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->users = new FakeKeycloakUsers($this->keycloak);
    }

    public function testRunsTheMigrationAndRefusesAnUnsupportedHash(): void
    {
        $ok = self::user(['email' => 'ok@example.test']);
        $md5 = self::user(['email' => 'md5@example.test', 'password' => md5('legacy')]);

        $this->command('keycloak:users:export', ['--model' => ['\\' . User::class], '--chunk' => '1'])
            ->expectsOutputToContain('keycloak:users:export is deprecated and goes in 0.5: use keycloak:users:migrate '
                . '--refuse-without-hash.')
            ->expectsOutputToContain('1 of 2 users')
            ->expectsOutputToContain('created 1, refused 1')
            ->assertExitCode(0);

        self::assertSame($this->users->idOf('ok@example.test'), $ok->fresh()?->keycloak_id);
        self::assertNull($md5->fresh()?->keycloak_id);
    }

    public function testADryRunWritesNothing(): void
    {
        $user = self::user();

        $this->command('keycloak:users:export', ['--dry-run' => true])
            ->expectsOutputToContain('would-create 1')
            ->assertExitCode(0);

        self::assertSame(0, $this->users->posts());
        self::assertNull($user->fresh()?->keycloak_id);
    }

    public function testPassesTheMigrationsRefusals(): void
    {
        $this->command('keycloak:users:export', ['--model' => [Profile::class]])
            ->expectsOutputToContain('Not configured in keycloak.user_entities: ' . Profile::class)
            ->assertExitCode(2);
        $this->command('keycloak:users:export', ['--chunk' => '0'])
            ->expectsOutputToContain('--batch must be a positive whole number.')
            ->assertExitCode(2);
    }
}
