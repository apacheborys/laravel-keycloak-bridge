<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests\Fixtures;

use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * A user class that is not an Eloquent model: configurable, but nothing the migration can read.
 */
final class PlainUser implements KeycloakUserInterface
{
    public function getId(): int
    {
        return 1;
    }

    public function getKeycloakId(): ?string
    {
        return null;
    }

    public function getUsername(): string
    {
        return 'plain';
    }

    public function getEmail(): string
    {
        return 'plain@example.test';
    }

    public function isEmailVerified(): bool
    {
        return false;
    }

    public function getFirstName(): string
    {
        return '';
    }

    public function getLastName(): string
    {
        return '';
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
        return new DateTimeImmutable('2027-01-01');
    }

    public function isEnabled(): bool
    {
        return true;
    }
}
