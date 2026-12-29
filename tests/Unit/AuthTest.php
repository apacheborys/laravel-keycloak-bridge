<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests\Unit;

use Apacheborys\LaravelKeycloakBridge\Auth\KeycloakAuthenticationException;
use Apacheborys\LaravelKeycloakBridge\Auth\KeycloakTokenUser;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AuthTest extends TestCase
{
    public function testTheTokenUserTrimsAndDeduplicates(): void
    {
        $user = new KeycloakTokenUser(' 42 ', [' a ', 'a', '', '  ', 'b'], 'raw', 'sub');

        self::assertSame('42', $user->getIdentifier());
        self::assertSame('42', $user->getAuthIdentifier());
        self::assertSame(['a', 'b'], $user->getRoles());
        self::assertSame('sub', $user->getSubject());
        self::assertSame('raw', $user->getRawToken());
        self::assertSame('password', $user->getAuthPasswordName());
        self::assertSame('', $user->getRememberToken());
        self::assertSame('', $user->getRememberTokenName());
    }

    public function testTheTokenUserNeedsAnIdentifier(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('User identifier cannot be empty.');

        new KeycloakTokenUser('  ', [], 'raw', 'sub');
    }

    public function testTheExceptionsBelongToTheKeycloakGuardAndRenderTheBundleAnswers(): void
    {
        $missing = KeycloakAuthenticationException::tokenNotProvided();
        $local = KeycloakAuthenticationException::localUserNotFound();

        self::assertSame(['keycloak'], $missing->guards());
        self::assertSame('Authentication required.', $missing->getMessage());
        self::assertNull($missing->getReasonCode());
        self::assertNull($missing->getFailure());
        self::assertSame(401, $missing->render()->getStatusCode());
        self::assertSame('{"message":"Authentication required."}', $missing->render()->getContent());
        self::assertSame('local_user_not_found', $local->getReasonCode());
        self::assertSame(
            '{"message":"Authentication failed.","reason":"local_user_not_found"}',
            $local->render()->getContent(),
        );
        self::assertSame(401, $local->getStatusCode());
    }
}
