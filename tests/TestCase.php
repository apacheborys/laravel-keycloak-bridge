<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests;

use Apacheborys\LaravelKeycloakBridge\KeycloakServiceProvider;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\User;
use Apacheborys\LaravelKeycloakBridge\Tests\Support\FakeKeycloak;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\PendingCommand;
use Orchestra\Testbench\TestCase as Testbench;
use Override;
use Psr\Http\Client\ClientInterface;

/**
 * A Laravel 13 application with the bridge, an in-memory SQLite `users` table with the package's migration, and
 * Keycloak faked behind the PSR-18 client the bridge uses.
 */
abstract class TestCase extends Testbench
{
    protected FakeKeycloak $keycloak;

    /**
     * @param Application $app
     *
     * @return list<class-string>
     */
    #[Override]
    protected function getPackageProviders($app): array
    {
        return [KeycloakServiceProvider::class];
    }

    /**
     * @param Application $app
     */
    #[Override]
    protected function defineEnvironment($app): void
    {
        $this->keycloak = new FakeKeycloak();
        $app->instance(ClientInterface::class, $this->keycloak);

        $config = $app->make(Repository::class);
        $config->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
        $config->set('database.default', 'testing');
        $config->set('cache.default', 'array');
        $config->set('keycloak.base_url', FakeKeycloak::BASE_URL);
        $config->set('keycloak.client_realm', FakeKeycloak::REALM);
        $config->set('keycloak.client_id', 'laravel-client');
        $config->set('keycloak.client_secret', 'test-client-secret');
        $config->set('keycloak.signing_keys.cold_start_wait_ms', 0);
        $config->set('keycloak.security.allowed_issuers', [FakeKeycloak::ISSUER]);
        $config->set('keycloak.security.allowed_audiences', [FakeKeycloak::AUDIENCE]);
        $config->set('keycloak.user_entities', [
            User::class => [
                'realm' => FakeKeycloak::REALM,
                'attributes_map' => [['property' => 'id', 'required' => false]],
            ],
        ]);
        $config->set('auth.guards.keycloak', ['driver' => 'keycloak', 'provider' => 'users']);
        $config->set('auth.providers.users', ['driver' => 'eloquent', 'model' => User::class]);
    }

    #[Override]
    protected function defineDatabaseMigrations(): void
    {
        Schema::create('users', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('legacy_hash')->nullable();
            $table->integer('tier')->nullable();
            $table->timestamps();
        });
        Schema::create('profiles', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id');
            $table->string('name')->nullable();
            $table->timestamps();
        });
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
    }

    /**
     * @param array<string, mixed> $parameters
     */
    protected function command(string $command, array $parameters = []): PendingCommand
    {
        $pending = $this->artisan($command, $parameters);
        self::assertInstanceOf(PendingCommand::class, $pending);

        return $pending;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    protected static function user(array $attributes = []): User
    {
        return User::query()->create([
            'name' => 'Ada Lovelace',
            'email' => 'ada@example.test',
            'password' => self::hash(),
            ...$attributes,
        ]);
    }

    /**
     * A bcrypt hash of "secret", made once, at the lowest cost: hashing is slow on purpose.
     */
    protected static function hash(): string
    {
        /** @var ?string $hash */
        static $hash = null;

        return $hash ??= password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4]);
    }
}
