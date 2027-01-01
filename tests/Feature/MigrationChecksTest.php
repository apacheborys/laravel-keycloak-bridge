<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests\Feature;

use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\Profile;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\User;
use Apacheborys\LaravelKeycloakBridge\Tests\Support\FakeKeycloakUsers;
use Apacheborys\LaravelKeycloakBridge\Tests\TestCase;

/**
 * `keycloak:migration:preflight` and `keycloak:users:legacy-report` (keycloak-cluster TDD-010 §4.5, §4.6).
 */
final class MigrationChecksTest extends TestCase
{
    private const string PROFILE = '/admin/realms/users/users/profile';

    private FakeKeycloakUsers $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->users = new FakeKeycloakUsers($this->keycloak);
    }

    public function testThePreflightPassesWithTheAttributeDeclaredAndACleanDryRun(): void
    {
        $this->declareTheLocalId(true);
        $user = self::user();

        $this->command('keycloak:migration:preflight', ['--batch' => '5000'])
            ->expectsOutputToContain(User::class . ':')
            ->expectsOutputToContain('  [ok] keycloak:')
            ->expectsOutputToContain('  [ok] local-id-attribute: external-user-id is declared')
            ->expectsOutputToContain('  [ok] dry-run: first batch: would-create 1')
            ->expectsOutputToContain("Check by hand: the legacy-hash provider and its self-test, and the realm's "
                . 'duplicate emails and brute-force settings.')
            ->assertExitCode(0);

        self::assertSame(0, $this->users->posts());
        self::assertNull($user->fresh()?->keycloak_id);
    }

    public function testThePreflightFailsWithoutTheAttribute(): void
    {
        $this->declareTheLocalId(false);

        $this->command('keycloak:migration:preflight')
            ->expectsOutputToContain('  [failed] local-id-attribute: external-user-id is not in the user profile')
            ->expectsOutputToContain('  [ok] dry-run: first batch: no users to migrate')
            ->assertExitCode(1);
    }

    public function testThePreflightRefusesWrongOptions(): void
    {
        $this->command('keycloak:migration:preflight', ['--batch' => 'x'])
            ->expectsOutputToContain('--batch must be a positive whole number.')
            ->assertExitCode(2);
        $this->command('keycloak:migration:preflight', ['--class' => [Profile::class]])
            ->expectsOutputToContain('Not configured in keycloak.user_entities: ' . Profile::class)
            ->assertExitCode(2);
    }

    public function testTheLegacyReportCountsTheAlgorithms(): void
    {
        $legacy = self::user(['email' => 'legacy@example.test']);
        $done = self::user(['email' => 'done@example.test']);
        self::user(['email' => 'pending@example.test']);
        foreach (['legacy@example.test' => 'php-bcrypt', 'done@example.test' => 'argon2'] as $email => $algorithm) {
            $id = $this->users->add('laravel.' . $email, $email);
            $this->users->algorithms[$id] = $algorithm;
            ($email === 'legacy@example.test' ? $legacy : $done)->forceFill(['keycloak_id' => $id])->saveQuietly();
        }

        $this->command('keycloak:users:legacy-report', ['--list' => true, '--batch' => '1'])
            ->expectsOutputToContain(User::class . ':')
            ->expectsOutputToContain(sprintf('  %d %s php-bcrypt', $legacy->id, $legacy->fresh()?->keycloak_id))
            ->expectsOutputToContain('  users 2, done 1, legacy 1, without_password 0, missing 0, failed 0')
            ->expectsOutputToContain('  php-bcrypt: 1')
            ->expectsOutputToContain('  argon2: 1')
            ->assertExitCode(1);
    }

    public function testTheLegacyReportPassesWhenNoneIsLeft(): void
    {
        $done = self::user(['email' => 'done@example.test']);
        $id = $this->users->add('laravel.1', 'done@example.test');
        $this->users->algorithms[$id] = 'argon2';
        $done->forceFill(['keycloak_id' => $id])->saveQuietly();

        $this->command('keycloak:users:legacy-report')
            ->expectsOutputToContain('  argon2: 1')
            ->doesntExpectOutputToContain(sprintf('  %d %s', $done->id, $id))
            ->assertExitCode(0);
    }

    public function testTheLegacyReportRefusesWrongOptions(): void
    {
        $this->command('keycloak:users:legacy-report', ['--batch' => '0'])
            ->expectsOutputToContain('--batch must be a positive whole number.')
            ->assertExitCode(2);
    }

    private function declareTheLocalId(bool $declared): void
    {
        $this->keycloak->onJson('GET', self::PROFILE, [
            'attributes' => [['name' => 'username'], ...($declared ? [['name' => 'external-user-id']] : [])],
        ]);
    }
}
