<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Eloquent;

use DateTimeImmutable;
use DateTimeInterface;
use Ramsey\Uuid\UuidInterface;

/**
 * The usual KeycloakUserInterface getters for an Eloquent user model (TDD-005 §4.5.3). Each method can be
 * overridden. The model still declares `implements KeycloakUserInterface`.
 *
 * - the id is the model's key, the Keycloak id is the `keycloak_id` column;
 * - username and e-mail come from `email`;
 * - first and last name come from `first_name` and `last_name` when the model has them, otherwise from `name`,
 *   split at the first space;
 * - the e-mail is verified when `email_verified_at` is set;
 * - no roles; created at `created_at`; always enabled.
 */
trait InteractsWithKeycloak
{
    public function getId(): int|string|UuidInterface
    {
        $key = $this->getKey();

        return is_int($key) || $key instanceof UuidInterface ? $key : $this->keycloakString($key);
    }

    public function getKeycloakId(): ?string
    {
        $value = $this->getAttribute('keycloak_id');

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function getUsername(): string
    {
        return $this->getEmail();
    }

    public function getEmail(): string
    {
        return $this->keycloakString($this->getAttribute('email'));
    }

    public function isEmailVerified(): bool
    {
        return $this->getAttribute('email_verified_at') !== null;
    }

    public function getFirstName(): string
    {
        if (array_key_exists('first_name', $this->getAttributes())) {
            return $this->keycloakString($this->getAttribute('first_name'));
        }

        return explode(' ', trim($this->keycloakString($this->getAttribute('name'))), 2)[0];
    }

    public function getLastName(): string
    {
        if (array_key_exists('last_name', $this->getAttributes())) {
            return $this->keycloakString($this->getAttribute('last_name'));
        }

        return explode(' ', trim($this->keycloakString($this->getAttribute('name'))), 2)[1] ?? '';
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        return [];
    }

    public function getCreatedAt(): DateTimeInterface
    {
        $createdAt = $this->getAttribute('created_at');

        return $createdAt instanceof DateTimeInterface ? $createdAt : new DateTimeImmutable();
    }

    public function isEnabled(): bool
    {
        return true;
    }

    /**
     * A scalar or Stringable attribute as a string; anything else (null included) as ''.
     */
    private function keycloakString(mixed $value): string
    {
        return is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';
    }
}
