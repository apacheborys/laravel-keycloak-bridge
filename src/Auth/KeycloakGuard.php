<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Auth;

use Apacheborys\KeycloakBridgeCore\Jwt\JwtAuthenticationFailure;
use Apacheborys\KeycloakBridgeCore\Jwt\JwtRequestAuthenticator;
use Apacheborys\LaravelKeycloakBridge\Config\BridgeConfig;
use Illuminate\Auth\GuardHelpers;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Override;

/**
 * The `keycloak` request guard (TDD-005 §4.5.2): accepts the request's bearer token through the core's
 * JwtRequestAuthenticator, once per request, and remembers the user or the failure.
 *
 * - `token` mode: the user is a KeycloakTokenUser, with no database read;
 * - `provider` mode: the guard's user provider loads the local user by the token's identifier (the local id,
 *   ADR 0003); a token without a local user fails with `local_user_not_found`.
 */
final class KeycloakGuard implements Guard
{
    use GuardHelpers;

    private bool $attempted = false;

    private ?KeycloakAuthenticationException $failure = null;

    public function __construct(
        private readonly JwtRequestAuthenticator $authenticator,
        private readonly string $userMode,
        private readonly bool $exposeInfrastructureFailureStatus,
        private Request $request,
        ?UserProvider $provider = null,
    ) {
        if ($userMode === BridgeConfig::USER_PROVIDER && $provider === null) {
            throw new InvalidArgumentException(
                'keycloak.security.user is "provider", but the keycloak guard has no user provider: set "provider" '
                . 'on the guard in config/auth.php.',
            );
        }

        if ($provider instanceof UserProvider) {
            $this->provider = $provider;
        }
    }

    #[Override]
    public function user(): ?Authenticatable
    {
        if ($this->user !== null || $this->attempted) {
            return $this->user;
        }

        $this->attempted = true;

        try {
            $this->user = $this->resolve($this->request->headers->get('Authorization'));
        } catch (KeycloakAuthenticationException $exception) {
            $this->failure = $exception;
        }

        return $this->user;
    }

    /**
     * Why the request's token was refused, after user() returned null; null when it was not refused.
     */
    public function failure(): ?KeycloakAuthenticationException
    {
        $this->user();

        return $this->failure;
    }

    /**
     * Accepts a token given directly, without a request: `['token' => '…']`.
     *
     * @param array<mixed> $credentials
     */
    #[Override]
    public function validate(array $credentials = []): bool
    {
        $token = $credentials['token'] ?? null;
        if (!is_string($token)) {
            return false;
        }

        try {
            $this->resolve('Bearer ' . $token);
        } catch (KeycloakAuthenticationException) {
            return false;
        }

        return true;
    }

    public function setRequest(Request $request): self
    {
        $this->request = $request;
        $this->user = null;
        $this->attempted = false;
        $this->failure = null;

        return $this;
    }

    /**
     * @throws KeycloakAuthenticationException
     */
    private function resolve(?string $authorizationHeader): Authenticatable
    {
        try {
            $token = $this->authenticator->authenticate($authorizationHeader);
        } catch (JwtAuthenticationFailure $failure) {
            throw KeycloakAuthenticationException::fromFailure($failure, $this->exposeInfrastructureFailureStatus);
        }

        if ($this->userMode === BridgeConfig::USER_TOKEN || !$this->provider instanceof UserProvider) {
            return KeycloakTokenUser::fromToken($token);
        }

        $user = $this->provider->retrieveById($token->getIdentifier());
        if (!$user instanceof Authenticatable) {
            throw KeycloakAuthenticationException::localUserNotFound();
        }

        return $user;
    }
}
