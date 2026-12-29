<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests\Feature;

use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\LegacyHashUser;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\Profile;
use Apacheborys\LaravelKeycloakBridge\Tests\Fixtures\User;
use Apacheborys\LaravelKeycloakBridge\Tests\Support\FakeKeycloak;
use Apacheborys\LaravelKeycloakBridge\Tests\TestCase;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Config\Repository;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * `keycloak:users:export` (TDD-005 §4.5.4) against the fake Keycloak admin API: users without keycloak_id are
 * created with their hash, the id is saved after each user, and a rerun continues.
 */
final class ExportUsersTest extends TestCase
{
    private const string USERS = '/admin/realms/users/users';

    /** @var array<string, string> e-mail => Keycloak id of the users Keycloak holds */
    private array $created = [];

    /** @var list<string> e-mails Keycloak refuses with a 500 */
    private array $failing = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->keycloak->on('POST', self::USERS, function (RequestInterface $request): ResponseInterface {
            /** @var array{email: string} $body */
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            if (in_array($body['email'], $this->failing, true)) {
                return new Response(500, ['Content-Type' => 'application/json'], '{"error":"unknown_error"}');
            }

            $this->created[$body['email']] = sprintf('00000000-0000-4000-8000-%012d', count($this->created) + 1);

            return new Response(201);
        });
        $this->keycloak->otherwise(function (RequestInterface $request): ?ResponseInterface {
            $id = substr($request->getUri()->getPath(), strlen(self::USERS) + 1);
            $email = array_search($id, $this->created, true);
            if ($request->getMethod() === 'GET' && is_string($email)) {
                return FakeKeycloak::json(self::keycloakUser($id, $email));
            }

            return null;
        });
        $this->keycloak->onJson('GET', '/admin/realms/users/roles', []);
        $this->keycloak->on('GET', self::USERS, function (RequestInterface $request): ResponseInterface {
            parse_str($request->getUri()->getQuery(), $query);
            $email = is_string($query['email'] ?? null) ? $query['email'] : '';
            $id = $this->created[$email] ?? null;

            return FakeKeycloak::json($id === null ? [] : [self::keycloakUser($id, $email)]);
        });
    }

    public function testExportsBcryptAndArgon2idHashesAndSavesTheKeycloakIds(): void
    {
        $bcrypt = self::user(['email' => 'bcrypt@example.test', 'password' => password_hash('one', PASSWORD_BCRYPT)]);
        $argon = self::user(['email' => 'argon@example.test', 'password' => password_hash('two', PASSWORD_ARGON2ID)]);

        $this->command('keycloak:users:export')
            ->expectsOutputToContain('OK     ' . User::class . ' #' . $bcrypt->id)
            ->expectsOutputToContain('Done: 2 exported, 0 refused (unsupported hash), 0 failed.')
            ->assertExitCode(0);

        self::assertSame($this->created['bcrypt@example.test'], $bcrypt->fresh()?->keycloak_id);
        self::assertSame($this->created['argon@example.test'], $argon->fresh()?->keycloak_id);
        $credentials = array_map(
            static fn(RequestInterface $request): string => (string) $request->getBody(),
            $this->keycloak->requestsTo('POST', self::USERS),
        );
        self::assertCount(2, $credentials);
        self::assertStringContainsString('bcrypt', $credentials[0]);
        self::assertStringContainsString('argon2', $credentials[1]);
    }

    public function testRefusesAnUnsupportedHashAndExportsTheOthers(): void
    {
        $md5 = self::user(['email' => 'md5@example.test', 'password' => md5('legacy')]);
        self::user(['email' => 'ok@example.test']);

        $this->command('keycloak:users:export')
            ->expectsOutputToContain(
                'REFUSED ' . User::class . ' #' . $md5->id . ': the password hash is not bcrypt or argon2.',
            )
            ->expectsOutputToContain('Done: 1 exported, 1 refused (unsupported hash), 0 failed.')
            ->assertExitCode(1);

        self::assertNull($md5->fresh()?->keycloak_id);
        self::assertArrayNotHasKey('md5@example.test', $this->created);
    }

    public function testARerunContinuesAfterAFailure(): void
    {
        $first = self::user(['email' => 'first@example.test']);
        $second = self::user(['email' => 'second@example.test']);
        $third = self::user(['email' => 'third@example.test']);
        $this->failing = ['second@example.test'];

        $this->command('keycloak:users:export', ['--chunk' => '1'])
            ->expectsOutputToContain('FAILED ' . User::class . ' #' . $second->id)
            ->expectsOutputToContain('Done: 2 exported, 0 refused (unsupported hash), 1 failed.')
            ->assertExitCode(1);
        self::assertNotNull($first->fresh()?->keycloak_id);
        self::assertNull($second->fresh()?->keycloak_id);
        self::assertNotNull($third->fresh()?->keycloak_id);

        $this->failing = [];
        $this->command('keycloak:users:export')
            ->expectsOutputToContain('Done: 1 exported, 0 refused (unsupported hash), 0 failed.')
            ->assertExitCode(0);
        self::assertNotNull($second->fresh()?->keycloak_id);
        self::assertCount(
            4,
            $this->keycloak->requestsTo('POST', self::USERS),
            'the first and third are not sent again',
        );
    }

    public function testADryRunCallsNothing(): void
    {
        $user = self::user();

        $this->command('keycloak:users:export', ['--dry-run' => true, '--model' => [User::class, '\\' . User::class]])
            ->expectsOutputToContain('WOULD EXPORT ' . User::class . ' #' . $user->id)
            ->expectsOutputToContain('Dry run: 1 exported, 0 refused (unsupported hash), 0 failed.')
            ->assertExitCode(0);

        self::assertSame([], $this->keycloak->requestsTo('POST', self::USERS));
        self::assertNull($user->fresh()?->keycloak_id);
    }

    public function testExportsOnlyTheRequestedModel(): void
    {
        self::user();

        $this->command('keycloak:users:export', ['--model' => ['\\' . User::class]])
            ->expectsOutputToContain('Done: 1 exported')
            ->assertExitCode(0);
    }

    public function testRefusesAModelThatIsNotConfigured(): void
    {
        $this->command('keycloak:users:export', ['--model' => [Profile::class]])
            ->expectsOutputToContain(
                'Not configured in keycloak.user_entities: ' . Profile::class . '. Configured: ' . User::class . '.',
            )
            ->doesntExpectOutputToContain('Done:')
            ->assertExitCode(1);
    }

    public function testRefusesAnEmptyConfiguration(): void
    {
        $this->app?->make(Repository::class)->set('keycloak.user_entities', []);

        $this->command('keycloak:users:export')
            ->expectsOutputToContain('Not configured in keycloak.user_entities: any model. Configured: none.')
            ->doesntExpectOutputToContain('Done:')
            ->assertExitCode(1);
    }

    public function testReadsTheHashFromTheModelsPasswordColumn(): void
    {
        $this->app?->make(Repository::class)->set('keycloak.user_entities', [
            LegacyHashUser::class => ['realm' => 'users'],
        ]);
        self::user(['password' => 'not-a-hash', 'legacy_hash' => password_hash('one', PASSWORD_BCRYPT)]);

        $this->command('keycloak:users:export')
            ->expectsOutputToContain('Done: 1 exported, 0 refused (unsupported hash), 0 failed.')
            ->assertExitCode(0);
    }

    public function testFailsWhenOneUserIsRefusedAndAnotherFails(): void
    {
        self::user(['email' => 'md5@example.test', 'password' => md5('legacy')]);
        self::user(['email' => 'down@example.test']);
        $this->failing = ['down@example.test'];

        $this->command('keycloak:users:export')
            ->expectsOutputToContain('Done: 0 exported, 1 refused (unsupported hash), 1 failed.')
            ->assertExitCode(1);
    }

    public function testRefusesABadChunk(): void
    {
        foreach (['0', '1x', 'x1', '-1', "1\n"] as $chunk) {
            $this->command('keycloak:users:export', ['--chunk' => $chunk])
                ->expectsOutputToContain('--chunk must be a positive whole number.')
                ->assertExitCode(2);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function keycloakUser(string $id, string $email): array
    {
        return [
            'id' => $id,
            'username' => $email,
            'email' => $email,
            'createdTimestamp' => 1_766_000_000_000,
            'enabled' => true,
        ];
    }
}
