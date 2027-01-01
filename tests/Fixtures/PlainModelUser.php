<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests\Fixtures;

use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\LaravelKeycloakBridge\Eloquent\InteractsWithKeycloak;
use Illuminate\Database\Eloquent\Model;

/**
 * An Eloquent user that is not Authenticatable: its hash is in the `password` column.
 */
final class PlainModelUser extends Model implements KeycloakUserInterface
{
    use InteractsWithKeycloak;

    /** @var ?string */
    protected $table = 'users';

    /** @var array<string> */
    protected $guarded = [];
}
