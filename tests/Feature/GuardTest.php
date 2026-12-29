<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests\Feature;

use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthenticationException as KeycloakClientAuthenticationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakAuthorizationException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakErrorContext;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakInvalidResponseException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakRateLimitException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakServerException;
use Apacheborys\KeycloakPhpClient\Exception\KeycloakTransportException;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Apacheborys\LaravelKeycloakBridge\Auth\KeycloakGuard;
use Apacheborys\LaravelKeycloakBridge\Auth\KeycloakTokenUser;
use Apacheborys\LaravelKeycloakBridge\Tests\Support\FakeKeycloak;
use Apacheborys\LaravelKeycloakBridge\Tests\TestCase;
use ArrayObject;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/**
 * The `keycloak` guard and middleware in `token` mode, against the fake Keycloak (TDD-005 §4.5.2): the answers are
 * the Symfony bundle's, `{"message":"Authentication failed.","reason":…}` with the core's status.
 */
final class GuardTest extends TestCase
{
    /**
     * @param Router $router
     */
    #[Override]
    protected function defineRoutes($router): void
    {
        $router->get('/me', static function (Request $request): array {
            $user = $request->user();
            self::assertInstanceOf(Authenticatable::class, $user);

            return [
                'class' => $user::class,
                'identifier' => $user->getAuthIdentifier(),
                'roles' => $user instanceof KeycloakTokenUser ? $user->getRoles() : null,
                'subject' => $user instanceof KeycloakTokenUser ? $user->getSubject() : null,
                'same_as_default' => $user === Auth::user(),
            ];
        })->middleware('keycloak');
    }

    public function testAcceptsAValidTokenAndMakesItsUserTheRequestUser(): void
    {
        $response = $this->getJson('/me', ['Authorization' => 'Bearer ' . self::validToken('42')]);

        $response->assertOk()->assertExactJson([
            'class' => KeycloakTokenUser::class,
            'identifier' => '42',
            'roles' => ['laravel.ROLE_USER', 'offline_access', 'view-profile'],
            'subject' => '8fb97efd-f1f8-4728-a8e7-84037d2bc688',
            'same_as_default' => true,
        ]);
    }

