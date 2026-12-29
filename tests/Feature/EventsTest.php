<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests\Feature;

use Apacheborys\KeycloakBridgeCore\Events\KeycloakUserMissing;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakUserReconciled;
use Apacheborys\KeycloakPhpClient\Event\UserCreated;
use Apacheborys\KeycloakPhpClient\Event\UserEmailVerified;
use Apacheborys\LaravelKeycloakBridge\Tests\Support\FakeKeycloak;
use Apacheborys\LaravelKeycloakBridge\Tests\TestCase;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Override;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keycloak events reach Laravel listeners (TDD-005 §4.5.5): the signed webhook route, the catch-up from the event
 * store and the reconciliation, all through the core and Laravel's dispatcher.
 */
final class EventsTest extends TestCase
{
    private const string SECRET = 'test-secret-0123456789';

    /**
     * @param Application $app
     */
    #[Override]
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $config = $app->make(Repository::class);
        $config->set('keycloak.events.enabled', true);
        $config->set('keycloak.events.secrets', [self::SECRET]);
        $config->set('keycloak.events.catch_up.enabled', true);
        $config->set('keycloak.events.catch_up.client_id', 'events-reader');
        $config->set('keycloak.events.catch_up.client_secret', 'events-reader-secret');
    }

    public function testASignedEventIsDispatchedOnce(): void
    {
        Event::fake([UserCreated::class]);
        $body = self::envelope('e-1');

        $this->postEvent($body, self::signature($body))->assertOk();
        $this->postEvent($body, self::signature($body))->assertOk();

        Event::assertDispatchedTimes(UserCreated::class, 1);
        Event::assertDispatched(
            UserCreated::class,
            static fn(UserCreated $event): bool => $event->getUserId() === 'u-1',
        );
    }

    public function testRefusesABadSignature(): void
    {
        Event::fake([UserCreated::class]);
        $body = self::envelope('e-2');

        $this->postEvent($body, self::signature($body, 'another-secret-0123456789'))->assertStatus(401);
        $this->postEvent($body, null)->assertStatus(401);

        Event::assertNotDispatched(UserCreated::class);
    }

    public function testRefusesABodyThatIsNotAnEnvelope(): void
    {
        $this->postEvent('{"hello":"world"}', self::signature('{"hello":"world"}'))->assertStatus(400);
    }

    public function testAListenerThatThrowsLeavesTheEventForTheNextDelivery(): void
    {
        $calls = 0;
        Event::listen(UserCreated::class, static function () use (&$calls): void {
            if (++$calls === 1) {
                throw new RuntimeException('listener down');
            }
        });
        $body = self::envelope('e-3');

        $this->postEvent($body, self::signature($body))->assertStatus(500);
        $this->postEvent($body, self::signature($body))->assertOk();

        self::assertSame(2, $calls);
    }

    public function testCatchesUpFromTheEventStore(): void
    {
        Event::fake([UserEmailVerified::class]);
        $this->keycloak->on('GET', '/admin/realms/users/events', static fn(): ResponseInterface => FakeKeycloak::json([
            ['id' => 'stored-1', 'time' => 1_766_000_000_000, 'type' => 'VERIFY_EMAIL', 'userId' => 'u-9'],
        ]));
        $this->keycloak->onJson('GET', '/admin/realms/users/admin-events', []);

        $this->command('keycloak:events:catch-up', ['--from-start' => true])
            ->expectsOutputToContain('Realm users: 1 dispatched, 0 duplicates, cursor at 2025-12-17')
            ->assertExitCode(0);
        $this->command('keycloak:events:catch-up')
            ->expectsOutputToContain('Realm users: 0 dispatched')
            ->doesntExpectOutputToContain('No cursor')
            ->assertExitCode(0);

        Event::assertDispatchedTimes(UserEmailVerified::class, 1);
    }

    public function testTheFirstCatchUpNeedsAStartingPoint(): void
    {
        $this->command('keycloak:events:catch-up')
            ->expectsOutputToContain(
                'No cursor is stored for realm users. Run once with --since=now (or a date) or --from-start. If a '
                . 'cursor was stored before, its store was emptied: run keycloak:events:reconcile too.',
            )
            ->assertExitCode(1);
        $this->command('keycloak:events:catch-up', ['--since' => 'not a date'])
            ->expectsOutputToContain('--since: "not a date" is not a date.')
            ->assertExitCode(1);
        foreach (['x', '1x', 'x1', "1\n"] as $maxPages) {
            $this->command('keycloak:events:catch-up', ['--max-pages' => $maxPages])
                ->expectsOutputToContain('--max-pages a whole number')
                ->assertExitCode(2);
        }

        $this->command('keycloak:events:catch-up', ['--realm' => ''])
            ->expectsOutputToContain('--realm must be a name')
            ->assertExitCode(2);
    }

    public function testCatchesUpTheRequestedRealm(): void
    {
        $this->keycloak->onJson('GET', '/admin/realms/other/events', []);
        $this->keycloak->onJson('GET', '/admin/realms/other/admin-events', []);

        $this->command('keycloak:events:catch-up', ['--realm' => 'other', '--since' => 'now', '--max-pages' => '1'])
            ->expectsOutputToContain('Realm other: 0 dispatched, 0 duplicates')
            ->assertExitCode(0);
    }

    public function testReconcilesKeycloakUsersAndReportsTheMissingLocalOnes(): void
    {
        Event::fake([KeycloakUserReconciled::class, KeycloakUserMissing::class]);
        $present = '00000000-0000-4000-8000-000000000001';
        $gone = '00000000-0000-4000-8000-000000000002';
        self::user(['email' => 'present@example.test', 'keycloak_id' => $present]);
        self::user(['email' => 'gone@example.test', 'keycloak_id' => $gone]);
        self::user(['email' => 'never-exported@example.test']);
        $user = ['id' => $present, 'username' => 'present@example.test', 'createdTimestamp' => 1_766_000_000_000];
        $this->keycloak->on(
            'GET',
            '/admin/realms/users/users',
            static fn(RequestInterface $request): ResponseInterface => FakeKeycloak::json(
                str_contains($request->getUri()->getQuery(), 'first=0') ? [$user] : [],
            ),
        );

        $this->command('keycloak:events:reconcile')
            ->expectsOutputToContain('Realm users: 1 users reconciled, 1 local users missing in Keycloak.')
            ->assertExitCode(0);

        Event::assertDispatched(
            KeycloakUserMissing::class,
            static fn(KeycloakUserMissing $event): bool => $event->getUserId() === $gone,
        );
        Event::assertDispatchedTimes(KeycloakUserReconciled::class, 1);
    }

    public function testReconcileChecksItsOptions(): void
    {
        $this->command('keycloak:events:reconcile', ['--since' => 'yesterday-ish'])
            ->expectsOutputToContain('--since: "yesterday-ish" is not a date.')
            ->assertExitCode(1);
        $this->command('keycloak:events:reconcile', ['--realm' => ''])
            ->expectsOutputToContain('--realm must be a name.')
            ->assertExitCode(2);
    }

    public function testReconcilesTheRequestedRealm(): void
    {
        $this->keycloak->onJson('GET', '/admin/realms/other/users', []);

        $this->command('keycloak:events:reconcile', ['--realm' => 'other', '--since' => '2026-01-01'])
            ->expectsOutputToContain('Realm other: 0 users reconciled, 0 local users missing in Keycloak.')
            ->assertExitCode(0);
    }

    /**
     * @return TestResponse<Response>
     */
    private function postEvent(string $body, ?string $signature): TestResponse
    {
        return $this->call('POST', '/keycloak/events', server: array_filter([
            'CONTENT_TYPE' => 'application/json',
            'CONTENT_LENGTH' => (string) strlen($body),
            'HTTP_X_KEYCLOAK_SIGNATURE' => $signature,
        ], static fn(?string $value): bool => $value !== null), content: $body);
    }

    private static function envelope(string $id): string
    {
        return json_encode([
            'specversion' => '1',
            'id' => $id,
            'type' => 'user.created',
            'source' => 'keycloak',
            'realm' => FakeKeycloak::REALM,
            'occurredAt' => '2026-12-27T10:00:00.000Z',
            'userId' => 'u-1',
            'origin' => ['kind' => 'admin', 'keycloakType' => 'CREATE:USER'],
        ], JSON_THROW_ON_ERROR);
    }

    private static function signature(string $body, string $secret = self::SECRET): string
    {
        $time = time();

        return sprintf('t=%d,v1=%s', $time, hash_hmac('sha256', $time . '.' . $body, $secret));
    }
}
