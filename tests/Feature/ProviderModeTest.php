<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests\Feature;

use Apacheborys\LaravelKeycloakBridge\Auth\KeycloakGuard;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\User;
use Apacheborys\LaravelKeycloakBridge\Tests\Support\FakeKeycloak;
use Apacheborys\LaravelKeycloakBridge\Tests\TestCase;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Override;

/**
 * `keycloak.security.user = provider`: the guard's user provider loads the local user by the token's identifier.
 */
final class ProviderModeTest extends TestCase
{
    /**
     * @param Application $app
     */
    #[Override]
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app->make(Repository::class)->set('keycloak.security.user', 'provider');
    }

    /**
     * @param Router $router
     */
    #[Override]
    protected function defineRoutes($router): void
    {
        $router->get('/me', static function (Request $request): array {
            $user = $request->user();
            self::assertInstanceOf(User::class, $user);

            return ['class' => $user::class, 'email' => $user->email];
        })->middleware('keycloak');
    }

    public function testReturnsTheLocalUserOfTheToken(): void
    {
        $user = self::user();

        $response = $this->getJson('/me', [
            'Authorization' => 'Bearer ' . FakeKeycloak::token(['external_user_id' => 'laravel.' . $user->id]),
        ]);

        $response->assertOk()->assertExactJson(['class' => User::class, 'email' => 'ada@example.test']);
    }

    public function testRefusesATokenWithoutALocalUser(): void
    {
        $response = $this->getJson('/me', [
            'Authorization' => 'Bearer ' . FakeKeycloak::token(['external_user_id' => 'laravel.404']),
        ]);

        $response->assertStatus(401)->assertExactJson([
            'message' => 'Authentication failed.',
            'reason' => 'local_user_not_found',
        ]);
    }

    public function testAGuardWithoutAProviderIsAConfigurationError(): void
    {
        $this->app?->make(Repository::class)->set('auth.guards.keycloak', ['driver' => 'keycloak']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('set "provider" on the guard in config/auth.php');

        Auth::guard('keycloak');
    }

    public function testTheGuardKeepsItsProvider(): void
    {
        $guard = Auth::guard('keycloak');

        self::assertInstanceOf(KeycloakGuard::class, $guard);
        self::assertNotNull($guard->getProvider());
    }
}
