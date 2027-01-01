<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests\Fixtures;

use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\LaravelKeycloakBridge\Eloquent\InteractsWithKeycloak;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A second user model, in its own `admins` table (created by the test that uses it).
 */
final class AdminUser extends Authenticatable implements KeycloakUserInterface
{
    use InteractsWithKeycloak;

    /** @var ?string */
    protected $table = 'admins';

    /** @var array<string> */
    protected $guarded = [];
}