    public function testEachRequestIsAuthenticatedWithItsOwnToken(): void
    {
        foreach (['1', '2'] as $id) {
            $this->getJson('/me', ['Authorization' => 'Bearer ' . self::validToken($id)])
                ->assertJsonPath('identifier', $id);
        }
        $this->getJson('/me')->assertUnauthorized();
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function noToken(): iterable
    {
        yield 'no header' => [null];
        yield 'another scheme' => ['Basic dXNlcjpwYXNz'];
        yield 'an empty bearer' => ['Bearer '];
    }

    #[DataProvider('noToken')]
    public function testAnswersAuthenticationRequiredWithoutABearerToken(?string $header): void
    {
        $response = $this->getJson('/me', $header === null ? [] : ['Authorization' => $header]);

        $response->assertStatus(401)->assertExactJson(['message' => 'Authentication required.']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedTokens(): iterable
    {
        yield 'not a JWT' => ['not-a-jwt', 'malformed_token'];
        yield 'another issuer' => [
            FakeKeycloak::token(['iss' => 'http://other.test/realms/users', 'external_user_id' => 'laravel.1']),
            'unsupported_issuer',
        ];
        yield 'another audience' => [
            FakeKeycloak::token(['aud' => ['other-api'], 'external_user_id' => 'laravel.1']),
            'token_validation_failed',
        ];
        yield 'expired' => [
            FakeKeycloak::token(['exp' => time() - 600, 'iat' => time() - 4000, 'external_user_id' => 'laravel.1']),
            'token_validation_failed',
        ];
        yield 'signed with another key' => [
            FakeKeycloak::token(['external_user_id' => 'laravel.1'], FakeKeycloak::newKey()),
            'token_validation_failed',
        ];
        yield 'no identifier claim' => [FakeKeycloak::token(), 'identifier_claim_missing'];
    }

    #[DataProvider('refusedTokens')]
    public function testRefusesWithTheReason(string $token, string $reason): void
    {
        $response = $this->getJson('/me', ['Authorization' => 'Bearer ' . $token]);

        $response->assertStatus(401)->assertExactJson(['message' => 'Authentication failed.', 'reason' => $reason]);
    }

    /**
     * The client fails closed: when Keycloak cannot give the signing keys, the token is not verified (401), not a
     * Keycloak status.
     */
    public function testAKeycloakThatCannotGiveTheKeysRefusesTheToken(): void
    {
        $this->keycloak->failWith('GET', '/realms/users/.well-known/openid-configuration', 503);

        $response = $this->getJson('/me', ['Authorization' => 'Bearer ' . self::validToken('1')]);

        $response->assertStatus(401)->assertExactJson([
            'message' => 'Authentication failed.',
            'reason' => 'token_validation_failed',
        ]);
    }

    /**
     * @return iterable<string, array{Throwable, string, int}>
     */
    public static function keycloakFailures(): iterable
    {
        $context = new KeycloakErrorContext(method: 'GET', uri: FakeKeycloak::ISSUER, statusCode: 400);

        yield 'authentication' => [
            new KeycloakClientAuthenticationException($context),
            'keycloak_authentication_failed',
            401,
        ];
        yield 'authorization' => [new KeycloakAuthorizationException($context), 'keycloak_authorization_failed', 403];
        yield 'rate limit' => [new KeycloakRateLimitException($context), 'keycloak_rate_limited', 429];
        yield 'invalid response' => [new KeycloakInvalidResponseException($context), 'keycloak_invalid_response', 502];
        yield 'server' => [new KeycloakServerException($context), 'keycloak_unavailable', 503];
        yield 'transport' => [new KeycloakTransportException($context), 'keycloak_unavailable', 503];
    }

    /**
     * An acceptance service that throws (a custom one, or a future client) gets the core's infrastructure status.
     */
    #[DataProvider('keycloakFailures')]
    public function testAKeycloakFailureAnswersItsStatus(Throwable $exception, string $reason, int $status): void
    {
        $this->app?->instance(KeycloakJwtAcceptanceServiceInterface::class, self::throwing($exception));

        $response = $this->getJson('/me', ['Authorization' => 'Bearer ' . self::validToken('1')]);

        $response->assertStatus($status)->assertExactJson(['message' => 'Authentication failed.', 'reason' => $reason]);
    }

    public function testHidesAKeycloakFailureBehind401WhenConfigured(): void
    {
        $this->app?->make(Repository::class)->set('keycloak.security.expose_infrastructure_failure_status', false);
        $this->app?->instance(
            KeycloakJwtAcceptanceServiceInterface::class,
            self::throwing(new KeycloakServerException(new KeycloakErrorContext('GET', FakeKeycloak::ISSUER, 503))),
        );

        $response = $this->getJson('/me', ['Authorization' => 'Bearer ' . self::validToken('1')]);

        $response->assertStatus(401)->assertExactJson([
            'message' => 'Authentication failed.',
            'reason' => 'keycloak_unavailable',
        ]);
    }

    public function testTheGuardAloneReturnsNoUserAndKeepsTheFailure(): void
    {
        $guard = Auth::guard('keycloak');
        self::assertInstanceOf(KeycloakGuard::class, $guard);
        $guard->setRequest(Request::create('/', server: ['HTTP_AUTHORIZATION' => 'Bearer not-a-jwt']));

        self::assertNull($guard->user());
        self::assertTrue($guard->guest());
        self::assertSame('malformed_token', $guard->failure()?->getReasonCode());
        self::assertSame(401, $guard->failure()->getStatusCode());
        self::assertNotNull($guard->failure()->getFailure());
    }

    public function testTheGuardChecksATokenOncePerRequest(): void
    {
        $calls = new ArrayObject();
        $this->app?->instance(KeycloakJwtAcceptanceServiceInterface::class, self::counting($calls, true));
        $guard = Auth::guard('keycloak');
        self::assertInstanceOf(KeycloakGuard::class, $guard);
        $guard->setRequest(Request::create('/', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . self::validToken('7')]));

        $first = $guard->user();

        self::assertSame($first, $guard->user());
        self::assertSame('7', $guard->id());
        self::assertNull($guard->failure());
        self::assertCount(1, $calls);
    }

    public function testTheGuardChecksARefusedTokenOncePerRequest(): void
    {
        $calls = new ArrayObject();
        $this->app?->instance(KeycloakJwtAcceptanceServiceInterface::class, self::counting($calls, false));
        $guard = Auth::guard('keycloak');
        self::assertInstanceOf(KeycloakGuard::class, $guard);
        $guard->setRequest(Request::create('/', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . self::validToken('7')]));

        self::assertSame(
            'token_validation_failed',
            $guard->failure()?->getReasonCode(),
            'failure() checks the token itself',
        );
        self::assertNull($guard->user());
        self::assertNull($guard->user());
        self::assertCount(1, $calls);
    }

    public function testValidatesATokenGivenDirectly(): void
    {
        $guard = Auth::guard('keycloak');

        self::assertTrue($guard->validate(['token' => self::validToken('1')]));
        self::assertFalse($guard->validate(['token' => 'not-a-jwt']));
        self::assertFalse($guard->validate(['token' => '']));
        self::assertFalse($guard->validate(['token' => 42]));
        self::assertFalse($guard->validate(['token' => ['a.b.c']]));
        self::assertFalse($guard->validate());
    }

    public function testTheTokenUserHasItsRolesAndNoPassword(): void
    {
        $guard = Auth::guard('keycloak');
        self::assertInstanceOf(KeycloakGuard::class, $guard);
        $guard->setRequest(Request::create('/', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . self::validToken('9')]));
        $user = $guard->user();

        self::assertInstanceOf(KeycloakTokenUser::class, $user);
        self::assertTrue($user->hasRole('laravel.ROLE_USER'));
        self::assertFalse($user->hasRole('ROLE_ADMIN'));
        self::assertSame('identifier', $user->getAuthIdentifierName());
        self::assertSame('', $user->getAuthPassword());
        self::assertNotSame('', $user->getRawToken());
    }

    /**
     * @param ArrayObject<int, string> $calls
     */
    private static function counting(ArrayObject $calls, bool $result): KeycloakJwtAcceptanceServiceInterface
    {
        return new readonly class ($calls, $result) implements KeycloakJwtAcceptanceServiceInterface {
            /**
             * @param ArrayObject<int, string> $calls
             */
            public function __construct(private ArrayObject $calls, private bool $result) {}

            public function verifyJwt(string $jwt, array $allowedIssuers, array $allowedAudiences): bool
            {
                $this->calls[] = $jwt;

                return $this->result;
            }
        };
    }

    private static function throwing(Throwable $exception): KeycloakJwtAcceptanceServiceInterface
    {
        return new readonly class ($exception) implements KeycloakJwtAcceptanceServiceInterface {
            public function __construct(private Throwable $exception) {}

            public function verifyJwt(string $jwt, array $allowedIssuers, array $allowedAudiences): bool
            {
                throw $this->exception;
            }
        };
    }

    private static function validToken(string $localId): string
    {
        return FakeKeycloak::token(['external_user_id' => 'laravel.' . $localId]);
    }
}
