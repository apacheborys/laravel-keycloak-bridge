<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Http;

use Apacheborys\LaravelKeycloakBridge\Auth\KeycloakAuthenticationException;
use Apacheborys\LaravelKeycloakBridge\Auth\KeycloakGuard;
use Closure;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The `keycloak` middleware alias: `auth:keycloak` with the Symfony bundle's answers (TDD-005 §4.5.2). A refused
 * request ends in KeycloakAuthenticationException, which renders as JSON with the failure's reason and status.
 * The accepted user becomes the default user of the request, so `$request->user()` and `Auth::user()` return it.
 */
final readonly class AuthenticateWithKeycloak
{
    public const string ALIAS = 'keycloak';

    public function __construct(private AuthFactory $auth) {}

    /**
     * @param Closure(Request): Response $next
     *
     * @throws KeycloakAuthenticationException
     */
    public function handle(Request $request, Closure $next, string $guard = 'keycloak'): Response
    {
        $keycloak = $this->auth->guard($guard);
        if (!$keycloak instanceof KeycloakGuard) {
            throw new \LogicException(sprintf('The "%s" guard does not use the keycloak driver.', $guard));
        }

        if ($keycloak->user() === null) {
            throw $keycloak->failure() ?? KeycloakAuthenticationException::tokenNotProvided();
        }

        $this->auth->shouldUse($guard);

        return $next($request);
    }
}
