<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests\Fixtures;

use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\LaravelKeycloakBridge\Eloquent\InteractsWithKeycloak;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A user model whose password hash lives in another column, named by getAuthPasswordName().
 */
final class LegacyHashUser extends Authenticatable implements KeycloakUserInterface
{
    use InteractsWithKeycloak;

    /** @var ?string */
    protected $table = 'users';

    /** @var array<string> */
    protected $guarded = [];

    #[\Override]
    public function getAuthPasswordName(): string
    {
        return 'legacy_hash';
    }
}
