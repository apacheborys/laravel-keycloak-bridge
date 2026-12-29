<?php

declare(strict_types=1);

namespace Apacheborys\LaravelKeycloakBridge\Tests\Fixtures;

use Apacheborys\KeycloakPhpClient\Entity\KeycloakUserInterface;
use Apacheborys\LaravelKeycloakBridge\Eloquent\InteractsWithKeycloak;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;

/**
 * The application's user model, as a Laravel 13 skeleton has it, with the bridge's trait.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $password
 * @property ?string $keycloak_id
 * @property ?Carbon $created_at
 */
final class User extends Authenticatable implements KeycloakUserInterface
{
    use InteractsWithKeycloak;

    /** @var array<string> */
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return ['email_verified_at' => 'datetime', 'tier' => 'integer'];
    }

    /**
     * An accessor without a column (Laravel 9+ style).
     */
    protected function displayName(): Attribute
    {
        return Attribute::get(fn(): string => strtoupper($this->getFirstName() . ' ' . $this->getLastName()));
    }

    /**
     * A legacy get mutator without a column.
     */
    public function getLegacyCodeAttribute(): string
    {
        return 'legacy-' . $this->getEmail();
    }

    /**
     * @return HasOne<Profile, $this>
     */
    public function profile(): HasOne
    {
        return $this->hasOne(Profile::class);
    }
}
