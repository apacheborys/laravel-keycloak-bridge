<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Auth;

use Apacheborys\KeycloakBridgeCore\Jwt\FailureReason;
use Apacheborys\KeycloakBridgeCore\Jwt\JwtAuthenticationFailure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;

/**
 * Thrown by the `keycloak` middleware when the guard refuses a request. Laravel renders it through render(), with
 * the Symfony bundle's answers: `{"message": "Authentication failed.", "reason": …}` and the core's status code, or
 * `{"message": "Authentication required."}` (401) when the request carries no bearer token.
 */
final class KeycloakAuthenticationException extends AuthenticationException
{
    /** The `provider` mode found no local user for the token's identifier. */
    public const string REASON_LOCAL_USER_NOT_FOUND = 'local_user_not_found';

    public function __construct(
        private readonly ?string $reasonCode,
        private readonly int $statusCode,
        string $message,
        private readonly ?JwtAuthenticationFailure $failure = null,
    ) {
        parent::__construct($message, ['keycloak']);
    }

    public static function fromFailure(JwtAuthenticationFailure $failure, bool $exposeInfrastructureFailure): self
    {
        if ($failure->getReason() === FailureReason::TokenNotProvided) {
            return self::tokenNotProvided();
        }

        return new self(
            reasonCode: $failure->getReason()->value,
            statusCode: $failure->statusCode($exposeInfrastructureFailure),
            message: $failure->getReason()->message(),
            failure: $failure,
        );
    }

    public static function tokenNotProvided(): self
    {
        return new self(reasonCode: null, statusCode: 401, message: 'Authentication required.');
    }

    public static function localUserNotFound(): self
    {
        return new self(
            reasonCode: self::REASON_LOCAL_USER_NOT_FOUND,
            statusCode: 401,
            message: 'No local user matches the token.',
        );
    }

    public function getReasonCode(): ?string
    {
        return $this->reasonCode;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function render(): JsonResponse
    {
        if ($this->reasonCode === null) {
            return new JsonResponse(['message' => 'Authentication required.'], $this->statusCode);
        }

        return new JsonResponse(
            ['message' => 'Authentication failed.', 'reason' => $this->reasonCode],
            $this->statusCode,
        );
    }

    /**
     * The core's failure, with the Keycloak exception behind it when there is one. AuthenticationException takes no
     * previous exception.
     */
    public function getFailure(): ?JwtAuthenticationFailure
    {
        return $this->failure;
    }
}
