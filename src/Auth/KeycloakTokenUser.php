<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Auth;

use Apacheborys\KeycloakBridgeCore\Jwt\AcceptedToken;
use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;
use Override;

/**
 * The user of the `keycloak` guard in `security.user: token` mode: built from the accepted token, with no database
 * read. The identifier is the local id from the token (ADR 0003), with the callsign removed.
 */
final readonly class KeycloakTokenUser implements Authenticatable
{
    private string $identifier;

    /** @var list<string> */
    private array $roles;

    /**
     * @param list<string> $roles
     */
    public function __construct(string $identifier, array $roles, private string $rawToken, private string $subject)
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            throw new InvalidArgumentException('User identifier cannot be empty.');
        }

        $this->identifier = $identifier;
        $this->roles = array_values(array_unique(array_filter(
            array_map(trim(...), $roles),
            static fn(string $role): bool => $role !== '',
        )));
    }

    public static function fromToken(AcceptedToken $token): self
    {
        return new self($token->getIdentifier(), $token->getRoles(), $token->getRawToken(), $token->getSubject());
    }

    public function getIdentifier(): string
    {
        return $this->identifier;
    }

    /**
     * The Keycloak user id (`sub`).
     */
    public function getSubject(): string
    {
        return $this->subject;
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        return $this->roles;
    }

    public function hasRole(string $role): bool
    {
        return in_array($role, $this->roles, true);
    }

    public function getRawToken(): string
    {
        return $this->rawToken;
    }

    #[Override]
    public function getAuthIdentifierName(): string
    {
        return 'identifier';
    }

    #[Override]
    public function getAuthIdentifier(): string
    {
        return $this->identifier;
    }

    #[Override]
    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    #[Override]
    public function getAuthPassword(): string
    {
        return '';
    }

    #[Override]
    public function getRememberToken(): string
    {
        return '';
    }

    #[Override]
    public function setRememberToken($value): void {}

    #[Override]
    public function getRememberTokenName(): string
    {
        return '';
    }
}
